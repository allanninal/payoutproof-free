<?php
/**
 * Contract every payment-gateway adapter implements.
 *
 * Deliberately NOT "read an option". Stripe credentials live in at least six
 * different places depending on the gateway — serialized options, custom
 * tables, wp-config constants, encrypted blobs, network options, or nowhere
 * at all (WooPayments). locate() is each adapter's business.
 */

defined( 'ABSPATH' ) || exit;

interface Payoutproof_Credential_Adapter {

	/** Plugin basename this adapter claims, e.g. woocommerce-gateway-stripe/woocommerce-gateway-stripe.php */
	public function plugin_basename(): string;

	/** Human label for the settings screen. */
	public function label(): string;

	/**
	 * Find a usable credential.
	 *
	 * Prefer the source plugin's own public getter over reading storage
	 * directly: encryption, constant overrides and multisite fallbacks are
	 * then handled by the code that owns them, and this adapter survives the
	 * day that plugin changes where it stores things.
	 *
	 * NEVER persist the returned value. Read it fresh on every call so that
	 * key rotation propagates for free and we have not created a second copy
	 * of a live secret in the database.
	 *
	 * `client_id` is optional and present only for gateways whose credential
	 * is a pair rather than a single key. Stripe hands you one secret and you
	 * use it; PayPal hands you a client id and a secret which are exchanged
	 * for a short-lived token, so both halves have to survive this call. The
	 * key is optional rather than required so the three Stripe adapters are
	 * untouched, and an adapter that omits it is unambiguously single-secret.
	 *
	 * @return array{secret:string,mode:string,client_id?:string}|null
	 */
	public function locate(): ?array;

	/**
	 * Prove the credential works before we claim detection succeeded.
	 * Read-only and free — GET /v1/balance costs nothing and touches nothing.
	 * A token exchange serves the same purpose for a gateway that needs one.
	 *
	 * @return array{ok:bool,account_id:?string,error:?string}
	 */
	public function probe(): array;

	/**
	 * Fetch payouts for a window. Implementations differ wildly: the Stripe
	 * adapters call api.stripe.com, WooPayments calls its own internal REST
	 * route because the key does not exist locally.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function payouts( int $since, int $until ): array;

	/**
	 * Balance transactions composing one payout, source expanded.
	 *
	 * Takes the whole payout, not just its id: Stripe only permits filtering
	 * balance transactions by payout for AUTOMATIC payouts, so an adapter
	 * cannot pick a strategy without seeing payout.automatic.
	 *
	 * @param array<string,mixed>      $payout
	 * @param array<string,mixed>|null $previous The payout before this one, oldest-first,
	 *                                           used to bound a manual payout's window.
	 * @return array<int,array<string,mixed>>
	 */
	public function transactions_for_payout( array $payout, ?array $previous = null ): array;

	/**
	 * Every balance transaction that settled in a window, source expanded.
	 *
	 * This is how a manual-payout store reconciles: by period, because its
	 * payouts carry no components. Unlike the payout filter, Stripe imposes
	 * no automatic/manual restriction here.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function transactions_in_period( int $since, int $until ): array;
}
