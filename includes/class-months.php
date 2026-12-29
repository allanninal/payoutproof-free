<?php
/**
 * The months offered by the two month dropdowns: Period activity (both
 * editions) and CSV export (paid).
 *
 * UTC, like the rest of the plugin's month handling: the chosen value is read
 * back as '<month>-01 00:00:00 UTC' to the end of that month.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Payoutproof_Months {

	/**
	 * @param int      $count How many months, the current one included.
	 * @param int|null $now   Unix time to count back from; null is the clock.
	 * @return array<int,string> 'Y-m', newest first.
	 */
	public static function recent( int $count = 12, ?int $now = null ): array {
		$now    = $now ?? time();
		$year   = (int) gmdate( 'Y', $now );
		$month  = (int) gmdate( 'n', $now );
		$months = array();

		/*
		 * Count whole months from the 1st. strtotime( '-10 months' ) keeps the
		 * day of the month, so on 29 December 2026 it lands on 29 February,
		 * which does not exist, and rolls over into March.
		 */
		for ( $i = 0; $i < $count; $i++ ) {
			$months[] = gmdate( 'Y-m', (int) gmmktime( 0, 0, 0, $month - $i, 1, $year ) );
		}

		return $months;
	}
}
