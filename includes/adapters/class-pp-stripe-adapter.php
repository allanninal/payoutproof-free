<?php
/**
 * Payment Plugins for Stripe WooCommerce (~100,000 installs).
 *
 * Storage: CONFIRMED against woo-stripe-payment 4.0.16 on 2026-09-26 by
 * reading the installed source — see docs/gateway-option-shapes.md.
 *
 *   get_option('woocommerce_stripe_api_settings')
 *     ['mode']            'live' | 'test'
 *     ['secret_key_live']
 *     ['secret_key_test']
 *
 * The option name follows from WC_Stripe_API_Settings declaring
 * `$this->id = 'stripe_api'` and extending WooCommerce's settings API, which
 * prefixes with `woocommerce_` and suffixes with `_settings`.
 *
 * Note the plugin basename: the slug is woo-stripe-payment but the main file
 * is stripe-payments.php, so the basename is not the slug twice over. Getting
 * that wrong produces an adapter that never matches an active plugin and
 * silently reports nothing.
 *
 * This plugin also stores the Stripe account id as ['account_id'] and
 * ['account_id_test'], which would save the /v1/account call the probe makes.
 * We do not use it. It records what was true when the merchant connected, and
 * a key swapped since would leave it pointing at the wrong account — the one
 * thing this plugin must never be wrong about. The API answer is authoritative
 * and costs one request at detection time.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_PP_Stripe_Adapter extends Payoutproof_Stripe_Adapter {

	private const OPTION = 'woocommerce_stripe_api_settings';

	public function plugin_basename(): string {
		return 'woo-stripe-payment/stripe-payments.php';
	}

	public function label(): string {
		return 'Payment Plugins for Stripe';
	}

	public function locate(): ?array {
		$settings = get_option( self::OPTION, array() );

		if ( ! is_array( $settings ) || ! $settings ) {
			return null;
		}

		$test   = 'test' === ( $settings['mode'] ?? 'live' );
		$secret = (string) ( $settings[ $test ? 'secret_key_test' : 'secret_key_live' ] ?? '' );

		if ( '' === $secret ) {
			return null;
		}

		return array( 'secret' => $secret, 'mode' => $test ? 'test' : 'live' );
	}
}
