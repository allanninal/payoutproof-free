<?php
/**
 * Payment Gateway of Stripe for WooCommerce, by ThemeHigh (~7,000 installs).
 *
 * Storage: CONFIRMED against
 * payment-gateway-stripe-and-woocommerce-integration 5.1.0 on 2026-09-26 by
 * reading the installed source — see docs/gateway-option-shapes.md.
 *
 *   get_option('woocommerce_eh_stripe_pay_settings')
 *     ['sandbox']                      WooCommerce checkbox, 'yes' | 'no'
 *     ['eh_stripe_live_secret_key']
 *     ['eh_stripe_test_secret_key']
 *
 * The field names carry the plugin's own eh_stripe_ prefix INSIDE an option
 * that is already namespaced, which is unusual enough to be worth writing
 * down rather than rediscovering.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_ThemeHigh_Stripe_Adapter extends Payoutproof_Stripe_Adapter {

	private const OPTION = 'woocommerce_eh_stripe_pay_settings';

	public function plugin_basename(): string {
		return 'payment-gateway-stripe-and-woocommerce-integration/payment-gateway-stripe-and-woocommerce-integration.php';
	}

	public function label(): string {
		return 'Stripe for WooCommerce (ThemeHigh)';
	}

	public function locate(): ?array {
		$settings = get_option( self::OPTION, array() );

		if ( ! is_array( $settings ) || ! $settings ) {
			return null;
		}

		// A WooCommerce checkbox stores 'yes'/'no', but accept a real boolean
		// too rather than silently reading the live key on a test store.
		$sandbox = $settings['sandbox'] ?? 'no';
		$test    = 'yes' === $sandbox || true === $sandbox;

		$secret = (string) ( $settings[ $test ? 'eh_stripe_test_secret_key' : 'eh_stripe_live_secret_key' ] ?? '' );

		if ( '' === $secret ) {
			return null;
		}

		return array( 'secret' => $secret, 'mode' => $test ? 'test' : 'live' );
	}
}
