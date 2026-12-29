<?php
/**
 * Maps ledger buckets to the merchant's own chart of accounts.
 *
 * Free feature on purpose: the mapping screen is useful on its own, it is the
 * natural place to explain what the export will produce, and a merchant who
 * has already mapped their chart is one click from converting.
 *
 * The defaults below follow a widely used starting chart. They are a STARTING POINT,
 * never an assumption — `is_configured()` stays false until the merchant has
 * actually saved the form. Posting fees to account 404 on a chart where 404 is
 * "Motor Vehicle Expenses" is silently, expensively wrong, and the merchant
 * would not find out until their accountant did.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Payoutproof_Account_Map {

	private const OPTION = 'payoutproof_account_map';

	/**
	 * Bucket => [label, default account code, normal balance]
	 *
	 * The label is display only. What is SAVED is keyed by the bucket —
	 * 'CLEARING', 'SALES' — so a label can be reworded freely and every
	 * merchant's mapped account code survives it. A bucket key cannot: rename
	 * one and every store that mapped it silently falls back to the default
	 * code, which is the failure this plugin exists to avoid.
	 *
	 * CLEARING is deliberately not named after a gateway. Payoutproof started
	 * Stripe-only and called it "Stripe Clearing"; it now reconciles PayPal
	 * too, where the same account holds funds a completely different
	 * processor has not yet paid out. "Processor" is the word already used by
	 * Processor Reserve and Processor Advance below.
	 */
	public const BUCKETS = array(
		'CLEARING'      => array( 'Processor Clearing', '090', 'debit' ),
		'CLEARING_BANK' => array( 'Bank Account',      '091', 'debit' ),
		'SALES'    => array( 'Sales Revenue',        '200', 'credit' ),
		'TAX'      => array( 'Sales Tax Payable',    '820', 'credit' ),
		'REFUNDS'  => array( 'Refunds',              '200', 'debit' ),
		'DISPUTES' => array( 'Chargebacks & Fees',   '404', 'debit' ),
		'PLATFORM' => array( 'Processing Fees',      '404', 'debit' ),
		'FX'       => array( 'FX Gain / Loss',       '499', 'debit' ),
		'RESERVES' => array( 'Processor Reserve',    '090', 'debit' ),
		'TRANSFER' => array( 'Internal Transfer',    '090', 'debit' ),
		'ADVANCE'  => array( 'Processor Advance',    '900', 'debit' ),
	);

	/** @var array<string,string> */
	private array $map;

	private bool $configured;

	public function __construct( ?array $stored = null ) {
		$stored = $stored ?? ( function_exists( 'get_option' ) ? get_option( self::OPTION, null ) : null );

		$this->configured = is_array( $stored ) && ! empty( $stored );
		$this->map        = array();

		foreach ( self::BUCKETS as $bucket => [$label, $default, $balance] ) {
			// A saved chart with no sales tax code stays without one: the tax
			// line warns instead of posting to a code nobody chose.
			$fallback = 'TAX' === $bucket && $this->configured ? '' : $default;

			$this->map[ $bucket ] = isset( $stored[ $bucket ] ) && '' !== trim( (string) $stored[ $bucket ] )
				? trim( (string) $stored[ $bucket ] )
				: $fallback;
		}
	}

	/** False until the merchant has reviewed and saved. Export is gated on this. */
	public function is_configured(): bool {
		return $this->configured;
	}

	public function code( string $bucket ): ?string {
		return $this->map[ $bucket ] ?? null;
	}

	public function label( string $bucket ): string {
		return self::default_label( $bucket );
	}

	/**
	 * The shipped label for a bucket, without needing an instance.
	 *
	 * The journal builder names two lines before any mapping exists and used
	 * to spell them out itself, so "Stripe Clearing" lived in three files and
	 * the builder's "Bank" had already drifted from the map's "Bank Account".
	 */
	public static function default_label( string $bucket ): string {
		return self::BUCKETS[ $bucket ][0] ?? $bucket;
	}

	/** @return array<string,string> */
	public function all(): array {
		return $this->map;
	}

	/**
	 * Buckets present in the data that have no account code.
	 *
	 * @param array<int,string> $buckets
	 * @return array<int,string>
	 */
	public function missing( array $buckets ): array {
		$missing = array();

		foreach ( $buckets as $b ) {
			if ( null === $this->code( $b ) || '' === $this->code( $b ) ) {
				$missing[] = $b;
			}
		}

		return $missing;
	}

	/** @param array<string,string> $codes */
	public function save( array $codes ): void {
		$clean = array();

		foreach ( array_keys( self::BUCKETS ) as $bucket ) {
			if ( isset( $codes[ $bucket ] ) ) {
				// Account codes are short alphanumerics; anything else is
				// a paste accident and would fail the import silently.
				$code = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $codes[ $bucket ] );
				if ( '' !== $code ) {
					$clean[ $bucket ] = substr( $code, 0, 10 );
				}
			}
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $clean, false );
		}

		$this->map        = array_merge( $this->map, $clean );
		$this->configured = ! empty( $clean );

		if ( $this->configured && ! isset( $clean['TAX'] ) && isset( $codes['TAX'] ) ) {
			$this->map['TAX'] = '';
		}
	}
}
