<?php
/**
 * How much of a sale or refund is sales tax, read from its WooCommerce order.
 *
 * The processor knows nothing about tax, so the only source is the order, and
 * only an order whose match is exact. Where the figure cannot be known this
 * says why and gives no number: the money then posts as it did before, and the
 * line says it was not separated. Nothing is estimated from a rate.
 *
 * One instance per journal. It remembers what each order has already given,
 * so one order's tax is never credited or taken back twice in the same entry.
 * It cannot see other journals.
 */

defined( 'ABSPATH' ) || exit;

final class Payoutproof_Tax_Split {

	/** @var array<int,true> orders whose tax a sale in this journal already carried. */
	private array $credited = array();

	/** @var array<int,int> order id => tax taken back by refunds in this journal. */
	private array $reversed = array();

	public function __construct(
		private Payoutproof_Order_Resolver $orders
	) {}

	/**
	 * @param array<string,mixed> $row      The reconciler's order row: bucket, amount, order_id, confidence.
	 * @param string              $currency The currency the row is booked in.
	 * @return array{tax:int|null,reason:string} tax is in minor units with the
	 *         sign of the amount; a reason means it was not separated.
	 */
	public function of( array $row, string $currency ): array {
		if ( null === $row['order_id'] ) {
			return $this->unknown( 'no_order' );
		}

		if ( 'exact' !== $row['confidence'] ) {
			return $this->unknown( 'unconfirmed' );
		}

		$id    = (int) $row['order_id'];
		$order = $this->orders->order( $id );

		if ( null === $order ) {
			return $this->unknown( 'no_order' );
		}

		$order_tax = Payoutproof_Money::to_minor( (float) $order->get_total_tax(), $currency );

		// A chargeback is not a refund. Whether its tax can be reclaimed is
		// the merchant's tax position, so it is never reversed here.
		if ( 'DISPUTES' === $row['bucket'] ) {
			return 0 === $order_tax ? $this->known( 0 ) : $this->unknown( 'dispute' );
		}

		// The order's figures are in the order's currency. Converting them
		// would need the processor's rate for this payment, per line.
		if ( strtoupper( (string) $order->get_currency() ) !== strtoupper( $currency ) ) {
			return $this->unknown( 'currency' );
		}

		$total  = Payoutproof_Money::to_minor( (float) $order->get_total(), $currency );
		$amount = (int) $row['amount'];

		// Negative fees can leave an order owing negative tax: not a figure to split.
		if ( $order_tax < 0 ) {
			return $this->unknown( 'amount' );
		}

		return 'SALES' === $row['bucket']
			? $this->sale( $id, $amount, $total, $order_tax )
			: $this->refund( $id, $order, $amount, $total, $order_tax, $currency );
	}

	/**
	 * Only a charge for exactly the order total carries the order's tax. A
	 * partial capture, a deposit, or one charge for several orders does not.
	 *
	 * @return array{tax:int|null,reason:string}
	 */
	private function sale( int $id, int $amount, int $total, int $order_tax ): array {
		if ( $amount <= 0 || $amount !== $total || $order_tax > $amount ) {
			return $this->unknown( 'amount' );
		}

		if ( 0 === $order_tax ) {
			return $this->known( 0 );
		}

		if ( isset( $this->credited[ $id ] ) ) {
			return $this->unknown( 'again' );
		}

		$this->credited[ $id ] = true;

		return $this->known( $order_tax );
	}

	/**
	 * The tax on WooCommerce's own refund of this amount where it records any,
	 * otherwise the order's tax in proportion. Half up, so the odd minor unit
	 * stays on revenue: revenue is always the amount less this figure.
	 *
	 * @return array{tax:int|null,reason:string}
	 */
	private function refund( int $id, object $order, int $amount, int $total, int $order_tax, string $currency ): array {
		$refunded = abs( $amount );

		if ( $total <= 0 || $refunded > $total ) {
			return $this->unknown( 'more_than_order' );
		}

		if ( 0 === $order_tax ) {
			return $this->known( 0 );
		}

		$share = (int) round( $refunded * $order_tax / $total );
		$found = array();

		foreach ( $order->get_refunds() as $refund ) {
			if ( Payoutproof_Money::to_minor( abs( (float) $refund->get_amount() ), $currency ) !== $refunded ) {
				continue;
			}

			$found[] = $this->recorded_tax( $refund, $refunded, $currency ) ?? $share;
		}

		$found = array_values( array_unique( $found ) );

		// Which of them this payment is cannot be told apart by amount.
		if ( count( $found ) > 1 ) {
			return $this->unknown( 'refunds_differ' );
		}

		$tax = $found[0] ?? $share;

		// A refund that failed comes back positive and gives the tax back.
		$taken = ( $this->reversed[ $id ] ?? 0 ) + ( $amount < 0 ? $tax : -$tax );

		if ( $tax > $refunded || $taken > $order_tax ) {
			return $this->unknown( 'more_than_order' );
		}

		$this->reversed[ $id ] = $taken;

		return $this->known( $amount < 0 ? -$tax : $tax );
	}

	/**
	 * A WooCommerce refund's own tax, or null when it records none either way.
	 * An amount typed with no items says nothing about tax; items adding up to
	 * the refund with no tax on them say there was none.
	 */
	private function recorded_tax( object $refund, int $refunded, string $currency ): ?int {
		$tax = abs( (float) $refund->get_total_tax() );

		if ( $tax > 0 ) {
			return Payoutproof_Money::to_minor( $tax, $currency );
		}

		$items = 0.0;

		foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$items += abs( (float) $item->get_total() + (float) $item->get_total_tax() );
		}

		return Payoutproof_Money::to_minor( $items, $currency ) === $refunded ? 0 : null;
	}

	/** @return array{tax:int,reason:string} */
	private function known( int $tax ): array {
		return array( 'tax' => $tax, 'reason' => '' );
	}

	/** @return array{tax:null,reason:string} */
	private function unknown( string $reason ): array {
		return array( 'tax' => null, 'reason' => $reason );
	}
}
