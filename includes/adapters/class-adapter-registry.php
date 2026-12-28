<?php
/**
 * Walks active plugins, matches them to adapters, and validates each
 * credential live before registering the account.
 *
 * A store may run several gateways at once — WooPayments alongside the
 * official Stripe plugin is common after a migration. Each is registered as
 * a separate account and reconciled independently. Never merge two Stripe
 * accounts into one ledger; their payouts hit different bank lines.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Adapter_Registry {

	/** @var array<string,Payoutproof_Credential_Adapter> */
	private array $adapters = array();

	/**
	 * The registry as the plugin actually uses it.
	 *
	 * Built here rather than at each call site because there were three call
	 * sites and they drifted. Every one listed the same four adapters, but
	 * only the one in payoutproof.php fired payoutproof_registry_ready — so an
	 * adapter added through the documented extension point was detected in
	 * wp-admin and invisible to WP-CLI, which is the kind of difference
	 * nobody reports as a bug because it looks like the CLI simply not
	 * finding a gateway.
	 *
	 * Adding a fifth adapter now means editing one list. That is the actual
	 * fix; firing the hook twice more would have left the next one to drift.
	 */
	public static function with_defaults(): self {
		$registry = new self();

		// Manual adapters first, so a credential the merchant entered
		// deliberately takes precedence over one found by detection.
		$registry->register( new Payoutproof_Manual_Stripe_Adapter() );
		$registry->register( new Payoutproof_Manual_PayPal_Adapter() );
		$registry->register( new Payoutproof_WC_Stripe_Adapter() );
		$registry->register( new Payoutproof_WooPayments_Adapter() );

		// Then the third-party Stripe gateways, most-installed first. Order
		// between them only decides which label a shared account is reported
		// under, since detect() now keeps one entry per account.
		$registry->register( new Payoutproof_PP_Stripe_Adapter() );
		$registry->register( new Payoutproof_FunnelKit_Stripe_Adapter() );
		$registry->register( new Payoutproof_ThemeHigh_Stripe_Adapter() );

		// PayPal gateways, most-installed first.
		$registry->register( new Payoutproof_PPCP_Adapter() );
		$registry->register( new Payoutproof_PP_PayPal_Adapter() );

		/**
		 * Fires once the built-in adapters are registered.
		 *
		 * @param Payoutproof_Adapter_Registry $registry Accepting further adapters.
		 */
		do_action( 'payoutproof_registry_ready', $registry );

		return $registry;
	}

	public function register( Payoutproof_Credential_Adapter $adapter ): void {
		$key = $adapter->plugin_basename();

		// Keyless adapters would all collide on '', so index them by class.
		$this->adapters[ '' !== $key ? $key : get_class( $adapter ) ] = $adapter;
	}

	/**
	 * Adapters whose plugin is active AND whose credential probes clean.
	 *
	 * One entry per ACCOUNT, not per adapter. Two adapters can reach the same
	 * account — a key the merchant entered by hand alongside the gateway
	 * plugin it came from is the ordinary case, and it gets more ordinary with
	 * every gateway we learn to detect. Returning both would reconcile that
	 * account twice and overstate the month, so the first adapter to reach an
	 * account keeps it and the rest are recorded as superseded.
	 *
	 * First wins, and registration order is therefore load-bearing: manual
	 * adapters are registered first in with_defaults(), which is what makes
	 * the Connection tab's promise that an entered key "takes precedence over
	 * anything detected automatically" true rather than aspirational.
	 *
	 * Only a non-empty account id can collapse a row. A probe that succeeds
	 * without learning the id returns null — Payoutproof_WC_Stripe_Adapter does
	 * exactly this when the /v1/account call fails after /v1/balance passed —
	 * and treating those as equal would merge genuinely different accounts
	 * into one ledger, which is the failure this class exists to prevent.
	 *
	 * @return array<int,array{adapter:Payoutproof_Credential_Adapter,account_id:string,mode:string,superseded:array<int,string>}>
	 */
	public function detect(): array {
		$found  = array();
		$active = $this->active_plugins();

		/** @var array<string,int> account id => index into $found */
		$seen = array();

		foreach ( $this->adapters as $adapter ) {
			// Ask the adapter, never the array key. Keyless adapters are
			// indexed by class name to stop them colliding on '', so reading
			// the key here would test a class name against the active-plugin
			// list, never match, and silently skip every manually entered
			// key — which is exactly the bug this line replaces.
			$basename = $adapter->plugin_basename();

			// An adapter with no plugin behind it — a manually entered key —
			// is chosen by configuration rather than found by detection, so
			// the active-plugin test does not apply to it. locate() returning
			// null is what excludes it when it is not set up.
			if ( '' !== $basename && ! in_array( $basename, $active, true ) ) {
				continue;
			}

			$cred = $adapter->locate();
			if ( null === $cred ) {
				continue;
			}

			$probe = $adapter->probe();
			if ( empty( $probe['ok'] ) ) {
				// Detected but unusable: revoked key, wrong mode, network down.
				// Surface this in the UI — silence here reads as "no gateway found",
				// which sends the merchant hunting for a problem that isn't theirs.
				// Identify by basename where there is one, class name where
				// there is not, so a listener can always tell which adapter
				// failed rather than being handed an empty string.
				do_action(
					'payoutproof_probe_failed',
					'' !== $basename ? $basename : get_class( $adapter ),
					$probe['error'] ?? 'unknown'
				);
				continue;
			}

			$account_id = (string) $probe['account_id'];

			// Already reached by an earlier adapter. Record where else it was
			// found rather than dropping it silently: a merchant who set up
			// two routes to one account should be told we saw both and which
			// one we are using, not left wondering where the second went.
			if ( '' !== $account_id && isset( $seen[ $account_id ] ) ) {
				$found[ $seen[ $account_id ] ]['superseded'][] = $adapter->label();
				continue;
			}

			if ( '' !== $account_id ) {
				$seen[ $account_id ] = count( $found );
			}

			$found[] = array(
				'adapter'    => $adapter,
				'account_id' => $account_id,
				'mode'       => $cred['mode'],
				'superseded' => array(),
			);
		}

		return $found;
	}

	/** @return array<int,string> */
	private function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		return $active;
	}
}
