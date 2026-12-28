<?php
/**
 * PayPal credentials the merchant entered by hand.
 *
 * The first PayPal adapter deliberately, and manual deliberately, for a
 * reason worth writing down rather than discovering later.
 *
 * WooCommerce PayPal Payments stores its credentials in
 * `woocommerce-ppcp-settings`, and that option is not cleared when a merchant
 * reconnects through the newer onboarding UI — there is a public support
 * thread titled "Plugin update silently reconnected to an old PayPal
 * account". An autodetecting adapter that reads the wrong one of two option
 * keys would reconcile a month of books against a PayPal account the store no
 * longer uses, and every total would look entirely reasonable. That adapter
 * is worth writing, but only after the option shape has been confirmed
 * against a real install, and reading credentials the merchant typed is
 * correct in the meantime rather than merely easier.
 *
 * PayPal's credential is a PAIR. Everything else in Payoutproof holds a single
 * secret, so this is the first adapter to use the interface's optional
 * client_id. The pair is validated by exchanging it for a token before it is
 * stored, so a transposed character fails at the form rather than at the next
 * month end.
 *
 * What this adapter does NOT do is report payouts, and that is not a gap:
 *
 *   Stripe pays out. A discrete object with an id and an amount arrives in a
 *   bank account, and reconciling it against its constituent transactions is
 *   the whole product. PayPal does not do this. Funds accumulate in a balance
 *   and the merchant withdraws when they feel like it, so there is no payout
 *   object for a journal entry to hang from.
 *
 * So payouts() returns nothing, which is not a failure — it routes the
 * reconciler down the period path that already exists for manual-payout
 * Stripe stores. PayPal reconciles a PERIOD: opening balance, transactions
 * and fees across the window, withdrawals as their own excluded line,
 * closing balance.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Manual_PayPal_Adapter extends Payoutproof_PayPal_Adapter {

	public const OPTION = 'payoutproof_manual_paypal';

	/**
	 * Selected by configuration, not detection — the same reasoning as the
	 * manual Stripe adapter. An empty basename can never match an active
	 * plugin, which is exactly right.
	 */
	public function plugin_basename(): string {
		return '';
	}

	public function label(): string {
		return __( 'PayPal (credentials entered manually)', 'payoutproof' );
	}

	public static function is_configured(): bool {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) && ! empty( $stored['secret'] ) && ! empty( $stored['client_id'] );
	}

	/**
	 * Masked for display. The real value never reaches a template.
	 *
	 * The client id is masked too. It is not a secret in the sense the secret
	 * is — it appears in browser-side checkout code — but it identifies the
	 * merchant account, and a screenshot of a settings screen posted to a
	 * support forum should not name which PayPal account a store banks into.
	 */
	public static function masked(): string {
		$stored = get_option( self::OPTION, array() );
		$id     = (string) ( $stored['client_id'] ?? '' );

		if ( '' === $id ) {
			return '';
		}

		return substr( $id, 0, 6 ) . str_repeat( '•', 12 ) . substr( $id, -4 );
	}

	public static function forget(): void {
		$stored = get_option( self::OPTION, array() );

		if ( is_array( $stored ) && ! empty( $stored['client_id'] ) ) {
			// A stored token outlives the credential that produced it, so
			// dropping the option without dropping the token leaves a working
			// bearer for up to eight hours after the merchant disconnected.
			( new Payoutproof_PayPal_Client(
				(string) $stored['client_id'],
				'',
				(string) ( $stored['mode'] ?? 'live' )
			) )->forget_token();
		}

		delete_option( self::OPTION );
	}

	/**
	 * Validate a pair and keep it, or say why not.
	 *
	 * Exchanged for a token before anything is written, so a transposed
	 * character fails at this form rather than silently at the next month
	 * end. PayPal will not tell you which half is wrong and neither will
	 * this — "these credentials were rejected" is the whole truth available,
	 * and guessing between them would be worse than saying so.
	 *
	 * The mode is taken from the caller rather than sniffed, because unlike
	 * Stripe's sk_test_/sk_live_ prefixes a PayPal client id carries no mark
	 * of which environment it belongs to. The only way to know is to ask the
	 * host that accepted it, which is exactly what this does: the pair is
	 * tried against the environment the merchant chose, and a live credential
	 * offered to the sandbox simply fails.
	 *
	 * @return array{ok:bool,error:?string,mode:?string}
	 */
	public static function store( string $client_id, string $secret, string $mode ): array {
		$client_id = trim( $client_id );
		$secret    = trim( $secret );
		$mode      = 'sandbox' === $mode ? 'sandbox' : 'live';

		if ( '' === $client_id || '' === $secret ) {
			return array(
				'ok'    => false,
				'error' => __( 'Both the client ID and the secret are needed.', 'payoutproof' ),
				'mode'  => null,
			);
		}

		/*
		 * token( true ) forces the exchange rather than reading the cached
		 * one, and that is load-bearing. The client caches per client id, so
		 * a merchant re-saving the same id with a corrected secret would
		 * otherwise be answered from a transient minted by the OLD secret —
		 * storing a pair that has never been checked and reporting success.
		 *
		 * The forced call also overwrites the cache with a token the new pair
		 * produced, so nothing has to be cleared afterwards either.
		 */
		$token = ( new Payoutproof_PayPal_Client( $client_id, $secret, $mode ) )->token( true );

		if ( is_wp_error( $token ) ) {
			return array(
				'ok'    => false,
				'error' => sprintf(
					/* translators: %s: the environment the credentials were tried against. */
					__( 'PayPal rejected these credentials for the %s environment. Check that the client ID and secret are from the same app, and that the app belongs to that environment.', 'payoutproof' ),
					$mode
				),
				'mode'  => null,
			);
		}

		update_option(
			self::OPTION,
			array(
				'client_id' => $client_id,
				'secret'    => $secret,
				'mode'      => $mode,
				'added'     => time(),
			),
			false
		);

		return array( 'ok' => true, 'error' => null, 'mode' => $mode );
	}

	/** Which environment the stored pair belongs to, for the settings screen. */
	public static function stored_mode(): string {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) && 'sandbox' === ( $stored['mode'] ?? '' ) ? 'sandbox' : 'live';
	}

	/**
	 * @return array{secret:string,mode:string,client_id?:string}|null
	 */
	public function locate(): ?array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || empty( $stored['secret'] ) || empty( $stored['client_id'] ) ) {
			return null;
		}

		return array(
			'secret'    => (string) $stored['secret'],
			'mode'      => 'sandbox' === ( $stored['mode'] ?? '' ) ? 'sandbox' : 'live',
			'client_id' => (string) $stored['client_id'],
		);
	}
}
