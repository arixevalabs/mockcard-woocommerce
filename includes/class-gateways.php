<?php
/**
 * The payment gateway plugins the webhook check supports: the official WooCommerce Stripe Gateway and
 * Razorpay for WooCommerce. Knows where each one receives webhooks, which signature header it checks,
 * and how to tell whether it is in test or live mode.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

defined('ABSPATH') || exit;

final class Gateways
{
    /**
     * Supported gateways by WooCommerce payment method ID. "webhook" is [base, path]: "home" for
     * home_url(), "admin" for admin_url().
     */
    private const SUPPORTED = [
        'stripe' => ['label' => 'WooCommerce Stripe', 'signature_header' => 'Stripe-Signature', 'webhook' => ['home', '/?wc-api=wc_stripe']],
        'razorpay' => ['label' => 'Razorpay for WooCommerce', 'signature_header' => 'X-Razorpay-Signature', 'webhook' => ['admin', 'admin-post.php?action=rzp_wc_webhook']],
    ];

    /**
     * The supported gateways that are enabled in WooCommerce → Settings → Payments.
     *
     * @return array<int, array{id: string, label: string, signature_header: string, mode: string, webhook_url: string}> The gateways.
     */
    public static function enabled(): array
    {
        $out = [];
        foreach (self::SUPPORTED as $id => $gateway) {
            $settings = get_option("woocommerce_{$id}_settings");
            if (is_array($settings) && ($settings['enabled'] ?? '') === 'yes') {
                [$base, $path] = $gateway['webhook'];
                $url = $base === 'home' ? home_url($path) : admin_url($path);
                $out[] = self::describe($id, $settings, $url);
            }
        }
        return $out;
    }

    /**
     * Describes one supported gateway from its saved settings.
     *
     * @param string $id          The payment method ID (stripe or razorpay).
     * @param array  $settings    Its woocommerce_{id}_settings option.
     * @param string $webhook_url Where it receives webhooks on this site.
     * @return array{id: string, label: string, signature_header: string, mode: string, webhook_url: string} The gateway.
     */
    public static function describe(string $id, array $settings, string $webhook_url): array
    {
        return [
            'id' => $id,
            'label' => self::SUPPORTED[$id]['label'],
            'signature_header' => self::SUPPORTED[$id]['signature_header'],
            'mode' => self::mode($id, $settings),
            'webhook_url' => $webhook_url,
        ];
    }

    /**
     * Whether a gateway is in test or live mode, read the way the gateway plugin itself reads it.
     * Stripe: the "testmode" switch. Razorpay has no switch; its key ID starts rzp_test_ or rzp_live_.
     *
     * @param string $id       The payment method ID.
     * @param array  $settings Its saved settings.
     * @return string "test", "live", or "unknown" when not configured yet.
     */
    public static function mode(string $id, array $settings): string
    {
        if ($id === 'stripe') {
            return ($settings['testmode'] ?? 'no') === 'yes' ? 'test' : 'live';
        }
        $key = (string) ($settings['key_id'] ?? '');
        if (str_starts_with($key, 'rzp_test_')) {
            return 'test';
        }
        return str_starts_with($key, 'rzp_live_') ? 'live' : 'unknown';
    }

    /**
     * Picks the enabled gateway that matches the event format of the MockCard project.
     *
     * @param array  $gateways Enabled gateways (from enabled()), at least one.
     * @param string $format   "stripe" or "razorpay".
     * @return array The matching gateway, or the first one (the check then reports the mismatch).
     */
    public static function for_format(array $gateways, string $format): array
    {
        foreach ($gateways as $gateway) {
            if ($gateway['id'] === $format) {
                return $gateway;
            }
        }
        return $gateways[0];
    }
}
