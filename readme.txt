=== MockCard Payment Health ===
Contributors: arixevalabs
Tags: woocommerce, webhooks, stripe, razorpay, payments
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.0.0
License: MIT
License URI: https://opensource.org/license/mit

Check that your WooCommerce Stripe or Razorpay plugin really receives payment webhooks, before orders get stuck on "pending payment".

== Description ==

When webhooks don't reach your payment plugin, customers pay but their orders stay pending. Often nothing tells you: WooCommerce Stripe, for example, answers a wrongly signed webhook with a success code and ignores it. MockCard Payment Health sends your gateway plugin signed test webhooks and checks how it received them:

* reachable at its webhook URL
* signature accepted (WooCommerce Stripe reports this; a wrong webhook secret is the most common cause of ignored Stripe events)
* no redirect in the way (gateways don't follow redirects)
* answers within 5 seconds, so the gateway doesn't retry
* the same webhook twice at the same moment, plus a declined payment, answered without errors

Supported gateways: the official WooCommerce Stripe Gateway, and Razorpay for WooCommerce. A store can use both. The test webhooks refer to payments your store has never seen, so no orders are created or changed and no payments are made. A weekly check emails you if something breaks.

Checks run only in test mode, on a staging copy of your store: test mode is where the protection is proven, so your live store keeps running smoothly. On the live store, the plugin guards production: MockCard's monitoring probes are recognised and skipped before any gateway code runs.

The plugin is free. The checks run on MockCard (mockcard.io) and need a MockCard Pro or Agency account, because the checks and the probe guard use a MockCard project. See "External services" below for exactly what is sent.

== Installation ==

1. Install and activate the plugin on a staging copy of your store, with your gateway in test mode (WooCommerce must be active).
2. In the MockCard dashboard, create a project for your gateway (Stripe or Razorpay) and store your gateway's **test-mode** webhook secret on it.
3. Go to WooCommerce → MockCard and paste your MockCard API key and project ID.
4. Click "Run webhook check now". After that, the check runs weekly and emails the site admin when something breaks.

== Frequently Asked Questions ==

= Can I run the check on my live store? =

No, and the plugin won't. Checks run in test mode, so your live store keeps running smoothly. Install the plugin on a staging copy of your store with the gateway in test mode and run the checks there. On the live store, keep the plugin for its probe guard. When a gateway's settings show it is in live mode, the plugin skips the check and says so.

= Does it create orders or payments? =

No. The test webhooks refer to payments your store has never seen. WooCommerce Stripe logs that it found no matching order; Razorpay for WooCommerce ignores them. No order is created or changed and no card is charged.

= Which gateways are supported? =

The official WooCommerce Stripe Gateway and Razorpay for WooCommerce. The plugin finds them and their webhook URLs itself. The probe guard works with any gateway.

= Why does the Razorpay check show fewer results than Stripe? =

WooCommerce Stripe records whether it accepted each webhook's signature, so the plugin can tell you. Razorpay for WooCommerce doesn't record that, and it confirms payments with Razorpay directly, so for Razorpay the check covers reachability, redirects, speed and simultaneous webhooks.

= Does it work with High-Performance Order Storage (HPOS)? =

Yes. The plugin never reads or writes orders.

= What happens when I delete the plugin? =

Its settings, last result and weekly schedule are removed.

== Screenshots ==

1. A healthy store: WooCommerce Stripe received every test webhook, accepted the signatures, and answered fast, including the same webhook twice at once.
2. A wrong webhook secret caught: WooCommerce Stripe answered 204 but ignored the webhooks. The check shows its reason and how to fix it.
3. On a store whose gateway is in live mode, the check doesn't run and says why.

== External services ==

This plugin connects to MockCard (https://www.mockcard.io), a payment webhook testing service run by Arixeva Labs. Nothing is sent until you enter an API key and either click "Run webhook check now" or the weekly check runs.

What is sent to https://www.mockcard.io/api/v1/runs, and when:

* When a check starts: your MockCard API key (to authenticate), your MockCard project ID, and the list of test scenarios. MockCard answers with the signed test webhooks to deliver.
* When a check ends: for each test webhook, the HTTP status code your store's webhook URL returned and how long it took, and which checks passed or failed (for example "WooCommerce Stripe accepted the signature"). These results appear in your MockCard run history.

No customer data, order data, card numbers or personal information is sent. The test webhooks themselves are delivered by your own site to your own gateway webhook URL.

Production monitoring probes are sent by MockCard to your store only if you set up a monitor in the MockCard dashboard. The plugin verifies them locally with your probe secret; nothing is sent back except the HTTP response.

MockCard terms: https://www.mockcard.io/legal/terms-and-conditions
MockCard privacy policy: https://www.mockcard.io/legal/privacy-policy

== Changelog ==

= 2.0.0 =
* First release.
