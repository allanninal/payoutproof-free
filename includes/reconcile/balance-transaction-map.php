<?php
/**
 * Stripe balance_transaction.type -> ledger bucket.
 *
 * Inert data, no WordPress dependency, so the standalone verifier in
 * bin/ and the plugin share exactly one source of truth. An unmapped type
 * is invariant (1) failing in production, so the classifier treats a miss
 * as a hard error rather than dropping the row.
 *
 * Buckets:
 *   SALES     credit, revenue          REFUNDS   debit, contra-revenue
 *   DISPUTES  debit, expense           PLATFORM  debit, expense
 *   FX        debit/credit             RESERVES  balance sheet
 *   TRANSFER  internal movement        PAYOUT    excluded from the sum
 */

return array(
	// Revenue.
	'charge'                            => 'SALES',
	'payment'                           => 'SALES',
	'payment_unreconciled'              => 'SALES',

	// Contra-revenue.
	'refund'                            => 'REFUNDS',
	'payment_refund'                    => 'REFUNDS',
	'refund_failure'                    => 'REFUNDS',
	'payment_failure_refund'            => 'REFUNDS',
	'payment_reversal'                  => 'REFUNDS',

	// Disputes. 'adjustment' is generic in the API but is a chargeback in
	// the overwhelming majority of real payouts — flag it for review rather
	// than assuming.
	'adjustment'                        => 'DISPUTES',

	// Fees that belong to no order.
	'stripe_fee'                        => 'PLATFORM',
	'application_fee'                   => 'PLATFORM',
	'application_fee_refund'            => 'PLATFORM',
	'tax_fee'                           => 'PLATFORM',

	// Currency conversion — never net this into processing fees.
	'stripe_fx_fee'                     => 'FX',

	// Balance-sheet movements.
	'reserve_transaction'               => 'RESERVES',
	'reserved_funds'                    => 'RESERVES',
	'payment_network_reserve_hold'      => 'RESERVES',
	'payment_network_reserve_release'   => 'RESERVES',

	// Internal movement.
	'transfer'                          => 'TRANSFER',
	'transfer_cancel'                   => 'TRANSFER',
	'transfer_failure'                  => 'TRANSFER',
	'transfer_refund'                   => 'TRANSFER',
	'connect_collection_transfer'       => 'TRANSFER',
	'topup'                             => 'TRANSFER',
	'topup_reversal'                    => 'TRANSFER',

	// Financing.
	'advance'                           => 'ADVANCE',
	'advance_funding'                   => 'ADVANCE',
	'anticipation_repayment'            => 'ADVANCE',

	// The payout itself. Returned by the list call and MUST be excluded
	// from the sum or invariant (1) double-counts to zero.
	'payout'                            => 'PAYOUT',
	'payout_cancel'                     => 'PAYOUT',
	'payout_failure'                    => 'PAYOUT',
	'payout_minimum_balance_hold'       => 'PAYOUT',
	'payout_minimum_balance_release'    => 'PAYOUT',
);
