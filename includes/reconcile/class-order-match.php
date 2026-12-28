<?php
/**
 * Result of resolving one balance transaction to a WooCommerce order.
 *
 * Carries HOW the match was made, not just whether. A match found by the
 * amount+time heuristic is not the same fact as one found by a Stripe
 * metadata id, and the UI must be able to tell a bookkeeper which is which.
 */

defined( 'ABSPATH' ) || exit;

final class Payoutproof_Order_Match {

	public const VIA_STRIPE_METADATA = 'stripe_metadata';
	public const VIA_ORDER_META      = 'order_meta';
	public const VIA_INTENT_LOOKUP   = 'intent_lookup';
	public const VIA_HEURISTIC       = 'heuristic';
	public const VIA_REPORT          = 'woopayments_report';
	public const VIA_NONE            = 'orphan';

	public function __construct(
		public readonly ?int $order_id,
		public readonly string $method,
		public readonly string $confidence // exact | probable | none
	) {}

	public static function exact( int $order_id, string $method ): self {
		return new self( $order_id, $method, 'exact' );
	}

	public static function probable( int $order_id ): self {
		return new self( $order_id, self::VIA_HEURISTIC, 'probable' );
	}

	/**
	 * A payment named this order, but nothing confirms it or something speaks
	 * against it. Shown as something to check, never as settled.
	 */
	public static function unconfirmed( int $order_id, string $method ): self {
		return new self( $order_id, $method, 'probable' );
	}

	public static function orphan(): self {
		return new self( null, self::VIA_NONE, 'none' );
	}

	/** Heuristic matches must never post silently — a human confirms them. */
	public function needs_review(): bool {
		return 'exact' !== $this->confidence;
	}

	public function matched(): bool {
		return null !== $this->order_id;
	}
}
