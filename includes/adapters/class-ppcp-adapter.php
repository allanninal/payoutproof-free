<?php
/**
 * WooCommerce PayPal Payments (~800,000 installs) — the official one, and as
 * widely installed as WooPayments.
 *
 * Storage: CONFIRMED against woocommerce-paypal-payments 4.1.3 on 2026-09-26
 * by reading the installed source — see docs/gateway-option-shapes.md.
 *
 * IT KEEPS CREDENTIALS IN TWO PLACES, and choosing wrongly is the exact
 * failure this plugin must never commit:
 *
 *   woocommerce-ppcp-data-common   the newer store (GeneralSettings), with
 *                                  merchant_connected, use_sandbox,
 *                                  client_id, client_secret, merchant_id
 *   woocommerce-ppcp-settings      the legacy store, with client_id,
 *                                  client_secret, sandbox_on
 *
 * The legacy option is NOT cleared when a merchant reconnects through the
 * newer onboarding UI — there is a public support thread titled "Plugin
 * update silently reconnected to an old PayPal account". So it can hold a
 * perfectly valid-looking pair for an account the store abandoned, and an
 * adapter that read it would reconcile a month against the wrong PayPal
 * account with every total looking entirely reasonable.
 *
 * merchant_connected is the tiebreaker. When the newer store says a merchant
 * is connected, its pair is the current one and the legacy option is history.
 * Only when it does not do we fall back, and never the other way round.
 *
 * Whether the credential can actually READ anything is a separate question
 * the base class answers: Transaction Search is a scope that must be ticked
 * by hand, and onboarding does not grant it. Expect this adapter to detect a
 * working credential that cannot read transactions, and to say so.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_PPCP_Adapter extends Payoutproof_PayPal_Adapter {

	private const CURRENT = 'woocommerce-ppcp-data-common';
	private const LEGACY  = 'woocommerce-ppcp-settings';

	public function plugin_basename(): string {
		return 'woocommerce-paypal-payments/woocommerce-paypal-payments.php';
	}

	public function label(): string {
		return 'WooCommerce PayPal Payments';
	}

	public function locate(): ?array {
		$current = get_option( self::CURRENT, array() );

		if ( is_array( $current ) && ! empty( $current['merchant_connected'] ) ) {
			$pair = $this->pair( $current, 'client_id', 'client_secret', ! empty( $current['use_sandbox'] ) );

			if ( null !== $pair ) {
				return $pair;
			}
		}

		$legacy = get_option( self::LEGACY, array() );

		if ( ! is_array( $legacy ) ) {
			return null;
		}

		return $this->pair( $legacy, 'client_id', 'client_secret', ! empty( $legacy['sandbox_on'] ) );
	}

	/**
	 * @param array<string,mixed> $store
	 * @return array{secret:string,mode:string,client_id:string}|null
	 */
	private function pair( array $store, string $id_field, string $secret_field, bool $sandbox ): ?array {
		$client_id = (string) ( $store[ $id_field ] ?? '' );
		$secret    = (string) ( $store[ $secret_field ] ?? '' );

		// Both halves or nothing. Half a credential is not a credential, and
		// reporting it as one produces a gateway that fails at every request.
		if ( '' === $client_id || '' === $secret ) {
			return null;
		}

		return array(
			'secret'    => $secret,
			'mode'      => $sandbox ? 'sandbox' : 'live',
			'client_id' => $client_id,
		);
	}
}
