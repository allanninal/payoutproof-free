<?php
/**
 * Turns a payout's balance transactions into a balanced journal entry.
 *
 * Pure: no WordPress, no database, no network. That is deliberate — this is
 * the arithmetic the entire product rests on, so it must be testable against
 * fixtures in isolation. Both the standalone verifier in bin/ and the plugin
 * use this one implementation.
 *
 * The algebra, which is worth stating because it makes invariant (2) a
 * consequence rather than a coincidence:
 *
 *   Stripe guarantees  sum(net) == payout          ... invariant (1)
 *   and by definition  net = amount - fee
 *   therefore          sum(amount) = payout + sum(fee)
 *   splitting amount into positives P and negatives N:
 *                      P + N = payout + sum(fee)
 *                      P     = payout + sum(fee) + (-N)
 *   where              credits = P
 *   and                debits  = payout + sum(fee) + (-N)
 *   hence              debits == credits            ... invariant (2)
 *
 * So if (2) fails while (1) holds, the bug is in this class, not in the data.
 *
 * Sales tax moves part of a sale or refund from its own line to the tax
 * account. It changes no total, so the algebra above is unaffected. The figure
 * arrives on the transaction as 'pp_tax' (see Payoutproof_Tax_Split);
 * 'pp_tax_unknown' marks one whose tax could not be read.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Payoutproof_Journal_Builder {

	/** Buckets whose amounts can contain sales tax, and what to call one row of each. */
	private const TAXED = array( 'SALES' => 'sale', 'REFUNDS' => 'refund' );

	/** @param array<string,string> $map type => bucket */
	public function __construct( private array $map ) {}

	/**
	 * @param array<int,array<string,mixed>> $transactions
	 * @return array{
	 *   lines:array<int,array{bucket:string,account:string,source:string,debit:int,credit:int,tax?:int,split?:bool}>,
	 *   debits:int, credits:int, sum_net:int, unmapped:array<int,string>,
	 *   buckets:array<string,array{amount:int,fee:int,n:int}>
	 * }
	 */
	public function build( array $transactions, int $payout_amount ): array {
		$buckets  = array();
		$sum_net  = 0;
		$unmapped = array();

		foreach ( $transactions as $txn ) {
			$type = (string) ( $txn['type'] ?? '' );

			if ( ! isset( $this->map[ $type ] ) ) {
				if ( '' !== $type ) {
					$unmapped[ $type ] = true;
				}
				continue;
			}

			$bucket = $this->map[ $type ];

			// The payout's OWN balance transaction is returned by the list
			// call. Left in, the sum cancels to zero and invariant (1) passes
			// for entirely the wrong reason.
			if ( 'PAYOUT' === $bucket ) {
				continue;
			}

			$tax = isset( self::TAXED[ $bucket ] ) ? (int) ( $txn['pp_tax'] ?? 0 ) : 0;

			$buckets[ $bucket ]['amount'] = ( $buckets[ $bucket ]['amount'] ?? 0 ) + (int) ( $txn['amount'] ?? 0 ) - $tax;
			$buckets[ $bucket ]['tax']    = ( $buckets[ $bucket ]['tax'] ?? 0 ) + $tax;
			$buckets[ $bucket ]['tax_n']  = ( $buckets[ $bucket ]['tax_n'] ?? 0 ) + ( $tax ? 1 : 0 );

			$buckets[ $bucket ]['unknown'] = ( $buckets[ $bucket ]['unknown'] ?? 0 ) + ( empty( $txn['pp_tax_unknown'] ) ? 0 : 1 );
			$buckets[ $bucket ]['fee']    = ( $buckets[ $bucket ]['fee'] ?? 0 ) + (int) ( $txn['fee'] ?? 0 );
			$buckets[ $bucket ]['n']      = ( $buckets[ $bucket ]['n'] ?? 0 ) + 1;

			$sum_net += (int) ( $txn['net'] ?? 0 );
		}

		ksort( $buckets );

		$lines   = array();
		$debits  = 0;
		$credits = 0;

		// The bank line. This is invariant (3) by construction.
		$lines[] = $this->line( 'CLEARING', Payoutproof_Account_Map::default_label( 'CLEARING' ), 'payout.amount', $payout_amount, 0 );
		$debits += $payout_amount;

		foreach ( $buckets as $name => $b ) {
			$amount = (int) $b['amount'];
			$fee    = (int) $b['fee'];
			$source = $b['n'] . ' txn' . ( $b['unknown'] ? ', tax not separated on ' . $b['unknown'] : '' );
			$extra  = $b['tax'] ? array( 'tax' => (int) $b['tax'] ) : array();

			if ( $amount > 0 ) {
				$lines[]  = $this->line( $name, $name, $source, 0, $amount ) + $extra;
				$credits += $amount;
			} elseif ( $amount < 0 ) {
				$lines[] = $this->line( $name, $name, $source, -$amount, 0 ) + $extra;
				$debits += -$amount;
			}

			// Every fee is a debit regardless of which bucket carried it.
			//
			// Fees on sales are ordinary processing charges and belong in the
			// processing-fee account, not in revenue. A fee carried by any
			// other bucket stays with that bucket — a dispute fee is part of
			// the cost of the dispute, and an accountant looking at
			// chargeback expense expects to see it there.
			if ( 0 !== $fee ) {
				$fee_bucket = ( 'SALES' === $name ) ? 'PLATFORM' : $name;
				$lines[]    = $this->line( $fee_bucket, $name . ' fees', 'bt.fee', $fee, 0 );
				$debits    += $fee;
			}
		}

		// Sales and refunds are posted separately, so a period with both shows
		// what was charged and what was given back rather than only the net.
		foreach ( self::TAXED as $name => $noun ) {
			$tax = (int) ( $buckets[ $name ]['tax'] ?? 0 );

			if ( 0 === $tax ) {
				continue;
			}

			$n       = (int) $buckets[ $name ]['tax_n'];
			$lines[] = $this->line(
				'TAX',
				Payoutproof_Account_Map::default_label( 'TAX' ),
				'tax on ' . $n . ' ' . $noun . ( 1 === $n ? '' : 's' ),
				max( 0, -$tax ),
				max( 0, $tax )
			) + array( 'split' => true );

			$debits  += max( 0, -$tax );
			$credits += max( 0, $tax );
		}

		return array(
			'lines'    => $lines,
			'debits'   => $debits,
			'credits'  => $credits,
			'sum_net'  => $sum_net,
			'unmapped' => array_keys( $unmapped ),
			'buckets'  => $buckets,
		);
	}

	/**
	 * A period's activity journal — the other half of the manual-payout model.
	 *
	 * Identical bucketing to build(), but the clearing line is the NET change
	 * in the Stripe balance over the period rather than a payout amount,
	 * because no payout is involved. Sales, fees, refunds and disputes post
	 * exactly as they do for an automatic payout; only the balancing line
	 * differs.
	 *
	 * It balances by the same algebra: sum(net) = P + N - sum(fee), so
	 * debits = sum(net) + (-N) + sum(fee) = P = credits.
	 *
	 * Pair this with build_transfer() per payout and the clearing account
	 * carries the money still held at Stripe.
	 *
	 * @param array<int,array<string,mixed>> $transactions
	 * @return array{lines:array<int,array<string,mixed>>,debits:int,credits:int,
	 *               sum_net:int,unmapped:array<int,string>,buckets:array<string,mixed>}
	 */
	public function build_activity( array $transactions ): array {
		$net = 0;

		foreach ( $transactions as $txn ) {
			$type = (string) ( $txn['type'] ?? '' );

			// Payout rows move money OUT of the balance and are booked by
			// build_transfer(); counting them here would double-count.
			if ( isset( $this->map[ $type ] ) && 'PAYOUT' === $this->map[ $type ] ) {
				continue;
			}

			$net += (int) ( $txn['net'] ?? 0 );
		}

		$je = $this->build( $transactions, $net );

		// build() labels the balancing line as a payout; for a period it is
		// the movement in the Stripe balance.
		$je['lines'][0]['source'] = 'period net';

		return $je;
	}

	/**
	 * A manual payout's journal.
	 *
	 * Manual payouts have no components, and that is not an API gap — it is
	 * what a manual payout IS. An automatic payout settles a specific set of
	 * transactions, so Stripe can enumerate them. A manual payout is an
	 * arbitrary withdrawal from the available balance, so there is nothing to
	 * enumerate. Both the balance_transactions filter and the Payout
	 * Reconciliation report refuse one, with the same reason.
	 *
	 * So the money moves in two independent journals, which is also how an
	 * accountant would do it by hand:
	 *
	 *   activity (per period)   DR Clearing   CR Sales / Tax
	 *                           DR Fees, Refunds, Disputes
	 *   payout   (per transfer) DR Bank       CR Clearing
	 *
	 * The clearing balance is then the money still held at Stripe, which is
	 * independently checkable against the Stripe balance — a stronger control
	 * than anything payout-attribution would give.
	 *
	 * Attributing activity to a manual payout is not merely imprecise, it is
	 * wrong: withdraw 500 of a 1,000 balance and the window's activity cannot
	 * equal the payout by construction.
	 *
	 * @return array{lines:array<int,array<string,mixed>>,debits:int,credits:int,
	 *               sum_net:int,unmapped:array<int,string>,buckets:array<string,mixed>}
	 */
	public function build_transfer( int $payout_amount ): array {
		return array(
			'lines'    => array(
				$this->line( 'CLEARING_BANK', Payoutproof_Account_Map::default_label( 'CLEARING_BANK' ), 'payout.amount', $payout_amount, 0 ),
				$this->line( 'CLEARING', Payoutproof_Account_Map::default_label( 'CLEARING' ), 'payout.amount', 0, $payout_amount ),
			),
			'debits'   => $payout_amount,
			'credits'  => $payout_amount,
			'sum_net'  => $payout_amount,
			'unmapped' => array(),
			'buckets'  => array(),
		);
	}

	/** @return array{bucket:string,account:string,source:string,debit:int,credit:int} */
	private function line( string $bucket, string $account, string $source, int $debit, int $credit ): array {
		return compact( 'bucket', 'account', 'source', 'debit', 'credit' );
	}
}
