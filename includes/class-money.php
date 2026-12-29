<?php
/**
 * Minor-unit money handling.
 *
 * One home for how many decimal places a currency's minor unit has. The
 * zero-decimal list was previously duplicated in the verifier, the exporter
 * and the admin screen, which is exactly the kind of triplication that ends
 * with JPY rendering as ¥50.00 in one place and ¥5000 in another.
 *
 * Amounts are integers in minor units everywhere inside the plugin, at the
 * scale Stripe uses (https://docs.stripe.com/currencies). Floats only appear
 * at the edge: a WooCommerce order total coming in, or a figure going out to
 * the screen or a CSV cell.
 *
 * A three-decimal currency is written with all three places. Rounding each
 * line to two would leave a journal that no longer balances, so a package that
 * only takes two is for the merchant to see on import, not for us to hide.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Payoutproof_Money {

	/**
	 * Currencies Stripe quotes in whole units. UGX is not one: it has no cents,
	 * but Stripe still sends it in hundredths (500 is 5 shillings). ISK is the
	 * same, and HUF and TWD are whole units for payouts only as a rule about
	 * which amounts are allowed, not about their scale.
	 */
	private const ZERO_DECIMAL = array(
		'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
		'pyg', 'rwf', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
	);

	/** Currencies quoted in thousandths. */
	private const THREE_DECIMAL = array( 'bhd', 'jod', 'kwd', 'omr', 'tnd' );

	/** Decimal places of the currency's minor unit: 0, 2 or 3. */
	public static function exponent( string $currency ): int {
		$currency = strtolower( $currency );

		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return 0;
		}

		return in_array( $currency, self::THREE_DECIMAL, true ) ? 3 : 2;
	}

	public static function is_zero_decimal( string $currency ): bool {
		return 0 === self::exponent( $currency );
	}

	/** A major-unit figure, such as an order total, in minor units. */
	public static function to_minor( float $major, string $currency ): int {
		return (int) round( $major * ( 10 ** self::exponent( $currency ) ) );
	}

	/** Plain decimal for a CSV cell: no separators, no symbol. */
	public static function decimal( int $minor, string $currency ): string {
		$places = self::exponent( $currency );

		return 0 === $places
			? (string) $minor
			: number_format( $minor / ( 10 ** $places ), $places, '.', '' );
	}

	/** Human display: thousands separators, currency code. */
	public static function display( int $minor, string $currency ): string {
		$places = self::exponent( $currency );

		return strtoupper( $currency ) . ' ' . number_format( $minor / ( 10 ** $places ), $places );
	}
}
