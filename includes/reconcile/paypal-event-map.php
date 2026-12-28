<?php
/**
 * PayPal transaction_event_code -> ledger bucket.
 *
 * The sibling of balance-transaction-map.php, and deliberately a different
 * shape, because PayPal's taxonomy is a different shape. Stripe has about
 * forty balance transaction types and they can all be listed. PayPal has
 * several hundred T-codes organised into families by their first two digits,
 * and enumerating every one would be a transcription exercise with a
 * transcription error in it.
 *
 * So this maps FAMILIES, with exact-code overrides where the family answer
 * is wrong. T01xx is fees and belongs in PLATFORM; T0106 is the fee PayPal
 * charges you for losing a chargeback, which belongs with the chargeback in
 * DISPUTES. Netting that into processing fees understates dispute cost,
 * which is the number a merchant is actually trying to see.
 *
 * A code whose family is not listed here stays unmapped, and the classifier
 * treats unmapped as a hard error that parks the period rather than dropping
 * the row. That is the whole safety property and it must survive this file:
 * it is better to park a month because T19xx turned up than to emit a
 * journal that silently omits it.
 *
 * Buckets are Payoutproof's, unchanged:
 *   SALES     credit, revenue          REFUNDS   debit, contra-revenue
 *   DISPUTES  debit, expense           PLATFORM  debit, expense
 *   FX        debit/credit             RESERVES  balance sheet
 *   TRANSFER  internal movement        PAYOUT    excluded from the sum
 *
 * PAYOUT deserves a note. Stripe pays out: a discrete object with an id that
 * money arrives against. PayPal does not — funds sit in the balance until the
 * merchant withdraws. A T04xx withdrawal is the closest thing there is, and
 * it is excluded from the period sum for exactly the reason Stripe's payout
 * rows are: counting both the transactions and the movement of their total
 * out of the account double-counts to zero.
 *
 * Confidence is marked per entry. CONFIRMED means the code or family was read
 * from PayPal's published reference; INFERRED means it follows from the family
 * description and has not been seen in real data. An INFERRED mapping that
 * turns out wrong produces a misfiled entry rather than a missing one, so they
 * are listed separately and should be promoted as real data confirms them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(

	/*
	 * Family prefix (first two digits after T) => bucket.
	 * Consulted only when no exact code below matches.
	 */
	'families' => array(
		// CONFIRMED. General payments, subscription payments, checkout
		// payments — every way money arrives from a customer.
		'00' => 'SALES',

		// CONFIRMED. Non-payment fees: withdrawal fees, dispute fees,
		// service charges. Overridden per-code where a fee belongs to a
		// dispute rather than to platform cost.
		'01' => 'PLATFORM',

		// CONFIRMED family, split by code below: T02xx carries both currency
		// conversion and holds, which are not the same kind of thing at all.
		// No family default on purpose — an unlisted T02xx parks rather than
		// guessing between FX and RESERVES.

		// INFERRED. Deposits and credits: bank funding, ACH, bonuses.
		// Money entering the balance from the merchant's own side.
		'03' => 'TRANSFER',

		// CONFIRMED. Withdrawals to a bank account. The payout analogue.
		'04' => 'PAYOUT',

		// INFERRED. PayPal debit card activity and ATM withdrawals: money
		// leaving the balance by another route.
		'05' => 'TRANSFER',
		'06' => 'TRANSFER',
		'07' => 'TRANSFER',

		// INFERRED. Bonuses and incentives. Not revenue from a sale, and
		// not a fee — it is other income, and PLATFORM is where a negative
		// platform cost lands, so it nets correctly against fees.
		'08' => 'PLATFORM',
		'09' => 'PLATFORM',

		// CONFIRMED. Reversals and refunds.
		'11' => 'REFUNDS',

		// CONFIRMED. Chargebacks and adjustments.
		'12' => 'DISPUTES',
		'13' => 'DISPUTES',

		// INFERRED. Holds of various kinds — balance sheet, not P&L.
		'15' => 'RESERVES',
		'20' => 'RESERVES',
	),

	/*
	 * Exact code => bucket. Wins over the family.
	 */
	'codes' => array(
		// CONFIRMED. General currency conversion. Never net this into
		// processing fees — the same rule as Stripe's stripe_fx_fee, and for
		// the same reason: an FX loss is not a cost of accepting the payment.
		'T0200' => 'FX',

		// INFERRED from the family description: the rest of T02xx is holds,
		// reserve holds, and KYC-related fund holds.
		'T0201' => 'FX',
		'T0202' => 'FX',

		// CONFIRMED. The fee charged for a chargeback belongs with the
		// chargeback, not with processing costs.
		'T0106' => 'DISPUTES',

		// CONFIRMED. Chargeback against the merchant.
		'T1201' => 'DISPUTES',

		// CONFIRMED. Refund issued to a customer.
		'T1107' => 'REFUNDS',
	),
);
