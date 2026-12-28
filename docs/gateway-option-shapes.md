# Where each gateway keeps its credentials

Confirmed against real installs on **2026-09-26** with `bin/probe-gateways.sh`,
which installs each plugin into the throwaway e2e site and reads both its
options table and its source.

This file exists because none of these shapes are reliably documented, and
guessing one is the specific failure the manual PayPal adapter warns about:

> An autodetecting adapter that reads the wrong one of two option keys would
> reconcile a month of books against a PayPal account the store no longer
> uses, and every total would look entirely reasonable.

Re-run the prober and update this table before changing any adapter. Record
the plugin version — these shapes move between releases.

## Stripe

| Plugin | Version | Option | Secret fields | Mode |
|---|---|---|---|---|
| `woocommerce-gateway-stripe` (official) | — | `woocommerce_stripe_settings` | `secret_key`, `test_secret_key` | `testmode` = `yes`/`no` |
| `woo-stripe-payment` (Payment Plugins) | 4.0.16 | `woocommerce_stripe_api_settings` | `secret_key_live`, `secret_key_test` | `mode` = `live`/`test` |
| `funnelkit-stripe-woo-payment-gateway` | 1.15.0.1 | **flat options, not an array** | `fkwcs_secret_key`, `fkwcs_test_secret_key` | `fkwcs_mode` |
| `payment-gateway-stripe-and-woocommerce-integration` (ThemeHigh) | 5.1.0 | `woocommerce_eh_stripe_pay_settings` | `eh_stripe_live_secret_key`, `eh_stripe_test_secret_key` | `sandbox` |

Two things worth knowing before writing these adapters:

- **FunnelKit does not use a settings array.** Its credentials are top-level
  options. An adapter written to the official plugin's shape finds nothing.
- **Payment Plugins stores the Stripe account id** as `account_id` /
  `account_id_test`. That adapter can report the account without the extra
  `/v1/account` call the others need at detection time.

## PayPal

`woocommerce-paypal-payments` 4.1.3 keeps credentials in **two** places, and
which one is current is the whole question.

| Option | Fields | Role |
|---|---|---|
| `woocommerce-ppcp-data-common` | `merchant_connected`, `use_sandbox`, `client_id`, `client_secret`, `merchant_id`, `merchant_email`, `merchant_country`, `sandbox_merchant` | The newer store (`GeneralSettings`) |
| `woocommerce-ppcp-settings` | `client_id`, `client_secret`, `merchant_id`, `merchant_email`, `sandbox_on` | The legacy store |

**`merchant_connected` is the tiebreaker**, and it resolves the risk the
docblock left open. The legacy option is not cleared when a merchant
reconnects through the newer onboarding UI, so its pair can be a live-looking
credential for an account the store abandoned.

The rule for the adapter, therefore:

1. Read `woocommerce-ppcp-data-common`. If `merchant_connected` is true and
   both halves are non-empty, use it; mode comes from `use_sandbox`.
2. Only then fall back to `woocommerce-ppcp-settings`, with `sandbox_on`.
3. Never prefer the legacy store. Never merge the two.

### Payment Plugins for PayPal

`pymntpl-paypal-woocommerce` 2.0.27, option `woocommerce_ppcp_api_settings`
(from `APISettings` declaring `$id = 'ppcp_api'`):

| Field | Values |
|---|---|
| `environment` | `sandbox` \| **`production`** — not "live" |
| `client_id_sandbox`, `client_id_production` | suffixed by environment |
| `secret_key_sandbox`, `secret_key_production` | suffixed by environment |

There is no plain `client_id` key. And note the option collides in spirit but
not in fact with the official plugin's `woocommerce-ppcp-settings`: hyphens
there, underscores here.

### `woo-paypal-gateway` holds no API credentials

Confirmed, as suspected. Version 9.2.9 writes
`woocommerce_wpg_paypal_checkout_settings` with exactly
`description`, `icon_type`, `paypal_button_pages`, `show_redirect_icon` —
presentation only. There is nothing for an adapter to read.

No adapter ships for it. The Connection tab should name it as present but
unusable and point at manual entry, which is more useful than silence.

### The scope problem applies to every detected PayPal credential

Transaction Search needs the scope
`https://uri.paypal.com/services/reporting/search/read`, ticked by hand on a
REST app. It is off by default, and PayPal caches tokens for about nine hours,
so enabling it is not immediate.

Credentials obtained through the plugin's onboarding are for checkout, not
reporting. A detected PayPal credential will therefore authenticate and then
be unable to read transactions. The token response carries a `scope` field, so
this is knowable without spending a Transaction Search call on it.
