<?php
/**
 * Merchant-assigned buckets for transaction types Payoutproof does not know.
 *
 * Without this, one unrecognised balance_transaction type parks an entire
 * payout — correct, because guessing where money belongs is worse than
 * refusing, but a dead end for the merchant. Stripe adds types, Connect
 * platforms produce types a plain account never sees, and the ledger cannot
 * ship a map that is complete forever.
 *
 * So the merchant codes the unknown type once and it stays coded. The
 * override is recorded separately from the shipped map so that a later
 * release adding the type officially does not silently change where a
 * merchant's money has been posting: their decision keeps winning.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Payoutproof_Type_Overrides {

	private const OPTION = 'payoutproof_type_overrides';
	private const SEEN   = 'payoutproof_types_seen';

	/** @var array<string,string> type => bucket */
	private array $overrides;

	public function __construct( ?array $stored = null ) {
		$stored = $stored ?? ( function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array() );

		$this->overrides = is_array( $stored ) ? array_filter( $stored, 'is_string' ) : array();
	}

	/**
	 * The shipped map with the merchant's decisions layered on top.
	 *
	 * @param array<string,string> $base
	 * @return array<string,string>
	 */
	public function applied_to( array $base ): array {
		return array_merge( $base, $this->overrides );
	}

	/** @return array<string,string> */
	public function all(): array {
		return $this->overrides;
	}

	/**
	 * Buckets a merchant may assign. PAYOUT is included because a Connect or
	 * platform account can carry payout-shaped types that must be excluded
	 * from the sum rather than posted.
	 *
	 * @return array<string,string>
	 */
	public static function assignable(): array {
		return array(
			'SALES'    => 'Revenue',
			'REFUNDS'  => 'Contra-revenue',
			'TAX'      => 'Sales tax payable',
			'DISPUTES' => 'Chargebacks and dispute fees',
			'PLATFORM' => 'Processing and platform fees',
			'FX'       => 'Currency gain or loss',
			'RESERVES' => 'Processor reserve',
			'TRANSFER' => 'Internal movement',
			'ADVANCE'  => 'Processor advance',
			'PAYOUT'   => 'Exclude from the journal',
		);
	}

	/**
	 * Remember a type we could not map, so the merchant can code it even
	 * after the payout that surfaced it has scrolled out of view.
	 *
	 * @param array<int,string> $types
	 */
	public function remember( array $types ): void {
		if ( ! $types || ! function_exists( 'get_option' ) ) {
			return;
		}

		$seen  = (array) get_option( self::SEEN, array() );
		$fresh = array_values( array_unique( array_merge( $seen, $types ) ) );

		if ( count( $fresh ) !== count( $seen ) ) {
			update_option( self::SEEN, $fresh, false );
		}
	}

	/**
	 * Types seen but still uncoded.
	 *
	 * @param array<string,string> $base
	 * @return array<int,string>
	 */
	public function pending( array $base ): array {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}

		$seen = (array) get_option( self::SEEN, array() );

		return array_values(
			array_filter(
				$seen,
				fn( $t ) => is_string( $t ) && ! isset( $base[ $t ] ) && ! isset( $this->overrides[ $t ] )
			)
		);
	}

	/** @param array<string,string> $map */
	public function save( array $map ): void {
		$valid = self::assignable();
		$clean = array();

		foreach ( $map as $type => $bucket ) {
			$type = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $type ) );

			if ( '' !== $type && isset( $valid[ $bucket ] ) ) {
				$clean[ $type ] = $bucket;
			}
		}

		$this->overrides = array_merge( $this->overrides, $clean );

		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $this->overrides, false );
		}
	}
}
