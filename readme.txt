=== Payoutproof Reconciliation for WooCommerce ===
Contributors: allanninal
Tags: woocommerce, accounting, stripe, paypal, reconciliation
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.5.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop rebuilding payouts in a spreadsheet. Payoutproof turns Stripe, WooPayments and PayPal settlement into journal entries that balance to the cent.

== Description ==

A payout landing in your bank is one net figure: gross sales, less processing fees, less refunds, less chargebacks, adjusted for currency and reserves, covering orders from several days. Nothing in WooCommerce maps it back to the orders behind it — so most stores rebuild it by hand, every month, in a spreadsheet.

Payoutproof decomposes the payout, matches each part to its order, and gives you a journal entry you can post without checking it first. It does this for the Stripe gateway, for WooPayments, and for PayPal.

= Who this plugin is for =

* **Store owners** who dread the monthly reconciliation and want it to take minutes
* **Bookkeepers and accountants** handling WooCommerce clients whose Stripe numbers never quite tie out
* **Anyone on WooPayments**, which never exposes Stripe API keys and therefore cannot be reached by external accounting services at all
* **Stores taking PayPal as well**, which reconciles by period rather than by payout — and can sit alongside Stripe on the same screen

= What you get =

* **Your books tie out, or nothing posts.** Three checks run on every payout. Anything that fails is parked with the reason shown, because a silently wrong entry costs far more than a missing one.
* **Nothing to paste, for most stores.** Payoutproof reads the credentials your gateway already holds and proves they work before claiming anything. It knows where to look in the official Stripe and PayPal gateways, WooPayments, Payment Plugins for Stripe and for PayPal, FunnelKit, and ThemeHigh. You can enter a restricted read-only key instead if you prefer.
* **PayPal, reconciled by period.** PayPal has no payouts — money accumulates in a balance and you withdraw when you choose — so Payoutproof proves the period instead: opening balance, every fee and transaction, withdrawals on their own line, closing balance. Payoutproof reads the credentials from the official PayPal plugin and from Payment Plugins for PayPal; enter a pair by hand only if you use something else.
* **Several currencies in one month.** A period that settles in more than one currency becomes one journal per currency, rather than a single entry that balances and means nothing.
* **Sales tax on its own line.** Where the order records tax and the payment matches it, revenue is credited without the tax and Sales Tax Payable with it, and refunds take it back. Where it cannot be known, the line says "tax not separated" and why.
* **Manual payouts handled properly.** They settle nothing in particular, so they post as clearing-account transfers with the period's activity journalled separately — what remains in clearing is money still at your processor.
* **Each sale shows its order.** Under every journal, each sale, refund and dispute lists the order it came from, linked to that order, with how it was found. When nothing proves a match it says "no order found", and a match that cannot be confirmed is marked probable, not exact: the amount, currency or site differs, the order records another payment, or order numbers are not order ids. Stripe's own metadata is read first, so orders whose payment link was never written are still found.
* **Refunds become refundable again** (paid edition). The same repair restores the payment link on orders that lost it, which also fixes the admin Refund button.
* **One month, one file** (paid edition). Export a manual journal CSV or an audit CSV, scoped to a month so a journal is never labelled with a period it only partly covers.

= Free, and paid with a 14-day trial =

**Free edition:** every payout for the last 90 days reconciled, with its Balanced or Parked status and the journal entry behind it; the order behind each sale, refund and dispute; the period activity for any of the last twelve months; your chart of accounts on each line; and gateway detection, or a key you enter yourself. It reads your payment provider and never writes to it or to your orders, runs nothing in the background and sends nothing. Free to download from [GitHub](https://github.com/allanninal/payoutproof-free/releases/latest), updated from there.

**Paid edition:** adds what takes the figures elsewhere or changes something. The month export as a manual journal CSV or an audit CSV, the repair that restores the payment link on orders that lost it, and `wp payoutproof` for cron and for many stores at once. Plans differ by the number of sites, and every paid plan starts with a 14-day trial that needs no card. [Pricing and the trial](https://www.allanninal.dev/payoutproof/).

== Installation ==

1. Install and activate. Open **WooCommerce → Payoutproof**.
2. Check the gateway it detected. Most stores have nothing to enter. If yours is not listed, add its credentials on the **Connection** tab.
3. Open **Chart of accounts** and set the code each kind of money posts to in your own chart. Save it.
4. Go back to **Payouts**. Expand any row to see the journal entry behind it.
5. In the paid edition, export the month when you are ready to post.

== Screenshots ==

1. Every payout at a glance, and whether anything needs attention before you post
2. Your gateway found without being asked — most stores have nothing to enter
3. A whole month of sales, fees and refunds as one balanced entry
4. Map each kind of money to a code in your own chart of accounts

== External services ==

Payoutproof contacts the external services below. Each is described here
because the plugin sends data to it.

**Stripe** — `api.stripe.com`

Read-only, and it is the point of the plugin: it reads the payouts and balance
transactions on your own Stripe account so it can reconcile them against your
orders. It sends your Stripe secret key as authentication and the date range
being reconciled. It receives payouts, balance transactions, the charges and
refunds behind them, and your account's identifier and currency. When a
transaction names no order, it also reads that payment's PaymentIntent, by its
id, at most 20 per screen load; access to PaymentIntents is optional.

It never writes to Stripe. A read-only restricted key is enough, and if you
give it one it will say so rather than failing part-way through something.
The paid edition's order link repair, which you run yourself from WP-CLI, also
searches Stripe's PaymentIntents by order id. That is a read too; what it
writes is the link on your own order.

Stripe's [terms of service](https://stripe.com/legal/ssa) and [privacy
policy](https://stripe.com/privacy).

**PayPal** — `api-m.paypal.com`, and `api-m.sandbox.paypal.com` in sandbox mode

Also read-only, and only if you connect a PayPal account. It exchanges your
client id and secret for an access token, then calls Transaction Search for the
range being reconciled. It receives the transactions in that range, with their
fees.

Transaction Search needs the `reporting/search/read` scope, which is off by
default on a PayPal REST app. The plugin checks the scope it was granted and
tells you if it is missing, rather than reporting an empty month.

PayPal's [terms of service](https://www.paypal.com/legalhub/useragreement-full)
and [privacy statement](https://www.paypal.com/legalhub/privacy-full).

**Freemius** — `api.freemius.com`, `wp.freemius.com`

Licensing, the trial and updates, provided by Freemius, which is also
the reseller. On activation it asks whether you want to opt in; decline and it
sends nothing beyond an anonymous activation record. Opt in and it sends your
site URL, admin email and WordPress and PHP versions, so licences can be issued
and updates delivered. It never receives payout data, order data, or either set
of gateway credentials.

Their [terms of service](https://freemius.com/terms/) and [privacy
policy](https://freemius.com/privacy/).

**GitHub** — `api.github.com` (free edition only)

The free edition checks for updates by asking GitHub for the latest release of
allanninal/payoutproof-free, at most once every twelve hours, and downloads the
new version from GitHub when you choose to update. The request carries nothing
about your store beyond what any web request does (your server's IP address and
a WordPress user agent). The paid edition does not contact GitHub; it updates
through Freemius.

GitHub's [terms of service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service)
and [privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

== Licensing and privacy ==

The paid edition is sold through Freemius (freemius.com), which is also the reseller and delivers it. The free edition is published on GitHub. There is no wordpress.org listing.

Every paid plan starts with a 14-day trial that needs no card. Plans differ by the number of sites the licence covers, not by what the plugin does.

When a trial or licence ends, Payoutproof goes back to the free edition: it still reconciles your payouts and shows the journals, while the CSV export, order link repair and `wp payoutproof` stop. Your chart of accounts and connection settings are kept. None of it is deleted.

Updates arrive in your WordPress dashboard: for the paid edition through Freemius while the licence is active, for the free edition from GitHub.

Payoutproof is released under the GPL, version 2 or later, like WordPress itself.

What Freemius receives, and what it never receives, is described under External services above, together with links to its terms and privacy policy.

== Frequently Asked Questions ==

= Do I need to paste Stripe API keys? =

No. Payoutproof reads the credentials your existing WooCommerce Stripe gateway already stores, and verifies them against Stripe before using them. If you would rather narrow its access, you can enter a Stripe restricted key with read access to balance, payouts, balance transactions and charges — and nothing else.

= Does it work with PayPal? =

Yes, and it works differently on purpose. PayPal has no payouts to reconcile — funds accumulate in a balance and you withdraw when you choose — so Payoutproof reconciles the period instead, proving opening balance plus activity less withdrawals against PayPal's own running balance. Payoutproof reads PayPal credentials from the official WooCommerce PayPal Payments plugin and from Payment Plugins for PayPal. That plugin keeps old credentials in a previous option when a merchant reconnects, so Payoutproof checks which connection is the current one rather than taking the first pair it finds — reading the stale one would reconcile a month against an account you no longer use, with every total looking entirely reasonable. You can still enter a pair by hand, and it is exchanged for a token before saving so a mistyped character fails at the form.

A PayPal payment is matched to an order only by the transaction id recorded on that order, and a refund through the payment it reverses. PayPal's custom field and invoice number are filled differently by each checkout plugin, so they are not used. A checkout plugin that records no transaction id shows "no order found".

One thing to expect: PayPal credentials created by a checkout plugin usually cannot read transaction history, because Transaction Search is a separate permission that is off by default. Payoutproof detects that specifically and tells you how to enable it, rather than reporting the credential as broken.

= Does it work with WooPayments? =

Yes, and it is one of the few tools that can. WooPayments never exposes Stripe API keys to the merchant, which means external accounting services cannot reach it at all. Payoutproof runs inside WordPress and reads WooPayments data directly. Orders are matched by the payment id recorded on the order. The order reference in the WooPayments transaction report is shown as exact only when the amount and currency also agree with the order, and as probable otherwise, including for converted currencies.

= How is sales tax handled? =

The tax comes from the WooCommerce order behind each sale, including shipping and fee tax, and only when the match is exact, the order is in the same currency as the payment, and the charge is for the order total. It then posts to Sales Tax Payable instead of revenue. A refund takes back the tax WooCommerce recorded on that refund; a refund with no line items takes back the order's tax in proportion, with any odd cent left on revenue. Several such partial refunds, or refunds in different payouts, can leave the tax account a cent out. Payoutproof cannot see that a refunded payment was only partly captured when it was taken in an earlier payout, so check those.

Anything else is marked "tax not separated" and counted. The journal CSV marks every line "Tax Exempt" so that your accounting package imports the figures as they are; its tax return will not pick the sales up from these entries.

= What happens if a payout does not balance? =

It is parked, never posted, and the screen names the check that failed. A journal entry that imports cleanly but is wrong costs far more than one that is missing.

= My payouts are manual rather than automatic. Does that work? =

Yes. A manual payout is an arbitrary withdrawal from your balance, so Stripe cannot tell you which transactions are in it — there genuinely is no such set. Payoutproof books it as a transfer against a clearing account and journals the period's activity separately.

= Which accounting software can I import into? =

The paid edition exports two CSV layouts: a manual journal with a single signed Amount column and continuation-row grouping, which is what most accounting packages accept on import, and an audit CSV with explicit Debit and Credit columns. Direct API posting is planned.

= Is my payment data sent anywhere? =

No. Payoutproof runs entirely inside your WordPress installation and talks only to your payment provider. There is no third-party service in the path, and no copy of your gateway credentials is stored.

= Does it work on multisite or with more than one gateway? =

Yes to both. A store part-migrated from Stripe to WooPayments has both, and each is reconciled separately because each settles into its own bank line.

== Changelog ==

= 0.5.3 =
* Changed: journals now separate sales tax from revenue when the order records it. A sale credits revenue with the amount less tax and Sales Tax Payable with the tax; a refund takes it back, using the tax on the WooCommerce refund or, where that records none, the order's tax in proportion. Both editions.
* Changed: this also redraws months you have already seen. Months exported before 0.5.3 credited tax to revenue: check what you posted before you export or post the same month again. A refund of a sale you posted before 0.5.3 now debits Sales Tax Payable for tax that was never credited to it.
* Where the tax cannot be known, nothing is guessed. The amount posts as before and is marked "tax not separated" with the reason: no linked order (or the order was deleted), a match that is not confirmed, an order in another currency than the payment, a charge that differs from the order total (partial capture, deposit, one payment for several orders), a second charge for the same order, refunds that cannot be told apart, or a dispute on a taxed order. Disputes never reverse tax.
* Set a code for Sales Tax Payable on Chart of accounts. If you cleared that field, the tax line says "no account code set" and the CSV export waits until you set one. A transaction type you code yourself can now be posted to Sales tax payable.
* The journal CSV has the same six columns. TaxRate stays "Tax Exempt" on every line, so your accounting package does not work tax out again on top; the tax is its own line, and the revenue line's description says how much was taken out. The audit CSV has a new last column, Tax.
* Because the tax is its own line, a month's journal CSV can have up to two more lines per journal. The limit of 300 lines per file is unchanged.

= 0.5.2 =
* Fixed: amounts in Bahraini, Jordanian, Kuwaiti, Omani and Tunisian dinars (BHD, JOD, KWD, OMR, TND) were shown and exported ten times too large. They now have three decimal places. If you posted or imported figures in one of these currencies from an earlier version, check those entries and correct them. If your accounting package only takes two decimal places, check the amounts after you import.
* Fixed: Ugandan shilling (UGX) amounts were shown and exported a hundred times too large. Check any UGX entries you posted from an earlier version.
* Fixed: on the 29th, 30th or 31st of a month, the month lists on Period activity and CSV export could show one month twice and leave another out (on 29 December 2026, March appeared twice and February was missing).
* Fixed: order link repair (paid) now compares amounts using the currency's own decimal places. It could accept a dinar payment for a tenth of the order total, and it skipped correct payments in currencies without cents, such as the yen. If you have written repairs on a dinar store, check those orders.

= 0.5.1 =
* Fixed: on a store with automatic payouts, the month's journal and audit CSV no longer also include the "Settlement activity" entry. It carried the same sales, fees and refunds as the payouts, so importing the file booked them twice. If you imported an export from an automatic-payout store before this version, check that month for a duplicated Settlement activity entry and reverse it. Manual-payout stores and PayPal are unchanged.
* Changed: a month with both automatic and manual payouts on one gateway is no longer exported. It says why, and the Payouts and Period activity tabs still show both.

= 0.5.0 =
* Added: a free edition. Every payout reconciled, the journal entry behind it, the period activity, your chart of accounts and gateway detection, with no trial or licence needed. It only reads your payment provider. It is published on GitHub and updates from there.
* Added: the order behind each sale, refund and dispute, under each payout and period journal, linked to the order, with how it was matched, or "no order found". Both editions. The CSV files are unchanged.
* Fixed: WooPayments amounts are labelled with the deposit currency, so a payment the shopper made in another currency is journalled with the balance it reached.
* Changed: without a trial or licence, Payoutproof is the free edition instead of a locked screen. CSV export, order link repair and WP-CLI stay in the paid edition, which still starts with a 14-day trial.

= 0.4.0 =
* Changed: Ledgerline is now called Payoutproof. Same plugin, new name.
* Changed: there is no free version and no payout limit. Every plan starts with a 14-day trial that needs no card. Without a trial or licence, WooCommerce → Payoutproof says so and shows the buttons to start one.
* Changed: the readme now lists every outside service the plugin talks to, and what Freemius receives.
* Changed: the Freemius Contact and Support menu items are gone; help is at landix.ninal@gmail.com.

= 0.3.0 =
* Added: Payoutproof now finds the credentials for five more payment gateways on its own — WooCommerce PayPal Payments, Payment Plugins for Stripe, Payment Plugins for PayPal, FunnelKit Payment Gateway for Stripe, and Stripe for WooCommerce by ThemeHigh. If you use one of these, open WooCommerce → Payoutproof and it should already be connected.
* Added: the Connection tab now separates gateways it found from credentials you entered, and names the source of each.
* Added: when the same payment account is reachable two ways — a key you entered and the gateway plugin it came from — Payoutproof reconciles it once and tells you where else it found it. Previously it reconciled that account twice, which overstated the month.
* Added: if a PayPal credential works but cannot read your transaction history, the screen now says so and how to fix it. Transaction Search has to be enabled on the PayPal app and is off by default; nothing about the error PayPal returns makes that obvious.
* Fixed: PayPal for WooCommerce (the woo-paypal-gateway plugin) is now named as detected-but-unusable rather than ignored. It stores no API credentials, so enter a PayPal client ID and secret to reconcile that account.

= 0.2.0 =
* Added: PayPal. Enter a client ID and secret on the Connection tab and PayPal reconciles alongside Stripe and WooPayments, with its transaction codes mapped to the same buckets and its fees carried at the right sign.
* Added: a period that settles in more than one currency now produces one journal per currency. Previously it was parked, because adding pesos to dollars balances and means nothing.
* Added: period journals are ordered by the value they moved, and a journal that moved none is folded away rather than competing for attention every month.
* Changed: the clearing account is now labelled "Processor Clearing" rather than "Stripe Clearing", since it can hold funds from any gateway. This is a label only — the account code you mapped is untouched.
* Changed: the download is about 665 KB smaller. Store artwork and development files are no longer shipped inside the plugin.

= 0.1.1 =
* Fixed: a Stripe key entered by hand on the Connection tab was never used. The key was stored and verified correctly but the gateway it configured was skipped during detection, so the screen still reported no gateway.
* Fixed: Chart of accounts could not be opened before a gateway was connected. The tab was listed but showed the "no gateway" screen instead, so there was no way to map your chart while evaluating the plugin.
* Hardened: CSV exports now neutralise any cell a spreadsheet would run as a formula. Nothing reaching those cells today comes from outside your store, so no export already produced is affected.

= 0.1.0 =
* First release.
