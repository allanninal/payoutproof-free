<?php
/**
 * Everything a Stripe gateway adapter does except find the credential.
 *
 * Four plugins reach the same Stripe API with the same pagination, the same
 * probe and the same error handling; only the question "where does this
 * particular plugin keep its secret key" differs between them. Written out
 * four times, a fix to the paging loop is four edits and the fourth one gets
 * forgotten.
 *
 * So a subclass supplies three things — the plugin it claims, what to call it,
 * and locate() — and inherits the rest.
 *
 * The manual-key adapter deliberately does NOT extend this. It is the only
 * adapter that stores a credential rather than reading one, which gives it
 * different error semantics (it can say "not configured" where these can only
 * say "no credential") and a validation path none of these need. Sharing the
 * plumbing there would mean sharing the parts that should differ.
 */

defined( 'ABSPATH' ) || exit;

abstract class Payoutproof_Stripe_Adapter implements Payoutproof_Credential_Adapter {

	protected const API = 'https://api.stripe.com/v1/';

	public function probe(): array {
		$cred = $this->locate();
		if ( null === $cred ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => 'no_credential' );
		}

		$res = $this->get( 'balance', array(), $cred['secret'] );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => $res->get_error_code() );
		}

		// /v1/balance does not return the account id; /v1/account does, and is
		// equally free. One extra call at detection time only.
		$acct = $this->get( 'account', array(), $cred['secret'] );
		$id   = is_wp_error( $acct ) ? null : ( $acct['id'] ?? null );

		return array( 'ok' => true, 'account_id' => $id, 'error' => null );
	}

	public function payouts( int $since, int $until ): array {
		$cred = $this->locate();
		if ( null === $cred ) {
			return array();
		}

		return $this->paginate(
			'payouts',
			array(
				'status'  => 'paid',
				'created' => array( 'gte' => $since, 'lte' => $until ),
				'limit'   => 100,
			),
			$cred['secret']
		);
	}

	/**
	 * Components of a payout, or an empty array when it has none.
	 *
	 * Stripe can enumerate an AUTOMATIC payout's transactions because such a
	 * payout settles a specific set of them. It refuses for a MANUAL payout —
	 * from balance_transactions and from the Payout Reconciliation report
	 * alike, with the same reason — because a manual payout is an arbitrary
	 * withdrawal from the available balance and has no component set to
	 * return. Both refusals verified against a live account, not inferred.
	 *
	 * Returning empty here is correct, not a failure. The caller books a
	 * manual payout as the bank transfer it represents and reconciles the
	 * period's activity separately. Inferring components from a settlement
	 * window would be wrong, not merely imprecise: withdraw 500 of a 1,000
	 * balance and the window cannot equal the payout by construction.
	 */
	public function transactions_for_payout( array $payout, ?array $previous = null ): array {
		$cred = $this->locate();

		if ( null === $cred || empty( $payout['automatic'] ) ) {
			return array();
		}

		return $this->paginate(
			'balance_transactions',
			array(
				'payout' => (string) $payout['id'],
				'limit'  => 100,
				'expand' => array( 'data.source' ),
			),
			$cred['secret']
		);
	}

	/**
	 * Period activity. No automatic/manual restriction applies to this filter,
	 * which is precisely why it is the reconciliation path for manual-payout
	 * stores.
	 */
	public function transactions_in_period( int $since, int $until ): array {
		$cred = $this->locate();
		if ( null === $cred ) {
			return array();
		}

		return $this->paginate(
			'balance_transactions',
			array(
				'created' => array( 'gte' => $since, 'lte' => $until ),
				'limit'   => 100,
				'expand'  => array( 'data.source' ),
			),
			$cred['secret']
		);
	}

	/**
	 * One PaymentIntent, for a transaction whose own metadata names no order.
	 * A read, like everything here; null when it cannot be read.
	 *
	 * @return array<string,mixed>|null
	 */
	public function payment_intent( string $id ): ?array {
		$cred = $this->locate();

		if ( null === $cred ) {
			return null;
		}

		$intent = $this->get( 'payment_intents/' . rawurlencode( $id ), array(), $cred['secret'] );

		return is_wp_error( $intent ) || empty( $intent['id'] ) ? null : $intent;
	}

	/** Automatic payouts settle a known transaction set; manual ones do not. */
	public function is_automatic( array $payout ): bool {
		return ! empty( $payout['automatic'] );
	}

	/** @return array<int,array<string,mixed>> */
	private function paginate( string $path, array $params, string $secret ): array {
		$out    = array();
		$cursor = null;

		do {
			if ( $cursor ) {
				$params['starting_after'] = $cursor;
			}

			$page = $this->get( $path, $params, $secret );
			if ( is_wp_error( $page ) || empty( $page['data'] ) ) {
				break;
			}

			$out    = array_merge( $out, $page['data'] );
			$cursor = end( $page['data'] )['id'] ?? null;
		} while ( ! empty( $page['has_more'] ) && $cursor );

		return $out;
	}

	/** @return array<string,mixed>|WP_Error */
	private function get( string $path, array $params, string $secret ) {
		$url = static::API . $path;
		if ( $params ) {
			$url .= '?' . http_build_query( $params );
		}

		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization'  => 'Bearer ' . $secret,
					'Stripe-Version' => '2024-06-20',
				),
			)
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code >= 400 ) {
			// Never let the key reach an error string, a log line or a support export.
			return new WP_Error(
				'stripe_' . $code,
				(string) ( $body['error']['code'] ?? 'request_failed' )
			);
		}

		return is_array( $body ) ? $body : array();
	}
}
