<?php
/**
 * Payment Plugins for PayPal WooCommerce (~80,000 installs).
 *
 * Storage: CONFIRMED against pymntpl-paypal-woocommerce 2.0.27 on 2026-09-26
 * by reading the installed source — see docs/gateway-option-shapes.md.
 *
 *   get_option('woocommerce_ppcp_api_settings')
 *     ['environment']               'sandbox' | 'production'
 *     ['client_id_sandbox']    ['client_id_production']
 *     ['secret_key_sandbox']   ['secret_key_production']
 *
 * Two things here would be guessed wrong. The live environment is called
 * "production", not "live" — reading `client_id_live` finds nothing and
 * reports no gateway. And the fields are suffixed by environment rather than
 * the plugin keeping two blocks, which is why there is no `client_id` key at
 * all.
 *
 * The option name follows from APISettings declaring $id = 'ppcp_api' on
 * WooCommerce's settings API. Note it collides in spirit but not in fact with
 * the official plugin's `woocommerce-ppcp-settings`: hyphens there,
 * underscores here, different options entirely.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_PP_PayPal_Adapter extends Payoutproof_PayPal_Adapter {

	private const OPTION = 'woocommerce_ppcp_api_settings';

	public function plugin_basename(): string {
		return 'pymntpl-paypal-woocommerce/pymntpl-paypal-woocommerce.php';
	}

	public function label(): string {
		return 'Payment Plugins for PayPal';
	}

	public function locate(): ?array {
		$settings = get_option( self::OPTION, array() );

		if ( ! is_array( $settings ) || ! $settings ) {
			return null;
		}

		$env     = 'sandbox' === ( $settings['environment'] ?? 'production' ) ? 'sandbox' : 'production';
		$client  = (string) ( $settings[ "client_id_{$env}" ] ?? '' );
		$secret  = (string) ( $settings[ "secret_key_{$env}" ] ?? '' );

		if ( '' === $client || '' === $secret ) {
			return null;
		}

		return array(
			'secret'    => $secret,
			// Payoutproof says sandbox/live; this plugin says sandbox/production.
			'mode'      => 'sandbox' === $env ? 'sandbox' : 'live',
			'client_id' => $client,
		);
	}
}
