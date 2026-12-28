<?php
/**
 * The three assertions that gate every emitted journal entry.
 *
 * A payout failing any of these is parked with a diagnostic, never emitted
 * as "close enough". The entire value of the product is that its output is
 * trustworthy without inspection — one silently wrong entry costs more
 * credibility than ten parked ones.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Invariants {

	/** @var array<int,string> */
	private array $failures = array();

	/**
	 * (1) Stripe's own arithmetic: the transactions composing a payout sum
	 * to the payout. A break here means pagination stopped early or a type
	 * was dropped — never a rounding issue, because these are integer minor
	 * units and no division has happened yet.
	 */
	public function sum_matches_payout( int $sum_net, int $payout_amount ): bool {
		if ( $sum_net === $payout_amount ) {
			return true;
		}

		$this->failures[] = sprintf(
			'(1) balance transactions sum to %d, payout is %d, delta %d',
			$sum_net,
			$payout_amount,
			$sum_net - $payout_amount
		);

		return false;
	}

	/** (2) Double-entry integrity. An unbalanced journal is rejected on import anyway. */
	public function balanced( int $debits, int $credits ): bool {
		if ( $debits === $credits ) {
			return true;
		}

		$this->failures[] = sprintf(
			'(2) debits %d != credits %d, delta %d',
			$debits,
			$credits,
			$debits - $credits
		);

		return false;
	}

	/** (3) The bank feed match — the only one the merchant ever checks. */
	public function bank_line_matches( int $bank_line, int $payout_amount ): bool {
		if ( $bank_line === $payout_amount ) {
			return true;
		}

		$this->failures[] = sprintf(
			'(3) bank line %d != payout %d',
			$bank_line,
			$payout_amount
		);

		return false;
	}

	public function passed(): bool {
		return empty( $this->failures );
	}

	/** @return array<int,string> */
	public function failures(): array {
		return $this->failures;
	}
}
