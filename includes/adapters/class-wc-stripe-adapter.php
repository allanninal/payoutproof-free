<?php
/**
 * Official WooCommerce Stripe Payment Gateway (~700,000 installs).
 *
 * Storage: CONFIRMED against live documentation —
 *   get_option('woocommerce_stripe_settings')['secret_key' | 'test_secret_key']
 *   with 'testmode' => 'yes'|'no' selecting between them.
 *
 * We still prefer the gateway object's own get_option() when WooCommerce has
 * booted, because that path honours any filter or override the site has in
 * place. The raw option read is the fallback, not the primary.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_WC_Stripe_Adapter extends Payoutproof_Stripe_Adapter {

	private const OPTION = 'woocommerce_stripe_settings';

	public function plugin_basename(): string {
		return 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php';
	}

	public function label(): string {
		return 'WooCommerce Stripe Payment Gateway';
	}

	public function locate(): ?array {
		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings ) ) {
			return null;
		}

		$test = isset( $settings['testmode'] ) && 'yes' === $settings['testmode'];
		$mode = $test ? 'test' : 'live';

		// Preferred: ask the gateway, so filters and overrides apply.
		$secret = $this->from_gateway( $test ? 'test_secret_key' : 'secret_key' );

		// Fallback: the stored row.
		if ( '' === $secret ) {
			$secret = (string) ( $settings[ $test ? 'test_secret_key' : 'secret_key' ] ?? '' );
		}

		if ( '' === $secret ) {
			return null;
		}

		return array( 'secret' => $secret, 'mode' => $mode );
	}

	private function from_gateway( string $field ): string {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return '';
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( ! isset( $gateways['stripe'] ) || ! method_exists( $gateways['stripe'], 'get_option' ) ) {
			return '';
		}

		return (string) $gateways['stripe']->get_option( $field, '' );
	}
}
