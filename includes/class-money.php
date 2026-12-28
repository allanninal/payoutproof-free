<?php
/**
 * Minor-unit money handling.
 *
 * One home for the zero-decimal currency list. It was previously duplicated
 * in the verifier, the exporter and the admin screen, which is exactly the
 * kind of triplication that ends with JPY rendering as ¥50.00 in one place
 * and ¥5000 in another.
 *
 * Amounts are integers in minor units everywhere inside the plugin. Floats
 * only appear at the edge, for display or for a CSV cell.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Payoutproof_Money {

	/** Currencies Stripe quotes in whole units — no division by 100. */
	private const ZERO_DECIMAL = array(
		'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
		'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
	);

	public static function is_zero_decimal( string $currency ): bool {
		return in_array( strtolower( $currency ), self::ZERO_DECIMAL, true );
	}

	/** Plain decimal for a CSV cell: no separators, no symbol. */
	public static function decimal( int $minor, string $currency ): string {
		return self::is_zero_decimal( $currency )
			? (string) $minor
			: number_format( $minor / 100, 2, '.', '' );
	}

	/** Human display: thousands separators, currency code. */
	public static function display( int $minor, string $currency ): string {
		$n = self::is_zero_decimal( $currency )
			? number_format( $minor )
			: number_format( $minor / 100, 2 );

		return strtoupper( $currency ) . ' ' . $n;
	}
}
