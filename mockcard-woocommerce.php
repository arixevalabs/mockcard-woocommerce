<?php
/**
 * Plugin Name:          MockCard Payment Health
 * Plugin URI:           https://www.mockcard.io/docs
 * Description:          Checks that your WooCommerce Stripe or Razorpay plugin really receives payment webhooks: reachable, correctly signed, no redirects, fast, and safe when the same webhook arrives twice at once. Guards production against MockCard's monitoring probes.
 * Version:              2.0.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Arixeva Labs
 * Author URI:           https://www.mockcard.io
 * License:              MIT
 * License URI:          https://opensource.org/license/mit
 * Text Domain:          mockcard-payment-health
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * Bootstrap: loads the bundled probe verifier and the plugin classes. Author: Arixeva Labs <hello@arixevalabs.com>
 */

defined('ABSPATH') || exit;

define('MOCKCARD_WOO_VERSION', '2.0.0');
define('MOCKCARD_WOO_DIR', __DIR__);

require_once __DIR__ . '/lib/mockcard-php/Probe.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-probe-guard.php';
require_once __DIR__ . '/includes/class-gateways.php';
require_once __DIR__ . '/includes/class-health.php';
require_once __DIR__ . '/includes/class-webhook-check.php';
require_once __DIR__ . '/includes/class-plugin.php';

MockCardWoo\Probe_Guard::register();
MockCardWoo\Plugin::register();
register_activation_hook(__FILE__, [MockCardWoo\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [MockCardWoo\Plugin::class, 'deactivate']);

// The plugin never reads or writes orders, so High-Performance Order Storage works.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
