<?php
/**
 * Maps balance transactions to ledger buckets and refuses to guess.
 *
 * Two gateways, one classifier. Stripe's types are lowercase words
 * ('charge', 'stripe_fx_fee') and PayPal's are T-codes ('T0002', 'T1107'),
 * so the two namespaces cannot collide and a single lookup can serve both.
 * Making this gateway-aware instead would mean threading the gateway through
 * every caller to answer a question the string itself already answers.
 *
 * PayPal resolves in two steps because its taxonomy has several hundred codes
 * organised into families — exact code first, then the family in its first
 * two digits. See paypal-event-map.php for why it is shaped that way.
 *
 * What does not change between gateways is the important part: a type this
 * file has never seen returns null, and null parks the period. Adding a
 * second gateway must not turn "we have never seen this" into "probably
 * revenue".
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Classifier {

	/** @var array<string,string> */
	private array $map;

	/** @var array<string,string> */
	private array $paypal_codes;

	/** @var array<string,string> */
	private array $paypal_families;

	public function __construct() {
		$this->map = require PAYOUTPROOF_PATH . 'includes/reconcile/balance-transaction-map.php';

		$paypal = require PAYOUTPROOF_PATH . 'includes/reconcile/paypal-event-map.php';

		$this->paypal_codes    = is_array( $paypal['codes'] ?? null ) ? $paypal['codes'] : array();
		$this->paypal_families = is_array( $paypal['families'] ?? null ) ? $paypal['families'] : array();
	}

	/** Bucket for a type, or null if we have never seen it. */
	public function bucket( string $type ): ?string {
		if ( isset( $this->map[ $type ] ) ) {
			return $this->map[ $type ];
		}

		return $this->paypal_bucket( $type );
	}

	/**
	 * A PayPal T-code's bucket: exact match, then family.
	 *
	 * The shape is asserted rather than assumed — anything that is not
	 * literally T followed by four digits is not a T-code, and treating a
	 * malformed one as its family would map 'TOTAL' to the T0 family.
	 */
	private function paypal_bucket( string $type ): ?string {
		if ( ! preg_match( '/^T(\d{2})\d{2}$/', $type, $m ) ) {
			return null;
		}

		if ( isset( $this->paypal_codes[ $type ] ) ) {
			return $this->paypal_codes[ $type ];
		}

		return $this->paypal_families[ $m[1] ] ?? null;
	}

	/**
	 * A flat type => bucket map covering everything in these transactions.
	 *
	 * The journal builder wants a plain array it can index, and it should:
	 * it is arithmetic, not taxonomy, and threading a classifier through it
	 * would spread the question of what a type means across two classes.
	 *
	 * But a plain array cannot hold PayPal. Stripe has forty-odd types and
	 * they can all be listed; PayPal has several hundred T-codes resolved by
	 * family, so there is no array to hand the builder in advance — only one
	 * that can be built once the data says which codes turned up. That is
	 * what this does, and it is why the builder knew nothing of T-codes until
	 * now: the map was required straight from balance-transaction-map.php,
	 * which is Stripe's list and only Stripe's list.
	 *
	 * The Stripe map is kept whole rather than filtered to what appeared,
	 * because build_activity() also asks whether a type is PAYOUT in order to
	 * exclude it from the sum, and a map that only holds what was seen would
	 * answer that question differently on a quiet month.
	 *
	 * Anything this cannot place is simply absent, which is what makes it
	 * unmapped downstream and parks the period. Silence here still means
	 * "refuse", never "revenue".
	 *
	 * @param array<int,array<string,mixed>> $transactions
	 * @return array<string,string>
	 */
	public function map_for( array $transactions ): array {
		$map = $this->map;

		foreach ( $transactions as $txn ) {
			$type = (string) ( $txn['type'] ?? '' );

			if ( '' === $type || isset( $map[ $type ] ) ) {
				continue;
			}

			$bucket = $this->paypal_bucket( $type );

			if ( null !== $bucket ) {
				$map[ $type ] = $bucket;
			}
		}

		return $map;
	}

	/** Buckets excluded from the invariant sum. */
	public function is_excluded( string $bucket ): bool {
		return 'PAYOUT' === $bucket;
	}

	/**
	 * Types present in the data that we cannot map. Non-empty means the
	 * payout must be parked, never emitted.
	 *
	 * @param array<int,array<string,mixed>> $transactions
	 * @return array<int,string>
	 */
	public function unmapped( array $transactions ): array {
		$missing = array();

		foreach ( $transactions as $txn ) {
			$type = (string) ( $txn['type'] ?? '' );
			if ( '' !== $type && null === $this->bucket( $type ) ) {
				$missing[ $type ] = true;
			}
		}

		return array_keys( $missing );
	}
}
