<?php
/**
 * Plugin wiring: the WooCommerce → MockCard admin page (settings, "Run check", last result) and the
 * weekly scheduled check that emails the admin when something breaks. Checks run only while every
 * supported gateway is in test mode: test mode is where the protection is proven, so live mode runs
 * smoothly; on a live store the plugin is the probe guard.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

defined('ABSPATH') || exit;

final class Plugin
{
    public const CRON_HOOK = 'mockcard_woo_weekly_check';
    /** Every option the plugin stores, without the "mockcard_woo_" prefix (uninstall.php deletes them). */
    public const ALL_OPTIONS = ['api_key', 'project_id', 'probe_secret', 'webhook_url', 'last_run'];
    private const SETTINGS = ['api_key', 'project_id', 'probe_secret', 'webhook_url'];

    /**
     * Registers hooks.
     *
     * @return void
     */
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_mockcard_woo_save', [self::class, 'save']);
        add_action('admin_post_mockcard_woo_run', [self::class, 'run_now']);
        add_action(self::CRON_HOOK, [self::class, 'scheduled_check']);
    }

    /**
     * Activation: schedules the weekly check.
     *
     * @return void
     */
    public static function activate(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'weekly', self::CRON_HOOK);
        }
    }

    /**
     * Deactivation: stops the weekly check (settings are kept until the plugin is deleted).
     *
     * @return void
     */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * Saved settings.
     *
     * @return array<string, string> The settings; webhook_url is "" when the gateway plugin's own URL is used.
     */
    public static function settings(): array
    {
        $out = [];
        foreach (self::SETTINGS as $key) {
            $out[$key] = (string) get_option("mockcard_woo_$key", '');
        }
        return $out;
    }

    /**
     * Adds WooCommerce → MockCard.
     *
     * @return void
     */
    public static function menu(): void
    {
        add_submenu_page('woocommerce', __('MockCard Payment Health', 'mockcard-payment-health'), __('MockCard', 'mockcard-payment-health'), 'manage_woocommerce', 'mockcard', [self::class, 'page']);
    }

    /**
     * Renders the admin page.
     *
     * @return void
     */
    public static function page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $s = self::settings();
        $last = get_option('mockcard_woo_last_run');
        // Set by save() when the webhook URL was refused; only selects which fixed message to show.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $url_refused = isset($_GET['mockcard_error']) && sanitize_key(wp_unslash($_GET['mockcard_error'])) === 'webhook_url';
        $field = static function (string $key, string $label, string $help, bool $secret = false) use ($s): void {
            printf(
                '<tr><th><label for="mc_%1$s">%2$s</label></th><td><input class="regular-text" type="%3$s" id="mc_%1$s" name="%1$s" value="%4$s" autocomplete="off"><p class="description">%5$s</p></td></tr>',
                esc_attr($key), esc_html($label), $secret ? 'password' : 'text', esc_attr($s[$key]), esc_html($help)
            );
        };
        echo '<div class="wrap"><h1>' . esc_html__('MockCard Payment Health', 'mockcard-payment-health') . '</h1>';
        echo '<p>' . esc_html__('Checks that your payment gateway plugin really receives webhooks: reachable, correctly signed, no redirects, fast, and safe when the same webhook arrives twice at once. Run it on a staging copy of your store with the gateway in test mode. No orders are created and no payments are made.', 'mockcard-payment-health') . '</p>';
        if ($url_refused) {
            echo '<div class="notice notice-error"><p>' . esc_html__('The webhook URL was not saved: it must be a URL on this site. Leave it empty to use your gateway plugin’s own webhook URL.', 'mockcard-payment-health') . '</p></div>';
        }
        echo '<p><strong>' . esc_html(self::gateway_summary(Gateways::enabled())) . '</strong></p>';
        if (is_array($last)) {
            /* translators: 1: score out of 100, 2: run status (passed, failed or error). */
            $heading = ($last['status'] ?? '') === 'skipped' ? __('Last check: not run', 'mockcard-payment-health') : sprintf(__('Last check: %1$d/100 (%2$s)', 'mockcard-payment-health'), (int) ($last['score'] ?? 0), (string) ($last['status'] ?? ''));
            echo '<h2>' . esc_html($heading) . '</h2><table class="widefat striped"><tbody>';
            foreach ($last['results']['checks'] ?? [] as $c) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    !empty($c['passed']) ? '✅' : '❌',
                    esc_html($c['scenario'] ?? ''),
                    esc_html($c['name'] ?? ''),
                    esc_html($c['detail'] ?? '')
                );
            }
            echo '</tbody></table>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('mockcard_woo_run');
        echo '<input type="hidden" name="action" value="mockcard_woo_run"><p><button class="button button-primary">' . esc_html__('Run webhook check now', 'mockcard-payment-health') . '</button></p></form>';
        echo '<h2>' . esc_html__('Settings', 'mockcard-payment-health') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('mockcard_woo_save');
        echo '<input type="hidden" name="action" value="mockcard_woo_save"><table class="form-table">';
        $field('api_key', __('API key', 'mockcard-payment-health'), __('A CI key from mockcard.io/dashboard.', 'mockcard-payment-health'), true);
        $field('project_id', __('Project ID', 'mockcard-payment-health'), __('prj_… A Stripe project for WooCommerce Stripe, a Razorpay project for Razorpay. Store your gateway’s TEST webhook secret on it so signature checks pass.', 'mockcard-payment-health'));
        $field('probe_secret', __('Probe secret', 'mockcard-payment-health'), __('Lets MockCard monitor production safely: verified probes are acknowledged and skipped.', 'mockcard-payment-health'), true);
        $field('webhook_url', __('Webhook URL (optional)', 'mockcard-payment-health'), __('Leave empty to use your gateway plugin’s own webhook URL. Must be a URL on this site.', 'mockcard-payment-health'));
        echo '</table><p><button class="button">' . esc_html__('Save settings', 'mockcard-payment-health') . '</button></p></form></div>';
    }

    /**
     * One line saying which supported gateways were found and their mode.
     *
     * @param array $gateways Enabled supported gateways.
     * @return string The summary.
     */
    private static function gateway_summary(array $gateways): string
    {
        if (!$gateways) {
            return __('No supported gateway is enabled. The check supports WooCommerce Stripe and Razorpay for WooCommerce; the probe guard works with any gateway.', 'mockcard-payment-health');
        }
        $parts = array_map(static fn (array $g) => sprintf('%s (%s)', $g['label'], self::mode_label($g['mode'])), $gateways);
        /* translators: %s: gateway names with their mode, e.g. "WooCommerce Stripe (test mode)". */
        return sprintf(__('Detected: %s', 'mockcard-payment-health'), implode(', ', $parts));
    }

    /**
     * A readable gateway mode.
     *
     * @param string $mode "test", "live" or "unknown".
     * @return string The label.
     */
    private static function mode_label(string $mode): string
    {
        return ['test' => __('test mode', 'mockcard-payment-health'), 'live' => __('live mode', 'mockcard-payment-health')][$mode] ?? __('not configured', 'mockcard-payment-health');
    }

    /**
     * Saves the settings form. A webhook URL that is not on this site (see Api::is_store_url()) is not
     * saved, and the page says so.
     *
     * @return void Redirects back to the page.
     */
    public static function save(): void
    {
        if (!current_user_can('manage_woocommerce') || !check_admin_referer('mockcard_woo_save')) {
            wp_die(esc_html__('You are not allowed to do that.', 'mockcard-payment-health'));
        }
        $back = admin_url('admin.php?page=mockcard');
        foreach (self::SETTINGS as $key) {
            if (isset($_POST[$key])) {
                $value = sanitize_text_field(wp_unslash($_POST[$key]));
                if ($key === 'webhook_url' && $value !== '') {
                    $value = esc_url_raw($value, ['http', 'https']);
                    if (!Api::is_store_url($value)) {
                        $back = add_query_arg('mockcard_error', 'webhook_url', $back);
                        continue;
                    }
                }
                update_option("mockcard_woo_$key", $value, false);
            }
        }
        wp_safe_redirect($back);
        exit;
    }

    /**
     * Runs the check from the admin page.
     *
     * @return void Redirects back to the page.
     */
    public static function run_now(): void
    {
        if (!current_user_can('manage_woocommerce') || !check_admin_referer('mockcard_woo_run')) {
            wp_die(esc_html__('You are not allowed to do that.', 'mockcard-payment-health'));
        }
        self::run_and_store();
        wp_safe_redirect(admin_url('admin.php?page=mockcard'));
        exit;
    }

    /**
     * The weekly check: emails the admin when it fails (not when it was skipped).
     *
     * @return void
     */
    public static function scheduled_check(): void
    {
        $run = self::run_and_store();
        if ($run && !in_array($run['status'] ?? '', ['passed', 'skipped'], true)) {
            /* translators: 1: score out of 100, 2: link to the run in the MockCard dashboard. */
            $message = sprintf(__("Score %1\$d/100. See WooCommerce → MockCard, or %2\$s", 'mockcard-payment-health'), (int) ($run['score'] ?? 0), 'https://www.mockcard.io/dashboard/runs/' . rawurlencode((string) ($run['id'] ?? '')));
            wp_mail(get_option('admin_email'), __('MockCard: your payment webhooks need attention', 'mockcard-payment-health'), $message);
        }
    }

    /**
     * Runs the webhook check when it is safe to, and keeps the result for the admin page.
     *
     * @return array|null The run, or null when not configured.
     */
    private static function run_and_store(): ?array
    {
        $s = self::settings();
        if ($s['api_key'] === '' || $s['project_id'] === '') {
            return null;
        }
        $gateways = Gateways::enabled();
        $live = array_values(array_filter($gateways, static fn (array $g) => $g['mode'] === 'live'));
        if (!$gateways) {
            $run = self::notice_run('skipped', __('no supported gateway enabled', 'mockcard-payment-health'), self::gateway_summary([]));
        } elseif ($live) {
            // A live gateway verifies webhooks with its live secret, and checks belong in test mode anyway.
            /* translators: %s: gateway name, e.g. WooCommerce Stripe. */
            $run = self::notice_run('skipped', sprintf(__('%s is in live mode', 'mockcard-payment-health'), $live[0]['label']), __('Run this check on a staging copy of your store with the gateway in test mode. On this live store, MockCard monitors through the probe guard instead.', 'mockcard-payment-health'));
        } else {
            try {
                $run = Webhook_Check::run($s, $gateways);
            } catch (\Throwable $e) {
                $run = self::notice_run('error', __('check could not run', 'mockcard-payment-health'), $e->getMessage());
            }
        }
        update_option('mockcard_woo_last_run', $run, false);
        return $run;
    }

    /**
     * A one-line result for the admin page when no MockCard run happened.
     *
     * @param string $status "skipped" or "error".
     * @param string $name   What happened.
     * @param string $detail Why, or what to do.
     * @return array A run-shaped array the admin page can show.
     */
    private static function notice_run(string $status, string $name, string $detail): array
    {
        return ['status' => $status, 'score' => 0, 'results' => ['checks' => [['passed' => false, 'scenario' => '—', 'name' => $name, 'detail' => $detail]]]];
    }
}
