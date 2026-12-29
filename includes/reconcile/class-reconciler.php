<?php
/**
 * Orchestrates a reconciliation run: adapter -> payouts -> transactions ->
 * journal -> invariants.
 *
 * Results are cached because the admin screen would otherwise make a Stripe
 * round trip on every page load, and a payout that has already settled never
 * changes. The cache is keyed by account so a store running two gateways does
 * not serve one's payouts under the other's heading.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Reconciler {

	private const TTL = 15 * MINUTE_IN_SECONDS;

	/** Buckets whose transactions come from an order. Fees and FX do not. */
	private const ORDER_BUCKETS = array( 'SALES', 'REFUNDS', 'DISPUTES' );

	/** PaymentIntent reads per run, all payouts together: Stripe has no batch retrieve. */
	private const MAX_INTENT_LOOKUPS = 20;

	/** @var array<string,array<string,mixed>|null> PaymentIntents already asked for. */
	private array $intents = array();

	public function __construct(
		private Payoutproof_Credential_Adapter $adapter,
		private string $account_id
	) {}

	/**
	 * Payout summaries, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function payouts( int $since, int $until, bool $fresh = false ): array {
		$key = $this->key( 'payouts', $since . '-' . $until );

		if ( ! $fresh ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}

		$payouts = $this->adapter->payouts( $since, $until );

		usort(
			$payouts,
			static fn( $a, $b ) => ( (int) ( $b['created'] ?? 0 ) ) <=> ( (int) ( $a['created'] ?? 0 ) )
		);

		set_transient( $key, $payouts, self::TTL );

		return $payouts;
	}

	/**
	 * Reconcile one payout into a journal entry plus its invariant results.
	 *
	 * @return array{
	 *   payout_id:string, date:string, currency:string, amount:int,
	 *   lines:array<int,array<string,mixed>>, debits:int, credits:int,
	 *   sum_net:int, unmapped:array<int,string>, ok:bool, failures:array<int,string>,
	 *   orders:array<int,array<string,mixed>>
	 * }
	 */
	public function reconcile( array $payout, bool $fresh = false, ?array $previous = null ): array {
		$id  = (string) $payout['id'];
		$key = $this->key( 'je', $id );

		if ( ! $fresh ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}

		$amount = (int) $payout['amount'];

		// A manual payout is a transfer, not a settlement. See
		// Payoutproof_Journal_Builder::build_transfer() for why.
		$automatic = ! method_exists( $this->adapter, 'is_automatic' )
			|| $this->adapter->is_automatic( $payout );

		/*
		 * Fetched before the map is built, and that ordering is the point.
		 * The map used to be required straight from a file, so it could be
		 * assembled before anything was known about the data. It is now
		 * derived FROM the data — Stripe's types can be listed in advance,
		 * PayPal's T-codes are resolved by family and only the transactions
		 * say which turned up — so the transactions have to exist first.
		 *
		 * A transfer has no components by definition, so an empty list is
		 * correct there and leaves the map exactly as it was before.
		 */
		$txns = $automatic ? $this->adapter->transactions_for_payout( $payout, $previous ) : array();

		$overrides = new Payoutproof_Type_Overrides();
		// Overrides merged last, so a type a merchant placed by hand still
		// wins over whatever the family default would have said.
		$map       = $overrides->applied_to( ( new Payoutproof_Classifier() )->map_for( $txns ) );
		$builder   = new Payoutproof_Journal_Builder( $map );
		$currency  = (string) ( $payout['currency'] ?? 'usd' );

		// Which order each sale, refund and dispute came from, and the sales
		// tax on it. Before the journal is built, because the tax is a line.
		$resolver = new Payoutproof_Order_Resolver();
		$resolver->prime( $this->order_bearing( $txns, $map ) );

		[ $txns, $orders ] = $this->separate_tax( $resolver, $txns, $map, $currency );

		$je = $automatic ? $builder->build( $txns, $amount ) : $builder->build_transfer( $amount );

		$inv = new Payoutproof_Invariants();
		$inv->sum_matches_payout( $je['sum_net'], $amount );
		$inv->balanced( $je['debits'], $je['credits'] );
		$inv->bank_line_matches( (int) ( $je['lines'][0]['debit'] ?? 0 ), $amount );
		$inv->tax_split( $txns, $je['lines'] );

		$failures = $inv->failures();
		$overrides->remember( $je['unmapped'] );

		if ( $je['unmapped'] ) {
			$failures[] = '(4) unmapped transaction types: ' . implode( ', ', $je['unmapped'] );
		}

		// Matching never decides whether a payout posts: an unmatched row does
		// not park anything, it only leaves its tax where it was.
		$result = array(
			'kind'      => 'payout',
			'payout_id' => $id,
			'date'      => gmdate( 'Y-m-d', (int) ( $payout['arrival_date'] ?? $payout['created'] ?? time() ) ),
			'currency'  => $currency,
			'amount'    => $amount,
			'lines'     => $je['lines'],
			'debits'    => $je['debits'],
			'credits'   => $je['credits'],
			'sum_net'   => $je['sum_net'],
			'unmapped'  => $je['unmapped'],
			'transfer'  => ! $automatic,
			'ok'        => empty( $failures ),
			'failures'  => $failures,
			'orders'    => $orders,
			'tax_unseparated' => $this->unseparated( $orders ),
		);

		// Only cache a clean result. A failure is usually transient — a
		// truncated API page, a rate limit — and caching it for 15 minutes
		// turns a blip into something the merchant reports as a bug.
		if ( $result['ok'] ) {
			set_transient( $key, $result, self::TTL );
		}

		return $result;
	}

	/**
	 * The activity journals for a period — ONE PER CURRENCY.
	 *
	 * How a manual-payout store reconciles: its payouts are transfers with no
	 * components, so sales, fees and refunds are booked by period against the
	 * clearing account instead.
	 *
	 * Plural, and that is the whole design. A journal entry carries one
	 * currency and one pair of totals, so a period holding dollars and pesos
	 * is not one entry that needs a cleverer currency field — it is two
	 * entries. Summing them produces a number that is neither, and debits
	 * still equal credits because both sides come from the same rows, so
	 * nothing downstream notices. This used to be guarded by parking the
	 * whole period; splitting it is the actual answer, and parking a correct
	 * multi-currency month helped nobody.
	 *
	 * Named activities() rather than left as activity() on purpose. The
	 * return type changed from one entry to a list, and PHP would happily let
	 * an un-updated caller treat the list as an entry — reading $act['ok'] as
	 * null and posting nothing, silently. A renamed method makes a missed
	 * caller a fatal error instead, which is the failure everyone wants.
	 *
	 * An empty period still yields exactly one entry, so callers rendering
	 * "no activity this month" keep a single thing to render.
	 *
	 * Ordered by how much value each journal actually moved, largest first,
	 * so the one a merchant came to read is the one at the top. See the
	 * comparator below for why that is not the same as the busiest.
	 *
	 * @return array<int,array{
	 *   kind:string, payout_id:string, date:string,
	 *   since:int, until:int, currency:string,
	 *   lines:array<int,array<string,mixed>>, debits:int, credits:int,
	 *   sum_net:int, unmapped:array<int,string>, count:int,
	 *   pass_through:bool, ok:bool, failures:array<int,string>,
	 *   orders:array<int,array<string,mixed>>
	 * }>
	 */
	public function activities( int $since, int $until, bool $fresh = false ): array {
		$key = $this->key( 'act', $since . '-' . $until );

		if ( ! $fresh ) {
			$hit = get_transient( $key );

			if ( is_array( $hit ) ) {
				return $hit;
			}
		}

		$txns = $this->adapter->transactions_in_period( $since, $until );

		/*
		 * Grouped before anything is built. Normalised on the way in, because
		 * 'nzd', 'NZD' and ' nzd ' are one currency and splitting on them
		 * would produce three journals that each hold a third of the month.
		 *
		 * A row with no currency at all joins the majority group rather than
		 * forming a currency of its own: a gateway that omits the field on a
		 * fee row is not reporting a fourth currency, and an entry labelled
		 * with the empty string is not something a merchant can post.
		 */
		$groups = array();

		foreach ( $txns as $txn ) {
			$currency = strtolower( trim( (string) ( $txn['currency'] ?? '' ) ) );

			$groups[ $currency ][] = $txn;
		}

		if ( isset( $groups[''] ) ) {
			$unlabelled = $groups[''];

			unset( $groups[''] );

			if ( $groups ) {
				// Biggest group wins, so the unlabelled rows land with the
				// currency they almost certainly belong to.
				$counts  = array_map( 'count', $groups );
				$largest = (string) array_search( max( $counts ), $counts, true );

				$groups[ $largest ] = array_merge( $groups[ $largest ], $unlabelled );
			} else {
				// Every row unlabelled: one journal, and usd is what this has
				// always defaulted to.
				$groups['usd'] = $unlabelled;
			}
		}

		if ( ! $groups ) {
			$groups['usd'] = array();
		}

		// Sorted here only so the build order is deterministic. The output
		// order is decided after the journals exist, because it depends on
		// what each one turned out to contain.
		ksort( $groups );

		$overrides = new Payoutproof_Type_Overrides();
		/*
		 * The map is derived from the data, not required from a file. Stripe's
		 * types can be listed in advance; PayPal's T-codes are resolved by
		 * family and only the transactions say which turned up. Overrides are
		 * merged last so a type a merchant placed by hand still wins over the
		 * family default.
		 */
		$map       = $overrides->applied_to( ( new Payoutproof_Classifier() )->map_for( $txns ) );
		$builder   = new Payoutproof_Journal_Builder( $map );

		$results = array();
		$all_ok  = true;

		// One index for the whole period, whatever the number of currencies.
		$resolver = new Payoutproof_Order_Resolver();
		$resolver->prime( $this->order_bearing( $txns, $map ) );

		foreach ( $groups as $currency => $rows ) {
			[ $rows, $orders ] = $this->separate_tax( $resolver, $rows, $map, (string) $currency );

			$je       = $builder->build_activity( $rows );
			$failures = array();

			$overrides->remember( $je['unmapped'] );

			if ( $je['debits'] !== $je['credits'] ) {
				$failures[] = sprintf( '(2) debits %d != credits %d', $je['debits'], $je['credits'] );
			}

			if ( $je['unmapped'] ) {
				$failures[] = '(4) unmapped transaction types: ' . implode( ', ', $je['unmapped'] );
			}

			$inv = new Payoutproof_Invariants();
			$inv->tax_split( $rows, $je['lines'] );
			$failures = array_merge( $failures, $inv->failures() );

			$results[] = array(
				'kind'      => 'activity',
				/*
				 * The exporter addresses every entry by payout_id, so with a
				 * journal per currency the period alone no longer identifies
				 * one. The currency is part of the id, always — an id whose
				 * shape depends on how many currencies a month happened to
				 * contain is a trap for anything that stores or diffs them.
				 */
				'payout_id' => gmdate( 'Y-m', $since ) . '-' . $currency,
				'date'      => gmdate( 'Y-m-d', $until ),
				'since'     => $since,
				'until'     => $until,
				'currency'  => (string) $currency,
				'lines'     => $je['lines'],
				'debits'    => $je['debits'],
				'credits'   => $je['credits'],
				'sum_net'   => $je['sum_net'],
				'unmapped'  => $je['unmapped'],
				'count'     => count( $rows ),
				/*
				 * Moved rows, moved no value.
				 *
				 * A store that settles in another currency converts every
				 * sale straight out, so the selling currency's journal is
				 * real, correct, balanced and of no interest: it opens at
				 * nothing and closes at nothing. Derived here rather than
				 * recomputed by each screen, because "sum_net is zero" is
				 * not the whole definition — an empty month is also zero and
				 * is not a pass-through, it is an empty month.
				 *
				 * Descriptive only. Whether a pass-through should be muted,
				 * collapsed or ignored is the screen's business, and a parked
				 * one still needs a merchant's attention however little value
				 * it moved.
				 */
				'pass_through' => 0 === (int) $je['sum_net'] && count( $rows ) > 0,
				'ok'        => empty( $failures ),
				'failures'  => $failures,
				'orders'    => $orders,
				'tax_unseparated' => $this->unseparated( $orders ),
			);

			$all_ok = $all_ok && empty( $failures );
		}

		/*
		 * Ranked by value moved, not by volume.
		 *
		 * A store that sells in one currency and settles in another runs
		 * everything through the selling currency and converts it straight
		 * out, so that currency's journal nets to exactly zero however many
		 * rows it holds — the sandbox this was built against shows 44 USD
		 * rows netting 0.00 next to 37 PHP rows holding the entire balance.
		 * Ordering by row count, or alphabetically, puts the journal nobody
		 * needs above the only one that matters.
		 *
		 * So: absolute net first. A journal that moved no value is a
		 * pass-through and belongs at the bottom, whatever its size.
		 *
		 * The comparator is total rather than merely correct on this data.
		 * Row count breaks a tie in value — every currency netting zero is a
		 * real month, not a degenerate case — and the code breaks a tie in
		 * both, so the order never depends on what the gateway happened to
		 * return first. An order that shifts between two runs over identical
		 * data is a diff nobody can review.
		 */
		usort(
			$results,
			static function ( array $a, array $b ): int {
				$by_value = abs( (int) $b['sum_net'] ) <=> abs( (int) $a['sum_net'] );

				if ( 0 !== $by_value ) {
					return $by_value;
				}

				$by_rows = (int) $b['count'] <=> (int) $a['count'];

				if ( 0 !== $by_rows ) {
					return $by_rows;
				}

				return strcmp( (string) $a['currency'], (string) $b['currency'] );
			}
		);

		if ( $all_ok ) {
			set_transient( $key, $results, self::TTL );
		}

		return $results;
	}

	/**
	 * Put each order-bearing row's sales tax on its transaction, and on the
	 * order row the screen draws.
	 *
	 * @param array<int,array<string,mixed>> $txns
	 * @param array<string,string>           $map
	 * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>} transactions, order rows
	 */
	private function separate_tax( Payoutproof_Order_Resolver $resolver, array $txns, array $map, string $currency ): array {
		$bearing = $this->order_bearing( $txns, $map );
		$rows    = $this->match_orders( $resolver, $bearing, $map );
		$split   = new Payoutproof_Tax_Split( $resolver );

		foreach ( array_keys( $bearing ) as $i => $key ) {
			$booked = strtolower( trim( (string) ( $txns[ $key ]['currency'] ?? '' ) ) );
			$found  = $split->of( $rows[ $i ], '' === $booked ? $currency : $booked );

			$rows[ $i ]['tax']        = $found['tax'];
			$rows[ $i ]['tax_reason'] = $found['reason'];

			if ( '' !== $found['reason'] ) {
				$txns[ $key ]['pp_tax_unknown'] = true;
			} else {
				$txns[ $key ]['pp_tax'] = $found['tax'];
			}
		}

		return array( $txns, $rows );
	}

	/** @param array<int,array<string,mixed>> $orders */
	private function unseparated( array $orders ): int {
		return count( array_filter( $orders, static fn( $row ) => '' !== $row['tax_reason'] ) );
	}

	/**
	 * Keys are the transactions' own, so a result can be put back on its row.
	 *
	 * @param array<int,array<string,mixed>> $txns
	 * @param array<string,string>           $map  type => bucket
	 * @return array<int,array<string,mixed>>
	 */
	private function order_bearing( array $txns, array $map ): array {
		return array_filter(
			$txns,
			static fn( $txn ): bool => in_array( $map[ (string) ( $txn['type'] ?? '' ) ] ?? '', self::ORDER_BUCKETS, true )
		);
	}

	/**
	 * One row per transaction that should have an order, with what matched it.
	 * The order's number and edit link are kept in the row, so drawing a cached
	 * result reads no order at all.
	 *
	 * @param array<int,array<string,mixed>> $txns
	 * @param array<string,string>           $map
	 * @return array<int,array<string,mixed>>
	 */
	private function match_orders( Payoutproof_Order_Resolver $resolver, array $txns, array $map ): array {
		$rows = array();

		foreach ( $txns as $txn ) {
			$source    = $txn['source'] ?? null;
			$match     = $resolver->resolve( $txn );
			$unchecked = false;

			if ( ! $match->matched() ) {
				$intent_id = $this->intent_to_read( $txn );

				if ( null !== $intent_id ) {
					if ( ! array_key_exists( $intent_id, $this->intents ) ) {
						// A failed read is kept too, and ends the reading: a
						// restricted key without PaymentIntents access would
						// otherwise fail once per row.
						if ( count( $this->intents ) < self::MAX_INTENT_LOOKUPS && ! in_array( null, $this->intents, true ) ) {
							$this->intents[ $intent_id ] = $this->adapter->payment_intent( $intent_id );
						}
					}

					if ( ! empty( $this->intents[ $intent_id ] ) ) {
						$match = $resolver->resolve_by_intent( $this->intents[ $intent_id ] );
					} else {
						$unchecked = true;
					}
				}
			}

			$order = $match->matched() ? $resolver->order( (int) $match->order_id ) : null;

			$rows[] = array(
				'ref'        => (string) ( is_array( $source ) ? ( $source['id'] ?? $txn['id'] ?? '' ) : ( $source ?? $txn['id'] ?? '' ) ),
				'bucket'     => $map[ (string) $txn['type'] ],
				'amount'     => (int) ( $txn['amount'] ?? 0 ),
				'order_id'   => $order ? (int) $match->order_id : null,
				'number'     => $order ? (string) $order->get_order_number() : '',
				'url'        => $order ? (string) $order->get_edit_order_url() : '',
				'method'     => $match->method,
				'confidence' => $match->confidence,
				'unchecked'  => $unchecked,
			);
		}

		return $rows;
	}

	/**
	 * The PaymentIntent worth reading for an unmatched row, if any. Only
	 * Stripe adapters can, and only where the source named no order itself.
	 *
	 * @param array<string,mixed> $txn
	 */
	private function intent_to_read( array $txn ): ?string {
		$source = $txn['source'] ?? null;

		if ( ! method_exists( $this->adapter, 'payment_intent' ) || ! is_array( $source ) || ! empty( $source['metadata']['order_id'] ) ) {
			return null;
		}

		$intent = $source['payment_intent'] ?? '';

		return is_string( $intent ) && str_starts_with( $intent, 'pi_' ) ? $intent : null;
	}

	/** Drop every cached result for this account. */
	public function flush(): void {
		global $wpdb;

		$like = $wpdb->esc_like( '_transient_' . $this->prefix() ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );

		foreach ( (array) $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}

	private function prefix(): string {
		return 'll_' . substr( md5( $this->account_id ), 0, 8 ) . '_';
	}

	private function key( string $kind, string $suffix ): string {
		// Transient keys cap at 172 chars; hash the variable part so a long
		// payout id or date range can never silently truncate into a
		// collision with another entry.
		// The version is in the key so an update never draws a journal the
		// previous one built.
		return $this->prefix() . $kind . '_' . substr( md5( PAYOUTPROOF_VERSION . '|' . $suffix ), 0, 12 );
	}
}
