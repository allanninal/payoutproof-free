<?php

/**
 * Plugin Name:       Payoutproof Reconciliation for WooCommerce
 * Description:       Turns payment-processor payouts into accounting journal entries that balance to the cent against the bank deposit.
 * Version:           0.5.3
 * Plugin URI:        https://www.allanninal.dev/payoutproof/
 * Author:            Allan Ninal
 * Author URI:        https://allanninal.dev
 * License:           GPL-2.0-or-later
 * Text Domain:       payoutproof
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 *
 *
 * Two editions from this one codebase (since 0.5.0, Allan 2026-12-28):
 *
 *   Free  — presents: every payout reconciled, the journal entry behind it,
 *           the period activity, the chart of accounts and the connection
 *           settings. It never writes to the gateway or to an order, runs
 *           nothing in the background and sends nothing. Freemius builds it by
 *           deleting /premium/ and every code path marked premium-only, so the
 *           paid code is absent from the free zip, not switched off. It is
 *           published on GitHub (allanninal/payoutproof-free) and updates
 *           from there.
 *   Paid  — adds what takes the figures elsewhere or changes something: the
 *           journal and audit CSV export, order link repair and
 *           `wp payoutproof`. 14-day trial.
 *
 * bin/build-free.php checks the free zip and refuses one that carries any
 * paid file, class or marker.
 */
defined( 'ABSPATH' ) || exit;
// The other edition is already loaded: somebody is activating the paid plugin
// over the free one (or the reverse). Loading the code twice is a fatal error,
// so this copy only tells Freemius where it lives, which makes it deactivate
// the other on activation. Freemius rewrites `true` to `false` in the free build.
if ( defined( 'PAYOUTPROOF_VERSION' ) ) {
    if ( function_exists( 'payoutproof_fs' ) && payoutproof_fs() ) {
        payoutproof_fs()->set_basename( false, __FILE__ );
    }
    return;
}
define( 'PAYOUTPROOF_VERSION', '0.5.3' );
define( 'PAYOUTPROOF_FILE', __FILE__ );
define( 'PAYOUTPROOF_PATH', plugin_dir_path( __FILE__ ) );
/**
 * Freemius bootstrap. Must run before any other plugin code so that the
 * license state is known when features register themselves.
 *
 * id and public_key below are the PRODUCT's, not the developer account's.
 * The two look alike and are easy to confuse; using the developer pair here
 * yields a plugin that silently fails to license. Both of these are public
 * by design and belong in version control. The developer secret key does not.
 *
 * Returns null when the SDK is not installed. Licence checks go through
 * payoutproof_is_premium(); anything else that calls the return value has to
 * allow for null.
 */
if ( !function_exists( 'payoutproof_fs' ) ) {
    function payoutproof_fs() {
        global $payoutproof_fs;
        if ( !isset( $payoutproof_fs ) ) {
            $sdk = PAYOUTPROOF_PATH . 'vendor/freemius/wordpress-sdk/start.php';
            /*
             * A shipped zip always carries vendor/, so this only ever matters
             * for a checkout — which is exactly what CI is. Unguarded, the
             * require fataled the plugin on activation and took the whole
             * browser suite with it. Returning null instead leaves the free
             * edition, which is the honest answer when there is no SDK to ask.
             */
            if ( !file_exists( $sdk ) ) {
                $payoutproof_fs = null;
                return null;
            }
            require_once $sdk;
            $payoutproof_fs = fs_dynamic_init( array(
                'id'               => '39925',
                'slug'             => 'payoutproof',
                'type'             => 'plugin',
                'public_key'       => 'pk_13b17a335902e160260148e018e93',
                'is_premium'       => false,
                'is_premium_only'  => false,
                'premium_suffix'   => 'Pro',
                'is_org_compliant' => false,
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'trial'            => array(
                    'days'               => 14,
                    'is_require_payment' => false,
                ),
                'menu'             => array(
                    'slug'    => 'payoutproof',
                    'parent'  => array(
                        'slug' => 'woocommerce',
                    ),
                    'contact' => false,
                    'support' => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $payoutproof_fs;
    }

    /**
     * The single licence predicate. Everything gates on this, so a missing SDK,
     * the free build and an expired licence all degrade the same way instead of
     * fataling in three places. An active trial answers true: Freemius counts
     * it as premium.
     */
    function payoutproof_is_premium() : bool {
        $fs = payoutproof_fs();
        // is_premium() is the build: true in the paid zip, false in the free
        // one Freemius generates. can_use_premium_code() is the licence or
        // trial. Not the SDK's premium-only variant of that call: Freemius
        // deletes every premium-only function from the free build, the SDK's
        // own included, so calling it there would be a fatal error.
        return $fs && $fs->is_premium() && $fs->can_use_premium_code();
    }

    payoutproof_fs();
    do_action( 'payoutproof_fs_loaded' );
}
require_once PAYOUTPROOF_PATH . 'includes/class-github-updater.php';
// The free edition updates from its GitHub releases. The paid edition updates
// from Freemius, so the updater must never run there: it would offer a paying
// store the free zip. Freemius sets is_premium to false only in the free build.
if ( payoutproof_fs() && !payoutproof_fs()->is_premium() ) {
    ( new Payoutproof_GitHub_Updater(PAYOUTPROOF_FILE, PAYOUTPROOF_VERSION) )->boot();
}
/**
 * The reading half, which both editions share. The classes below are only
 * declared here; the paid ones are in premium/ and are loaded from
 * plugins_loaded, after the licence has been checked.
 */
require_once PAYOUTPROOF_PATH . 'includes/class-months.php';
require_once PAYOUTPROOF_PATH . 'includes/class-money.php';
// After Money: the PayPal client converts decimal strings to minor units and
// asks Money which currencies have no minor unit to convert to.
require_once PAYOUTPROOF_PATH . 'includes/class-paypal-client.php';
require_once PAYOUTPROOF_PATH . 'includes/class-account-map.php';
require_once PAYOUTPROOF_PATH . 'includes/class-type-overrides.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/interface-credential-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-adapter-registry.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-manual-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/abstract-paypal-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-manual-paypal-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-ppcp-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-pp-paypal-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/abstract-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-wc-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-pp-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-funnelkit-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-themehigh-stripe-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/adapters/class-woopayments-adapter.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-classifier.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-invariants.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-journal-builder.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-order-match.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-order-resolver.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-tax-split.php';
require_once PAYOUTPROOF_PATH . 'includes/reconcile/class-reconciler.php';
require_once PAYOUTPROOF_PATH . 'includes/admin/class-admin.php';
add_action( 'plugins_loaded', function () {
    if ( !class_exists( 'WooCommerce' ) ) {
        return;
    }
    $registry = Payoutproof_Adapter_Registry::with_defaults();
    /*
     * The paid code, only with a trial or licence: without one this is the
     * free edition, and class-cli.php, which registers its command as it
     * loads, is never read — so there is no `wp payoutproof` at all.
     *
     * Premium code loads BEFORE the admin screen boots, so that the
     * screen's class_exists() check for the export reflects reality rather
     * than load order.
     *
     * Loaded by discovery rather than by name, so a build that arrives
     * without /premium/ degrades to a no-op instead of a fatal.
     */
    if ( payoutproof_is_premium() ) {
        foreach ( ( glob( PAYOUTPROOF_PATH . 'premium/class-*.php' ) ?: array() ) as $premium_file ) {
            require_once $premium_file;
        }
    }
    if ( is_admin() ) {
        ( new Payoutproof_Admin($registry) )->boot();
    }
} );
/** Declare HPOS compatibility — order meta lookups target wc_orders_meta. */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PAYOUTPROOF_FILE, true );
    }
} );