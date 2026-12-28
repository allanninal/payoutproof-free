<?php
/**
 * What every PayPal adapter does except find the credential.
 *
 * Three of them now — one the merchant typed, two read out of a gateway
 * plugin — and they differ only in where the pair comes from. Everything
 * after that is identical, and one piece of it MUST be identical:
 *
 * THE ACCOUNT ID DERIVATION. PayPal's token response carries no merchant id,
 * so the account is identified by hashing the client id. Two adapters that
 * reach the same PayPal account therefore have to derive the same string, or
 * the registry cannot tell they are the same account and reconciles it twice.
 * That is not a style preference; it is the reason this base exists rather
 * than three copies of one md5 call.
 *
 * A subclass supplies plugin_basename(), label() and locate().
 */

defined( 'ABSPATH' ) || exit;

abstract class Payoutproof_PayPal_Adapter implements Payoutproof_Credential_Adapter {

	protected function client(): ?Payoutproof_PayPal_Client {
		$cred = $this->locate();

		if ( null === $cred ) {
			return null;
		}

		return new Payoutproof_PayPal_Client( $cred['client_id'], $cred['secret'], $cred['mode'] );
	}

	/**
	 * The account this credential belongs to.
	 *
	 * The client id IS the account identity here. PayPal's token response
	 * carries no merchant id, and the endpoints that do report one need
	 * scopes this integration has no reason to hold. Payoutproof only uses
	 * account_id to keep two accounts' books apart, and a client id is
	 * unique per app per account, so it serves that purpose exactly.
	 *
	 * Shared, and final, because two adapters reaching one account must
	 * agree on what to call it.
	 */
	final public static function account_id_for( string $client_id ): string {
		return 'pp_' . substr( md5( $client_id ), 0, 16 );
	}

	/**
	 * Three outcomes, not two.
	 *
	 * A PayPal credential can be perfectly valid and still unable to do the
	 * one thing Payoutproof needs. Transaction Search is a scope that must be
	 * ticked by hand on a REST app; it is off by default and is not among
	 * what the checkout plugins obtain during onboarding. So a detected
	 * credential routinely authenticates and then reads nothing.
	 *
	 * Reporting that as a failed probe would send a merchant to regenerate a
	 * credential that is fine. It gets its own error code so the screen can
	 * say what is actually wrong and how to fix it.
	 *
	 * @return array{ok:bool,account_id:?string,error:?string}
	 */
	public function probe(): array {
		$client = $this->client();

		if ( null === $client ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => 'not_configured' );
		}

		// Forced: a probe answers "does this work right now", and a token
		// cached eight hours ago would let a revoked credential keep
		// reporting healthy.
		$token = $client->token( true );

		if ( is_wp_error( $token ) ) {
			return array( 'ok' => false, 'account_id' => null, 'error' => $token->get_error_code() );
		}

		$cred       = $this->locate();
		$account_id = static::account_id_for( (string) ( $cred['client_id'] ?? '' ) );

		// false means PayPal told us the scope is absent. null means it said
		// nothing about scopes, and assuming the worst there would break a
		// working store on a missing field.
		if ( false === $client->can_read_transactions() ) {
			return array(
				'ok'         => false,
				'account_id' => $account_id,
				'error'      => 'no_transaction_search',
			);
		}

		return array( 'ok' => true, 'account_id' => $account_id, 'error' => null );
	}

	/**
	 * PayPal has no payout objects. Funds accumulate in a balance and the
	 * merchant withdraws when they choose, so there is nothing for a journal
	 * entry to hang from.
	 *
	 * Empty is the correct answer, not a failure — it is what routes this
	 * account down the period reconciliation path.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function payouts( int $since, int $until ): array {
		return array();
	}

	/**
	 * Unreachable by construction: payouts() returns none, so nothing ever
	 * asks for one's components. Present for the interface.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function transactions_for_payout( array $payout, ?array $previous = null ): array {
		return array();
	}

	/** @return array<int,array<string,mixed>> */
	public function transactions_in_period( int $since, int $until ): array {
		$client = $this->client();

		if ( null === $client ) {
			return array();
		}

		$rows = $client->transactions( $since, $until );

		// The adapter contract returns an array. An escaping WP_Error would
		// take the admin screen down on a credential problem.
		return is_wp_error( $rows ) ? array() : $rows;
	}
}
