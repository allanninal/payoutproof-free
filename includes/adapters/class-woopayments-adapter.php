<?php
/**
 * WooPayments (~800,000 installs) — the strategic segment.
 *
 * WooPayments deliberately never exposes Stripe API keys. WooCommerce's own
 * documentation states it "may not be suitable for merchants who need to
 * integrate with third-party accounting services that request Stripe API
 * keys." That sentence is why every external reconciliation SaaS — A2X,
 * Link My Books, Synder — is permanently locked out of these stores, and why
 * a plugin running inside WordPress is the only thing that can serve them.
 *
 * Endpoints CONFIRMED from the published WooPayments REST reference:
 *   GET /wc/v3/payments/deposits
 *   GET /wc/v3/payments/deposits/{id}
 *   GET /wc/v3/payments/reports/transactions
 *
 * NOT yet confirmed: whether the transaction report carries per-transaction
 * fees at the granularity invariant (1) needs. Exercise this against a live
 * account before counting those 800k stores — it gates the whole phase.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_WooPayments_Adapter implements Payoutproof_Credential_Adapter {

	public function plugin_basename(): string {
		return 'woocommerce-payments/woocommerce-payments.php';
	}

	public function label(): string {
		return 'WooPayments';
	}

	/**
	 * There is no secret to locate. Authority comes from the current user's
	 * WordPress capability, not from an API key. Returning a sentinel keeps
	 * the registry's contract uniform.
	 */
	public function locate(): ?array {
		if ( ! class_exists( 'WC_Payments' ) ) {
			return null;
		}

		return array( 'secret' => '', 'mode' => $this->mode() );
	}

	private function mode(): string {
		if ( class_exists( 'WC_Payments' ) && method_exists( 'WC_Payments', 'mode' ) ) {
			$mode = WC_Payments::mode();
			if ( is_object( $mode ) && method_exists( $mode, 'is_test' ) ) {
				return $mode->is_test() ? 'test' : 'live';
			}
		}

		return 'live';
	}

	public function probe(): array {
		$res = $this->rest( '/wc/v3/payments/deposits', array( 'per_page' => 1 ) );

		if ( null === $res ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => 'rest_unavailable' );
		}

		// The Stripe account id is in the cached account payload. WooPayments
		// does not hand merchants the API keys, but it does tell them which
		// account is theirs.
		$cache   = (array) get_option( 'wcpay_account_data', array() );
		$account = (array) ( $cache['data'] ?? array() );
		$id      = (string) ( $account['account_id'] ?? ( 'woopay_' . get_current_blog_id() ) );

		return array( 'ok' => true, 'account_id' => $id, 'error' => null );
	}

	public function payouts( int $since, int $until ): array {
		$params = array(
			'date_after' => gmdate( 'Y-m-d H:i:s', $since ),
			'per_page'   => 100,
		);

		/*
		 * Deposits are filtered on ARRIVAL date, which is in the future for
		 * anything still in flight — a daily schedule with two delay days
		 * dates today's deposit two days out. Capping the window at "now"
		 * therefore hides the most recent deposits, which are exactly the
		 * ones a merchant is looking for.
		 *
		 * Only apply an upper bound when the caller genuinely wants a closed
		 * historical window.
		 */
		// Tolerance, not a bare comparison: callers pass $until = time(), and
		// by the time execution reaches here time() has moved on, so a strict
		// `<` is always true and the bound is always applied. That silently
		// reintroduced the bug this guard exists to prevent.
		if ( $until < ( time() - 5 * MINUTE_IN_SECONDS ) ) {
			$params['date_before'] = gmdate( 'Y-m-d H:i:s', $until );
		}

		$res = $this->rest( '/wc/v3/payments/deposits', $params );

		$rows = is_array( $res ) ? ( $res['data'] ?? array() ) : array();

		return array_map( array( $this, 'normalize_deposit' ), $rows );
	}

	public function transactions_for_payout( array $payout, ?array $previous = null ): array {
		$rows = $this->report( array( 'deposit_id' => (string) ( $payout['id'] ?? '' ) ) );

		return array_map( array( $this, 'normalize_transaction' ), $rows );
	}

	public function transactions_in_period( int $since, int $until ): array {
		$rows = $this->report(
			array(
				'date_after'  => gmdate( 'Y-m-d H:i:s', $since ),
				'date_before' => gmdate( 'Y-m-d H:i:s', $until ),
			)
		);

		return array_map( array( $this, 'normalize_transaction' ), $rows );
	}

	/** WooPayments deposits carry an automatic flag exactly as Stripe payouts do. */
	public function is_automatic( array $payout ): bool {
		return ! empty( $payout['automatic'] );
	}

	/**
	 * The transaction report exactly as WooPayments returned it.
	 *
	 * For the `probe-woopay` diagnostic only. That command exists to discover
	 * what fields this endpoint actually carries, and normalize_transaction()
	 * synthesises amount, fee and net unconditionally — so inspecting a
	 * normalised row tells you only what this class already assumed, and the
	 * diagnostic reports success no matter what came back.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function raw_transactions_for_payout( string $deposit_id ): array {
		return $this->report( array( 'deposit_id' => $deposit_id ) );
	}

	/** @return array<int,array<string,mixed>> */
	private function report( array $params ): array {
		$res = $this->rest( '/wc/v3/payments/reports/transactions', $params + array( 'per_page' => 100 ) );

		if ( ! is_array( $res ) ) {
			return array();
		}

		// This controller returns a bare list, unlike deposits which wraps in
		// a data key. Handle both rather than depending on which.
		return isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : $res;
	}

	/**
	 * WooPayments deposit -> the shape the reconciler expects.
	 *
	 * `date` is milliseconds, `created` is seconds. Reading the wrong one puts
	 * every entry 55,000 years into the future.
	 *
	 * @param array<string,mixed>|object $row
	 * @return array<string,mixed>
	 */
	private function normalize_deposit( $row ): array {
		$r = (array) $row;

		$created = isset( $r['created'] ) ? (int) $r['created'] : (int) ( ( (int) ( $r['date'] ?? 0 ) ) / 1000 );

		return array(
			'id'           => (string) ( $r['id'] ?? '' ),
			'amount'       => (int) ( $r['amount'] ?? 0 ),
			'currency'     => (string) ( $r['currency'] ?? 'usd' ),
			'created'      => $created,
			'arrival_date' => $created,
			'status'       => (string) ( $r['status'] ?? '' ),
			'automatic'    => ! empty( $r['automatic'] ),
		);
	}

	/**
	 * WooPayments transaction -> the Stripe-shaped contract the journal
	 * builder consumes.
	 *
	 * The field names differ in every case that matters — `fees` not `fee`,
	 * `net_amount` not `net`, `transaction_id` not `id` — so normalising here
	 * keeps one builder rather than two. Verified against a live sandbox
	 * account, not inferred.
	 *
	 * @param array<string,mixed>|object $row
	 * @return array<string,mixed>
	 */
	private function normalize_transaction( $row ): array {
		$r = (array) $row;

		$amount = (int) ( $r['amount'] ?? 0 );
		$fee    = (int) ( $r['fees'] ?? 0 );
		$net    = array_key_exists( 'net_amount', $r ) ? (int) $r['net_amount'] : ( $amount - $fee );

		// Kept so the order resolver has its links without a second round trip.
		// 'report' tells it order_id is a report field to be confirmed, not proof.
		$source = array(
			'id'             => (string) ( $r['transaction_id'] ?? '' ),
			'payment_intent' => (string) ( $r['payment_id'] ?? '' ),
			'charge'         => (string) ( $r['charge_id'] ?? '' ),
			'metadata'       => array( 'order_id' => $r['order_id'] ?? null ),
			'report'         => true,
		);

		// An amount to compare with an order total only when the report's two
		// currencies are one: after a conversion, amount and currency differ.
		$paid    = strtolower( (string) ( $r['transaction_currency'] ?? '' ) );
		$deposit = strtolower( (string) ( $r['deposit_currency'] ?? '' ) );
		$one     = '' === $paid ? $deposit : $paid;

		if ( isset( $r['amount'] ) && '' !== $one && ( '' === $deposit || $deposit === $one ) ) {
			$source['amount']   = $amount;
			$source['currency'] = $one;
		}

		return array(
			'id'       => (string) ( $r['transaction_id'] ?? '' ),
			'type'     => (string) ( $r['type'] ?? '' ),
			'amount'   => $amount,
			'fee'      => $fee,
			'net'      => $net,
			// amount, fee and net are in the deposit currency; transaction_currency
			// is the shopper's, so it labels a converted payment wrongly.
			'currency' => (string) ( $r['deposit_currency'] ?? $r['transaction_currency'] ?? 'usd' ),
			'created'  => isset( $r['date'] ) ? (int) strtotime( (string) $r['date'] ) : 0,
			'source'   => $source,
		);
	}

	/**
	 * Dispatch internally rather than over an HTTP loopback: no auth round
	 * trip, no cookie/nonce problem, no dependence on the site being able to
	 * reach itself (which is false on plenty of hosts).
	 *
	 * @return array<string,mixed>|null
	 */
	private function rest( string $route, array $params = array() ): ?array {
		if ( ! function_exists( 'rest_do_request' ) ) {
			return null;
		}

		// UNDOCUMENTED AND REQUIRED. Omitting sort makes these controllers
		// answer 500 "Unknown sort present in query" rather than defaulting.
		// Verified against a live account; the published docs do not mention it.
		$params += array( 'sort' => 'date', 'direction' => 'desc' );

		$request = new WP_REST_Request( 'GET', $route );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}

		/*
		 * WooPayments validates parameters by THROWING, not by returning a
		 * WP_Error — an out-of-range date raises
		 * Invalid_Request_Parameter_Exception, which escapes rest_do_request
		 * and fatals the request. On the admin screen that is a white page on
		 * the merchant's site caused by another plugin's input validation.
		 *
		 * Catching Throwable here is deliberate. We can degrade to "no data
		 * from this gateway"; we cannot degrade from a fatal.
		 */
		try {
			$response = rest_do_request( $request );
		} catch ( Throwable $e ) {
			do_action( 'payoutproof_woopayments_error', $route, $e->getMessage() );
			return null;
		}

		if ( $response->is_error() ) {
			return null;
		}

		return (array) $response->get_data();
	}
}
