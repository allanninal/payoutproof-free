<?php
/**
 * FunnelKit Payment Gateway for Stripe (~20,000 installs).
 *
 * Storage: CONFIRMED against funnelkit-stripe-woo-payment-gateway 1.15.0.1 on
 * 2026-09-26 by reading the installed source — see
 * docs/gateway-option-shapes.md.
 *
 * This one does NOT use a settings array. Its credentials are top-level
 * options, which is why an adapter modelled on the official plugin's
 * woocommerce_*_settings shape finds nothing here and reports no gateway:
 *
 *   get_option('fkwcs_mode')             'live' | 'test' | 'test_admin_only'
 *   get_option('fkwcs_secret_key')       live
 *   get_option('fkwcs_test_secret_key')  test
 *
 * THE THIRD MODE MATTERS. 'test_admin_only' serves test keys to
 * administrators and live keys to everyone else, so the money customers
 * actually paid went through the LIVE account. Reconciling such a store
 * against the test account would produce a month that balances against an
 * empty ledger and reports that everything is fine.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_FunnelKit_Stripe_Adapter extends Payoutproof_Stripe_Adapter {

	public function plugin_basename(): string {
		return 'funnelkit-stripe-woo-payment-gateway/funnelkit-stripe-woo-payment-gateway.php';
	}

	public function label(): string {
		return 'FunnelKit Payment Gateway for Stripe';
	}

	public function locate(): ?array {
		// Only a wholly test-mode store reconciles against the test account.
		// test_admin_only means customers paid the live one.
		$test   = 'test' === get_option( 'fkwcs_mode', 'test' );
		$secret = (string) get_option( $test ? 'fkwcs_test_secret_key' : 'fkwcs_secret_key', '' );

		if ( '' === $secret ) {
			return null;
		}

		return array( 'secret' => $secret, 'mode' => $test ? 'test' : 'live' );
	}
}
