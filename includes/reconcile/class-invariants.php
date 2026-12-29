<?php
/**
 * The assertions that gate every emitted journal entry.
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

	/**
	 * (5) Separating sales tax only moves money between two lines of the same
	 * entry: no row gives up more than it holds, or in the other direction,
	 * and the tax lines add up to exactly what the rows gave up. (4), the
	 * unmapped types, is checked by the reconciler.
	 *
	 * @param array<int,array<string,mixed>> $transactions
	 * @param array<int,array<string,mixed>> $lines
	 */
	public function tax_split( array $transactions, array $lines ): bool {
		$expected = 0;
		$posted   = 0;

		foreach ( $transactions as $txn ) {
			$tax    = (int) ( $txn['pp_tax'] ?? 0 );
			$amount = (int) ( $txn['amount'] ?? 0 );

			if ( 0 !== $tax && ( abs( $tax ) > abs( $amount ) || ( $tax > 0 ) !== ( $amount > 0 ) ) ) {
				$this->failures[] = sprintf( '(5) tax %d does not fit a transaction of %d', $tax, $amount );

				return false;
			}

			$expected += $tax;
		}

		// A type the merchant coded as sales tax has its own line; only the
		// lines split out of sales and refunds are counted here.
		foreach ( $lines as $line ) {
			if ( ! empty( $line['split'] ) ) {
				$posted += (int) $line['credit'] - (int) $line['debit'];
			}
		}

		if ( $posted === $expected ) {
			return true;
		}

		$this->failures[] = sprintf( '(5) tax lines post %d, the transactions hold %d', $posted, $expected );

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
