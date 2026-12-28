<?php
/**
 * A Stripe key the merchant entered by hand.
 *
 * Autodetection covers the common case, but it cannot cover every one:
 *
 *   - a gateway Payoutproof has no adapter for, or a custom integration
 *   - a store that took payments through a gateway it has since removed, and
 *     still needs last quarter reconciled
 *   - a merchant who would rather Payoutproof used a restricted, read-only key
 *     than the full-access key their checkout runs on
 *   - a bookkeeper given a key by their client, with no WordPress access to
 *     the gateway settings at all
 *
 * So this adapter reads a key the merchant supplied, and is registered FIRST
 * so it wins over detection when present. Everything downstream is unchanged:
 * it speaks the same interface, so the reconciler cannot tell the difference.
 *
 * The usual rule — never copy a credential into our own option — does not
 * apply here, because there is no other copy to read. What replaces it:
 *
 *   - the key is validated against the Stripe API before it is ever stored,
 *     so a typo fails at the form rather than at the next reconciliation
 *   - it is never rendered back to the browser, only ever masked
 *   - a restricted key is recommended in the UI, and the four scopes it needs
 *     are named there
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Manual_Stripe_Adapter implements Payoutproof_Credential_Adapter {

	public const OPTION = 'payoutproof_manual_stripe';
	private const API   = 'https://api.stripe.com/v1/';

	/**
	 * Not backed by a plugin. Returning an empty string keeps the registry's
	 * "is this plugin active" test from ever matching, which is correct — this
	 * adapter is selected by configuration, not by detection.
	 */
	public function plugin_basename(): string {
		return '';
	}

	public function label(): string {
		return __( 'Stripe (key entered manually)', 'payoutproof' );
	}

	public static function is_configured(): bool {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) && ! empty( $stored['secret'] );
	}

	/** Masked for display. The real value never reaches a template. */
	public static function masked(): string {
		$stored = get_option( self::OPTION, array() );
		$key    = (string) ( $stored['secret'] ?? '' );

		if ( '' === $key ) {
			return '';
		}

		return substr( $key, 0, 11 ) . str_repeat( '•', 12 ) . substr( $key, -4 );
	}

	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Store a key, but only once Stripe has confirmed it works.
	 *
	 * @return array{ok:bool,error:?string,account_id:?string,mode:?string}
	 */
	public static function store( string $key ): array {
		$key = trim( $key );

		if ( ! preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]{8,}$/', $key ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'That does not look like a Stripe secret or restricted key. They begin sk_ or rk_.', 'payoutproof' ),
				'account_id' => null,
				'mode'  => null,
			);
		}

		$probe = self::probe_key( $key );

		if ( ! $probe['ok'] ) {
			return $probe;
		}

		update_option(
			self::OPTION,
			array(
				'secret' => $key,
				'mode'   => $probe['mode'],
				'added'  => time(),
			),
			false
		);

		return $probe;
	}

	/** @return array{ok:bool,error:?string,account_id:?string,mode:?string} */
	private static function probe_key( string $key ): array {
		$mode = str_contains( $key, '_test_' ) ? 'test' : 'live';

		$res = wp_remote_get(
			self::API . 'balance',
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $key, 'Stripe-Version' => '2024-06-20' ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => __( 'Could not reach Stripe from this server.', 'payoutproof' ), 'account_id' => null, 'mode' => null );
		}

		$code = wp_remote_retrieve_response_code( $res );

		if ( 401 === $code ) {
			return array( 'ok' => false, 'error' => __( 'Stripe rejected that key.', 'payoutproof' ), 'account_id' => null, 'mode' => null );
		}

		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $res ), true );

			// A restricted key missing a scope answers 403 and names it. That
			// is a fixable mistake, so say which permission is short rather
			// than rejecting the key as invalid.
			return array(
				'ok'    => false,
				'error' => sprintf(
					/* translators: %s: Stripe's own error code */
					__( 'Stripe refused the request (%s). A restricted key needs read access to balance, payouts, balance transactions and charges.', 'payoutproof' ),
					(string) ( $body['error']['code'] ?? $code )
				),
				'account_id' => null,
				'mode'  => null,
			);
		}

		$acct = wp_remote_get(
			self::API . 'account',
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $key, 'Stripe-Version' => '2024-06-20' ),
			)
		);

		$id = null;
		if ( ! is_wp_error( $acct ) && wp_remote_retrieve_response_code( $acct ) < 400 ) {
			$decoded = json_decode( wp_remote_retrieve_body( $acct ), true );
			$id      = $decoded['id'] ?? null;
		}

		return array( 'ok' => true, 'error' => null, 'account_id' => $id, 'mode' => $mode );
	}

	// ------------------------------------------------------- the interface

	public function locate(): ?array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || empty( $stored['secret'] ) ) {
			return null;
		}

		return array( 'secret' => (string) $stored['secret'], 'mode' => (string) ( $stored['mode'] ?? 'live' ) );
	}

	public function probe(): array {
		$cred = $this->locate();

		if ( null === $cred ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => 'not_configured' );
		}

		$r = self::probe_key( $cred['secret'] );

		return array( 'ok' => $r['ok'], 'account_id' => $r['account_id'], 'error' => $r['error'] );
	}

	public function payouts( int $since, int $until ): array {
		return $this->stripe( 'payouts', array( 'status' => 'paid', 'created' => array( 'gte' => $since, 'lte' => $until ), 'limit' => 100 ) );
	}

	public function transactions_for_payout( array $payout, ?array $previous = null ): array {
		if ( empty( $payout['automatic'] ) ) {
			return array();
		}

		return $this->stripe( 'balance_transactions', array( 'payout' => (string) $payout['id'], 'limit' => 100, 'expand' => array( 'data.source' ) ) );
	}

	public function transactions_in_period( int $since, int $until ): array {
		return $this->stripe( 'balance_transactions', array( 'created' => array( 'gte' => $since, 'lte' => $until ), 'limit' => 100, 'expand' => array( 'data.source' ) ) );
	}

	/**
	 * One PaymentIntent, for a transaction whose own metadata names no order.
	 *
	 * @return array<string,mixed>|null
	 */
	public function payment_intent( string $id ): ?array {
		$cred = $this->locate();

		if ( null === $cred ) {
			return null;
		}

		$res = wp_remote_get(
			self::API . 'payment_intents/' . rawurlencode( $id ),
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $cred['secret'], 'Stripe-Version' => '2024-06-20' ),
			)
		);

		if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) >= 400 ) {
			return null;
		}

		$intent = json_decode( wp_remote_retrieve_body( $res ), true );

		return is_array( $intent ) && ! empty( $intent['id'] ) ? $intent : null;
	}

	public function is_automatic( array $payout ): bool {
		return ! empty( $payout['automatic'] );
	}

	/** @return array<int,array<string,mixed>> */
	private function stripe( string $path, array $params ): array {
		$cred = $this->locate();

		if ( null === $cred ) {
			return array();
		}

		$out    = array();
		$cursor = null;

		do {
			if ( $cursor ) {
				$params['starting_after'] = $cursor;
			}

			$res = wp_remote_get(
				self::API . $path . '?' . http_build_query( $params ),
				array(
					'timeout' => 30,
					'headers' => array( 'Authorization' => 'Bearer ' . $cred['secret'], 'Stripe-Version' => '2024-06-20' ),
				)
			);

			if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) >= 400 ) {
				break;
			}

			$page = json_decode( wp_remote_retrieve_body( $res ), true );
			$data = $page['data'] ?? array();

			if ( ! $data ) {
				break;
			}

			$out    = array_merge( $out, $data );
			$cursor = end( $data )['id'] ?? null;
		} while ( ! empty( $page['has_more'] ) && $cursor );

		return $out;
	}
}
