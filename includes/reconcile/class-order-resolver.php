<?php
/**
 * Resolves balance transactions to WooCommerce orders.
 *
 * The chain order is the single most important decision in this class, and it
 * is not the obvious one. Orders created through pay-for-order links, the
 * admin screen, or some express-checkout paths never receive
 * _stripe_intent_id at all — the write is simply skipped. Those orders cannot
 * be refunded from admin and webhooks cannot match them.
 *
 * But Stripe still holds metadata.order_id on the PaymentIntent. The link
 * survives in ONE direction only, so we lead with the Stripe side. That makes
 * reconciliation correct on stores whose order meta is already damaged, which
 * is most stores of any age.
 *
 * Built for batch: prime() reads everything a whole payout needs in a fixed
 * number of queries rather than one per transaction. A payout with 400
 * transactions is otherwise 400 round trips to the database.
 *
 * PayPal rows have no source and no metadata. For them the only link this
 * class trusts is the transaction id the gateway recorded on the order, or,
 * for a refund, the id of the payment PayPal says it reverses. PayPal's
 * custom_field and invoice_id are deliberately not read: each checkout plugin
 * fills them its own way, so a number found there proves nothing.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Order_Resolver {

	/** The Stripe gateway's keys, then WooPayments'. */
	private const META_KEYS = array( '_stripe_charge_id', '_stripe_intent_id', '_charge_id', '_intent_id' );

	/** @var array<string,array<int,int>> identifier => orders that record it. */
	private array $index = array();

	/** @var array<int,object|null> order id => order, or null when there is none. */
	private array $orders = array();

	private bool $primed = false;

	/**
	 * Pull every identifier out of a set of transactions, build the lookup
	 * index, and read every order it or the metadata points at, together.
	 *
	 * @param array<int,array<string,mixed>> $transactions
	 */
	public function prime( array $transactions ): void {
		$ids    = array();
		$wanted = array();

		foreach ( $transactions as $txn ) {
			foreach ( $this->identifiers( $txn ) as $id ) {
				$ids[ $id ] = true;
			}

			$hint = $this->order_id_hint( $txn );

			if ( null !== $hint ) {
				$wanted[] = $hint;
			}
		}

		$this->index = $ids ? $this->lookup( array_map( 'strval', array_keys( $ids ) ) ) : array();

		foreach ( $this->index as $order_ids ) {
			$wanted = array_merge( $wanted, $order_ids );
		}

		$this->load( $wanted );
		$this->primed = true;
	}

	/** An order this resolver has matched, without a second read. */
	public function order( int $order_id ): ?object {
		$this->load( array( $order_id ) );

		return $this->orders[ $order_id ] ?? null;
	}

	/**
	 * Steps 1-3 of the chain. Step 4 (heuristic) is deliberately a separate
	 * call: it costs a query per transaction and produces a result a human
	 * must confirm, so the caller opts into it rather than getting it by
	 * default on every unmatched row.
	 *
	 * @param array<string,mixed> $txn
	 */
	public function resolve( array $txn ): Payoutproof_Order_Match {
		if ( ! $this->primed ) {
			$this->prime( array( $txn ) );
		}

		$recorded = $this->recorded_order( $txn );

		// (1) Stripe -> Woo, or the order id in a WooPayments report. Survives
		// when the Woo -> Stripe link is broken.
		$hint  = $this->order_id_hint( $txn );
		$order = null !== $hint ? $this->order( $hint ) : null;

		if ( null !== $order ) {
			$report = ! empty( $txn['source']['report'] );
			$method = $report ? Payoutproof_Order_Match::VIA_REPORT : Payoutproof_Order_Match::VIA_STRIPE_METADATA;

			if ( $recorded === $hint ) {
				return Payoutproof_Order_Match::exact( $hint, $report ? Payoutproof_Order_Match::VIA_ORDER_META : $method );
			}

			if ( $report ) {
				// Nothing says the report's order_id is an id rather than an
				// order number, so an order recording this payment outranks it,
				// and without one the money has to agree.
				if ( null !== $recorded ) {
					return Payoutproof_Order_Match::exact( $recorded, Payoutproof_Order_Match::VIA_ORDER_META );
				}

				$confirmed = $this->amount_agrees( $txn['source'], $order );
			} else {
				$charge = $this->charge_of( $txn );

				// With no charge to check the metadata against, an order that
				// records this payment itself outranks the one named by it.
				$confirmed = ! $this->contradicts( $charge, $order ) && ( array() !== $charge || null === $recorded );
			}

			if ( $confirmed && ! $this->doubtful( $order, $this->identifiers( $txn ) ) ) {
				return Payoutproof_Order_Match::exact( $hint, $method );
			}

			// The named order does not fit. An order that records this payment
			// itself is the better witness.
			return null !== $recorded
				? Payoutproof_Order_Match::exact( $recorded, Payoutproof_Order_Match::VIA_ORDER_META )
				: Payoutproof_Order_Match::unconfirmed( $hint, $method );
		}

		// (2) Woo -> Stripe or PayPal, from the primed index. HPOS-aware.
		if ( null !== $recorded ) {
			return Payoutproof_Order_Match::exact( $recorded, Payoutproof_Order_Match::VIA_ORDER_META );
		}

		// (3) is a live Stripe call to expand the intent; the caller performs
		// it only for rows that reach here, via resolve_by_intent().
		return Payoutproof_Order_Match::orphan();
	}

	/**
	 * Step 3: the source had no usable metadata, but its PaymentIntent might.
	 * Requires a live API call, so it is separate and the caller batches it.
	 *
	 * @param array<string,mixed> $intent A retrieved PaymentIntent.
	 */
	public function resolve_by_intent( array $intent ): Payoutproof_Order_Match {
		$order_id = $this->to_order_id( $intent['metadata']['order_id'] ?? null );
		$order    = null !== $order_id ? $this->order( $order_id ) : null;

		if ( null === $order ) {
			return Payoutproof_Order_Match::orphan();
		}

		$ids = array( $this->id_of( $intent['id'] ?? '' ), $this->id_of( $intent['latest_charge'] ?? '' ) );

		return $this->contradicts( $intent, $order ) || $this->doubtful( $order, array_filter( $ids ) )
			? Payoutproof_Order_Match::unconfirmed( $order_id, Payoutproof_Order_Match::VIA_INTENT_LOOKUP )
			: Payoutproof_Order_Match::exact( $order_id, Payoutproof_Order_Match::VIA_INTENT_LOOKUP );
	}

	/**
	 * Step 4: amount plus a time window. Always 'probable', never posted
	 * without confirmation. Returns orphan when more than one order fits —
	 * an ambiguous guess is worse than no guess, because it looks certain.
	 */
	public function resolve_by_heuristic( int $amount_minor, string $currency, int $created, int $window = 900 ): Payoutproof_Order_Match {
		$orders = wc_get_orders(
			array(
				'limit'        => 2, // 2 so we can detect ambiguity cheaply.
				'status'       => array( 'processing', 'completed', 'on-hold', 'refunded' ),
				'currency'     => strtoupper( $currency ),
				'date_created' => ( $created - $window ) . '...' . ( $created + $window ),
				'return'       => 'ids',
			)
		);

		$hits = array();
		foreach ( (array) $orders as $oid ) {
			$order = wc_get_order( $oid );
			if ( ! $order ) {
				continue;
			}
			if ( (int) round( (float) $order->get_total() * 100 ) === abs( $amount_minor ) ) {
				$hits[] = (int) $oid;
			}
		}

		return 1 === count( $hits )
			? Payoutproof_Order_Match::probable( $hits[0] )
			: Payoutproof_Order_Match::orphan();
	}

	// ------------------------------------------------------------ internals

	/**
	 * Identifiers a transaction carries, whatever its source type. A Stripe
	 * charge exposes ch_/pi_; a refund exposes re_, its charge and its intent;
	 * a dispute exposes dp_ and its charge. A PayPal row has no source at all:
	 * its own id, and the id of the payment it reverses.
	 *
	 * @param array<string,mixed> $txn
	 * @return array<int,string>
	 */
	private function identifiers( array $txn ): array {
		if ( ! array_key_exists( 'source', $txn ) ) {
			$ids = array( $this->id_of( $txn['id'] ?? '' ), $this->id_of( $txn['reference'] ?? '' ) );
		} elseif ( is_array( $txn['source'] ) ) {
			$ids = array(
				$this->id_of( $txn['source']['id'] ?? '' ),
				$this->id_of( $txn['source']['charge'] ?? '' ),
				$this->id_of( $txn['source']['payment_intent'] ?? '' ),
			);
		} else {
			// When source was not expanded it is a bare id string.
			$ids = array( $this->id_of( $txn['source'] ) );
		}

		return array_values( array_unique( array_filter( $ids, static fn( string $id ): bool => '' !== $id ) ) );
	}

	/** An id, whether Stripe sent it bare or expanded into its object. */
	private function id_of( $value ): string {
		if ( is_array( $value ) ) {
			$value = $value['id'] ?? '';
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/** @param array<string,mixed> $txn */
	private function order_id_hint( array $txn ): ?int {
		$src = is_array( $txn['source'] ?? null ) ? $txn['source'] : array();

		return $this->to_order_id( $src['metadata']['order_id'] ?? null );
	}

	private function to_order_id( $raw ): ?int {
		// Digits only: absint() would read "2026-0042" as order 2026.
		if ( ! is_scalar( $raw ) || ! preg_match( '/^\d+$/', (string) $raw ) ) {
			return null;
		}

		$id = absint( $raw );

		return $id > 0 ? $id : null;
	}

	/**
	 * The one order that records this payment, or null. Two orders recording
	 * the same id is ambiguous, and an ambiguous answer is not given. A
	 * subscription or a refund that copied the id is not an order and does not
	 * count.
	 *
	 * @param array<string,mixed> $txn
	 */
	private function recorded_order( array $txn ): ?int {
		foreach ( $this->identifiers( $txn ) as $id ) {
			$orders = array_values(
				array_filter(
					$this->index[ $id ] ?? array(),
					fn( int $order_id ): bool => null !== $this->order( $order_id )
				)
			);

			if ( 1 === count( $orders ) ) {
				return $orders[0];
			}
		}

		return null;
	}

	/**
	 * The charge behind a transaction, when the transaction IS the charge. A
	 * refund's or a dispute's own amount is not the order total, so it cannot
	 * be checked against it.
	 *
	 * @param array<string,mixed> $txn
	 * @return array<string,mixed>
	 */
	private function charge_of( array $txn ): array {
		$src = is_array( $txn['source'] ?? null ) ? $txn['source'] : array();
		$id  = $this->id_of( $src['id'] ?? '' );

		return str_starts_with( $id, 'ch_' ) || str_starts_with( $id, 'py_' ) ? $src : array();
	}

	/**
	 * Whether a payment says it is not this order's. metadata.order_id is
	 * written by the gateway plugin as it saw it: with a sequential order
	 * number plugin it can be an order NUMBER that happens to be another
	 * order's id, and two stores on one Stripe account share the number space.
	 * Either way the link would look certain and be wrong.
	 *
	 * @param array<string,mixed> $payment A charge or a PaymentIntent.
	 */
	private function contradicts( array $payment, object $order ): bool {
		if ( isset( $payment['amount'], $payment['currency'] ) ) {
			$currency = strtoupper( (string) $payment['currency'] );

			if ( $currency !== strtoupper( (string) $order->get_currency() ) ) {
				return true;
			}

			if ( in_array( $currency, array( 'BHD', 'JOD', 'KWD', 'OMR', 'TND' ), true ) ) {
				$factor = 1000;
			} else {
				$factor = Payoutproof_Money::is_zero_decimal( $currency ) ? 1 : 100;
			}

			if ( (int) round( (float) $order->get_total() * $factor ) !== (int) $payment['amount'] ) {
				return true;
			}
		}

		$theirs = $this->host( (string) ( $payment['metadata']['site_url'] ?? '' ) );
		$ours   = function_exists( 'home_url' ) ? $this->host( (string) home_url() ) : '';

		return '' !== $theirs && '' !== $ours && $theirs !== $ours;
	}

	/**
	 * Whether a report row's money is this order's. False when the report gave
	 * no amount in a currency that can be compared. A refund is negative in the
	 * report and positive on the order.
	 *
	 * @param array<string,mixed> $source
	 */
	private function amount_agrees( array $source, object $order ): bool {
		if ( ! isset( $source['amount'], $source['currency'] ) ) {
			return false;
		}

		return ! $this->contradicts(
			array( 'amount' => abs( (int) $source['amount'] ), 'currency' => $source['currency'] ),
			$order
		);
	}

	/**
	 * Reasons an order named by a bare id is not proof, however well the money
	 * fits. Its number differs from its id, so the "id" may be another order's
	 * number; or it records a payment, and it is not this one.
	 *
	 * @param array<int,string> $ids This payment's identifiers.
	 */
	private function doubtful( object $order, array $ids ): bool {
		if ( (string) $order->get_order_number() !== (string) $order->get_id() ) {
			return true;
		}

		$recorded = array( (string) $order->get_transaction_id() );

		foreach ( self::META_KEYS as $key ) {
			$recorded[] = (string) $order->get_meta( $key, true );
		}

		$recorded = array_filter( $recorded, static fn( string $id ): bool => '' !== $id );

		return array() !== $recorded && array() === array_intersect( $recorded, $ids );
	}

	private function host( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- the unit layer has no wp_parse_url(), and both inputs are absolute URLs.
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );

		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Read orders not yet read, all at once.
	 *
	 * @param array<int,int> $order_ids
	 */
	private function load( array $order_ids ): void {
		$missing = array();

		foreach ( $order_ids as $order_id ) {
			if ( ! array_key_exists( (int) $order_id, $this->orders ) ) {
				$missing[ (int) $order_id ] = (int) $order_id;
			}
		}

		if ( ! $missing ) {
			return;
		}

		foreach ( $missing as $order_id ) {
			$this->orders[ $order_id ] = null;
		}

		// Never called with an empty post__in, which would return every order.
		$orders = wc_get_orders(
			array(
				'post__in' => array_values( $missing ),
				'type'     => 'shop_order',
				'limit'    => -1,
			)
		);

		foreach ( (array) $orders as $order ) {
			if ( isset( $missing[ $order->get_id() ] ) ) {
				$this->orders[ $order->get_id() ] = $order;
			}
		}
	}

	/**
	 * HPOS-aware. Returns identifier => the order ids that record it. One
	 * query on the legacy post store; two under HPOS, where the transaction id
	 * is a column of the orders table rather than meta.
	 *
	 * @param array<int,string> $ids
	 * @return array<string,array<int,int>>
	 */
	private function lookup( array $ids ): array {
		global $wpdb;

		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		$table  = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$id_col = $hpos ? 'order_id' : 'post_id';
		$keys   = $hpos ? self::META_KEYS : array_merge( self::META_KEYS, array( '_transaction_id' ) );

		$id_ph  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$key_ph = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		/*
		 * A direct query, and it has to be: WooCommerce exposes no batched
		 * meta lookup across an arbitrary set of values, and doing this one
		 * order at a time is a query per transaction on a payout that can
		 * carry thousands. The table name and the placeholder lists are
		 * built from constants and counts, never from input; every value is
		 * passed through prepare(). Not cached here on purpose — the whole
		 * reconciliation result is what Payoutproof_Reconciler caches, and a
		 * second cache at this level would need invalidating on every order
		 * meta write to stay correct.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see above.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$id_col} AS order_id, meta_value
				 FROM {$table}
				 WHERE meta_key IN ({$key_ph}) AND meta_value IN ({$id_ph})",
				array_merge( $keys, $ids )
			)
		);

		if ( $hpos ) {
			$orders_table = $wpdb->prefix . 'wc_orders';

			$rows = array_merge(
				$rows,
				(array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id AS order_id, transaction_id AS meta_value
						 FROM {$orders_table}
						 WHERE transaction_id IN ({$id_ph})",
						$ids
					)
				)
			);
		}
		// phpcs:enable

		$map = array();
		foreach ( $rows as $row ) {
			$map[ (string) $row->meta_value ][ (int) $row->order_id ] = (int) $row->order_id;
		}

		return array_map( 'array_values', $map );
	}
}
