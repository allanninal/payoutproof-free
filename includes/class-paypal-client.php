<?php
/**
 * PayPal REST client — OAuth, windowing, and the arithmetic normalisation.
 *
 * Stripe hands you a key and you use it. PayPal hands you a client id and a
 * secret which you exchange for a bearer token that lives about nine hours,
 * so there is a whole lifecycle here that the Stripe adapters never needed.
 *
 * Three things in this file are load-bearing and none of them are obvious:
 *
 * 1. THE 31-DAY CEILING IS A CORRECTNESS PROBLEM, NOT A PERFORMANCE ONE.
 *    PayPal's own specification says "the maximum supported range is 31
 *    days". A ninety-day reconciliation is therefore three requests, and the
 *    seams between them are where a transaction gets counted twice or missed
 *    entirely. The windows here are half-open — [start, end) — so a
 *    transaction sitting exactly on a boundary belongs to exactly one slice.
 *
 * 2. PAYPAL'S FEE IS NEGATIVE. Stripe reports fee as a positive number to be
 *    subtracted; PayPal reports it as a signed amount already pointing the
 *    right way (-1.29). Payoutproof's journal builder expects Stripe's
 *    convention, so the sign is flipped here, once, at the edge. Getting this
 *    wrong does not throw — it produces a ledger where every fee is credited
 *    instead of debited, and the totals still look plausible.
 *
 * 3. AMOUNTS ARRIVE AS DECIMAL STRINGS. "29.00", not 2900. Everything inside
 *    Payoutproof is integer minor units, so conversion happens here and uses
 *    Payoutproof_Money's zero-decimal list rather than a bare multiply by 100,
 *    which would turn ¥29 into ¥2900.
 *
 * The token is cached in a transient, not a property, because a scan runs
 * across several requests and re-authenticating on each one is both slow and
 * a good way to meet a rate limit. It is cached for less than its real life
 * so that a token never expires mid-request.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_PayPal_Client {

	private const LIVE    = 'https://api-m.paypal.com';
	private const SANDBOX = 'https://api-m.sandbox.paypal.com';

	/** PayPal's documented ceiling for one Transaction Search request. */
	private const MAX_WINDOW = 31 * DAY_IN_SECONDS;

	/**
	 * A token lives ~9 hours; this caches it for 8. The margin exists so a
	 * token fetched at the start of a long scan cannot expire before the
	 * scan's last request, which would surface as a 401 on request forty of
	 * fifty and look like a permissions problem rather than a clock.
	 */
	private const TOKEN_TTL = 8 * HOUR_IN_SECONDS;

	/**
	 * The scope Transaction Search requires. Ticked by hand on a REST app in
	 * PayPal's developer dashboard, off by default, and PayPal caches tokens
	 * for about nine hours so enabling it is not immediate.
	 */
	private const SCOPE_REPORTING = 'https://uri.paypal.com/services/reporting/search/read';

	private string $client_id;
	private string $secret;
	private string $mode;

	/** Granted scopes from the most recent token, null until one is had. */
	private ?string $scope = null;

	public function __construct( string $client_id, string $secret, string $mode = 'live' ) {
		$this->client_id = $client_id;
		$this->secret    = $secret;
		$this->mode      = 'sandbox' === $mode ? 'sandbox' : 'live';
	}

	private function base(): string {
		return 'sandbox' === $this->mode ? self::SANDBOX : self::LIVE;
	}

	/**
	 * Keyed by client id and mode, never by the secret.
	 *
	 * Two accounts on one site must not share a cached token, and the same
	 * account in sandbox and live must not either — a sandbox token against
	 * the live host is a 401 that reads like a revoked credential.
	 */
	private function cache_key(): string {
		return 'payoutproof_pp_tok_' . md5( $this->mode . '|' . $this->client_id );
	}

	/**
	 * A bearer token, from cache or freshly exchanged.
	 *
	 * @return string|WP_Error
	 */
	public function token( bool $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( $this->cache_key() );

			// Cached as an array since the scope started mattering. A site
			// upgrading mid-token still has the old bare string sitting in a
			// transient for up to eight hours; accept it rather than
			// re-authenticating every request until it expires.
			if ( is_array( $cached ) && ! empty( $cached['token'] ) ) {
				$this->scope = (string) ( $cached['scope'] ?? '' );

				return (string) $cached['token'];
			}

			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$res = wp_remote_post(
			$this->base() . '/v1/oauth2/token',
			array(
				'timeout' => 30,
				'headers' => array(
					// Basic auth, which is the only place the secret appears.
					'Authorization' => 'Basic ' . base64_encode( $this->client_id . ':' . $this->secret ),
					'Accept'        => 'application/json',
				),
				'body'    => array( 'grant_type' => 'client_credentials' ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code >= 400 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			// PayPal echoes nothing sensitive in an auth error, but the
			// request body held the secret, so only the code is reported —
			// the same rule the Stripe adapters follow.
			return new WP_Error(
				'paypal_auth_' . $code,
				is_array( $body ) ? (string) ( $body['error'] ?? 'auth_failed' ) : 'auth_failed'
			);
		}

		$token = (string) $body['access_token'];

		/*
		 * PayPal returns the granted scopes with the token, so whether this
		 * credential can read transaction history is knowable here — before
		 * spending a Transaction Search call to find out the hard way.
		 *
		 * It matters because Transaction Search is off by default on a REST
		 * app and is NOT included in what the checkout plugins obtain during
		 * onboarding. A detected credential will authenticate perfectly and
		 * then be unable to read a single transaction.
		 */
		$this->scope = (string) ( $body['scope'] ?? '' );

		set_transient(
			$this->cache_key(),
			array( 'token' => $token, 'scope' => $this->scope ),
			self::TOKEN_TTL
		);

		return $token;
	}

	/**
	 * Whether the last token granted the scope Transaction Search needs.
	 *
	 * Call token() first. Returns null when no token has been fetched or the
	 * response carried no scope field at all — "unknown" is a different
	 * answer from "no", and reporting a working credential as broken because
	 * PayPal omitted a field would be worse than saying nothing.
	 */
	public function can_read_transactions(): ?bool {
		if ( null === $this->scope ) {
			return null;
		}

		if ( '' === $this->scope ) {
			return null;
		}

		return str_contains( $this->scope, self::SCOPE_REPORTING );
	}

	/** Forget the cached token. Called when a credential changes. */
	public function forget_token(): void {
		$this->scope = null;

		delete_transient( $this->cache_key() );
	}

	/**
	 * A GET against the REST API, retrying once on a 401.
	 *
	 * The retry is the point. A cached token can be invalidated on PayPal's
	 * side before its nominal expiry — a credential rotated elsewhere, a
	 * revoked app — and the only symptom is one 401. Refetching once turns a
	 * failed reconciliation into a slightly slower one. Retrying more than
	 * once would turn a genuinely dead credential into a loop.
	 *
	 * @param array<string,string|int> $params
	 * @return array<string,mixed>|WP_Error
	 */
	private function get( string $path, array $params, bool $retried = false ) {
		$token = $this->token( $retried );

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url = $this->base() . $path . ( $params ? '?' . http_build_query( $params ) : '' );

		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 401 === $code && ! $retried ) {
			return $this->get( $path, $params, true );
		}

		if ( $code >= 400 ) {
			return new WP_Error(
				'paypal_' . $code,
				is_array( $body ) ? (string) ( $body['name'] ?? 'request_failed' ) : 'request_failed'
			);
		}

		return is_array( $body ) ? $body : array();
	}

	/**
	 * Split a span into windows PayPal will accept.
	 *
	 * Half-open: each window is [start, end) and the next begins exactly
	 * where the last ended, so no instant belongs to two windows and none
	 * belongs to neither. The final window's end is the real end, never
	 * rounded up past it — a reconciliation that quietly includes tomorrow
	 * produces a period that will not agree with itself next month.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function windows( int $since, int $until ): array {
		if ( $until <= $since ) {
			return array();
		}

		$out   = array();
		$start = $since;

		while ( $start < $until ) {
			$end = min( $start + self::MAX_WINDOW, $until );

			$out[] = array( $start, $end );

			$start = $end;
		}

		return $out;
	}

	/**
	 * Every transaction that settled in a span, normalised to Payoutproof's
	 * row shape.
	 *
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public function transactions( int $since, int $until ) {
		$rows = array();

		foreach ( self::windows( $since, $until ) as [ $from, $to ] ) {
			$page  = 1;
			$pages = 1;

			do {
				$body = $this->get(
					'/v1/reporting/transactions',
					array(
						'start_date' => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
						// Inclusive at PayPal's end, so a half-open window is
						// expressed by stepping back one second. Without this
						// a transaction on a boundary appears in both slices
						// and the period sums to more than it contains.
						'end_date'   => gmdate( 'Y-m-d\TH:i:s\Z', $to - 1 ),
						'fields'     => 'all',
						'page_size'  => 100,
						'page'       => $page,
					)
				);

				if ( is_wp_error( $body ) ) {
					return $body;
				}

				foreach ( (array) ( $body['transaction_details'] ?? array() ) as $detail ) {
					$row = self::normalise( is_array( $detail ) ? $detail : array() );

					if ( null !== $row ) {
						$rows[] = $row;
					}
				}

				$pages = (int) ( $body['total_pages'] ?? 1 );
				++$page;
			} while ( $page <= $pages );
		}

		return $rows;
	}

	/**
	 * One PayPal transaction_details entry -> one Payoutproof row.
	 *
	 * The journal builder reads type, amount, fee and net and nothing else,
	 * so those four must be right and in Stripe's conventions. The rest is
	 * carried through for the order resolver and for diagnostics.
	 *
	 * @param array<string,mixed> $detail
	 * @return array<string,mixed>|null
	 */
	public static function normalise( array $detail ): ?array {
		$info = $detail['transaction_info'] ?? null;

		if ( ! is_array( $info ) || empty( $info['transaction_id'] ) ) {
			return null;
		}

		$currency = (string) ( $info['transaction_amount']['currency_code'] ?? 'USD' );

		$gross = self::minor( (string) ( $info['transaction_amount']['value'] ?? '0' ), $currency );

		// PayPal's fee is already signed as a deduction (-1.29). Payoutproof
		// inherited Stripe's convention where fee is a positive magnitude and
		// net = amount - fee, so the sign flips here. abs() rather than a
		// negation because a fee refund arrives positive and must not become
		// a negative magnitude.
		$fee_raw = isset( $info['fee_amount']['value'] )
			? self::minor( (string) $info['fee_amount']['value'], $currency )
			: 0;

		$fee = abs( $fee_raw );

		// net follows the sign of the raw fee so a refunded fee still adds.
		$net = $gross + $fee_raw;

		return array(
			'id'          => (string) $info['transaction_id'],
			'type'        => (string) ( $info['transaction_event_code'] ?? '' ),
			'amount'      => $gross,
			'fee'         => $fee,
			'net'         => $net,
			'currency'    => strtolower( $currency ),
			'created'     => strtotime( (string) ( $info['transaction_initiation_date'] ?? '' ) ) ?: 0,
			'status'      => (string) ( $info['transaction_status'] ?? '' ),
			'description' => (string) ( $info['transaction_subject'] ?? '' ),
			// Where WooCommerce's order reference lands. Kept verbatim; the
			// order resolver decides what to do with it.
			'custom'      => (string) ( $info['custom_field'] ?? '' ),
			'invoice'     => (string) ( $info['invoice_id'] ?? '' ),
			// The payment a refund or reversal is about. Only when PayPal says
			// the reference is a transaction: it can also be an order, a
			// subscription or a billing agreement.
			'reference'   => 'TXN' === ( $info['paypal_reference_id_type'] ?? '' )
				? (string) ( $info['paypal_reference_id'] ?? '' )
				: '',
			// PayPal states the balance after each transaction, which Stripe
			// does not. It is the strongest arithmetic check available here.
			'balance'     => isset( $info['ending_balance']['value'] )
				? self::minor( (string) $info['ending_balance']['value'], $currency )
				: null,
		);
	}

	/**
	 * "29.00" -> 2900, and "29" -> 29 for a zero-decimal currency.
	 *
	 * Done as string arithmetic rather than (int) round( $v * 100 ), because
	 * floating point turns 1.15 into 114 often enough to matter on a ledger
	 * that is checked against a bank line to the cent.
	 */
	public static function minor( string $value, string $currency ): int {
		$value = trim( $value );
		$neg   = str_starts_with( $value, '-' );
		$value = ltrim( $value, '+-' );

		if ( Payoutproof_Money::is_zero_decimal( $currency ) ) {
			$minor = (int) preg_replace( '/\D/', '', explode( '.', $value )[0] ?: '0' );

			return $neg ? -$minor : $minor;
		}

		$parts = explode( '.', $value );
		$whole = (int) preg_replace( '/\D/', '', $parts[0] ?: '0' );
		$frac  = str_pad( substr( preg_replace( '/\D/', '', $parts[1] ?? '' ), 0, 2 ), 2, '0' );

		$minor = $whole * 100 + (int) $frac;

		return $neg ? -$minor : $minor;
	}
}
