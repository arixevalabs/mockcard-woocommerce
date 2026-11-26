<?php
/**
 * Runs when the plugin is deleted from Plugins: removes its settings, last result and scheduled check.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/class-plugin.php';

foreach (MockCardWoo\Plugin::ALL_OPTIONS as $mockcard_woo_key) {
    delete_option('mockcard_woo_' . $mockcard_woo_key);
}
wp_clear_scheduled_hook(MockCardWoo\Plugin::CRON_HOOK);
