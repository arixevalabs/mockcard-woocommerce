<?php
/**
 * Production probe guard for the whole store: runs before WooCommerce routes any webhook. A verified
 * MockCard probe is answered with 200 + `MockCard-Probe-Ack: skipped` and nothing else happens. Forged
 * probes continue to the normal gateway handling, so the header can't make the store process anything.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

use MockCardWoo\Vendor\MockCard\Probe;

defined('ABSPATH') || exit;

final class Probe_Guard
{
    /**
     * Hooks the guard as early as WordPress allows.
     *
     * @return void
     */
    public static function register(): void
    {
        add_action('init', [self::class, 'maybe_acknowledge'], 0);
    }

    /**
     * Acknowledges and stops a verified MockCard probe.
     *
     * @return void Exits the request for a verified probe; returns otherwise.
     */
    public static function maybe_acknowledge(): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        $headers = self::probe_headers();
        if ($method !== 'POST' || !Probe::isProbe($headers)) {
            return;
        }
        $secret = (string) get_option('mockcard_woo_probe_secret', '');
        // The raw body is only hashed (HMAC) to verify the signature; it is never stored or output.
        $body = (string) file_get_contents('php://input');
        if (!Probe::verify($headers, $body, $secret)) {
            return;
        }
        status_header(200);
        header(Probe::ACK_HEADER . ': ' . Probe::ACK_VALUE);
        header('Content-Type: application/json');
        echo '{"received":true,"probe":true}';
        exit;
    }

    /**
     * The two probe headers, read from $_SERVER and sanitized. Both values are plain ASCII
     * ("1" and "t=<digits>,v1=<hex>"), so sanitizing never changes a genuine probe.
     *
     * @return array<string, string> mockcard-probe and mockcard-signature, when present.
     */
    private static function probe_headers(): array
    {
        $headers = [];
        foreach (['mockcard-probe' => 'HTTP_MOCKCARD_PROBE', 'mockcard-signature' => 'HTTP_MOCKCARD_SIGNATURE'] as $name => $key) {
            if (isset($_SERVER[$key])) {
                $headers[$name] = sanitize_text_field(wp_unslash($_SERVER[$key]));
            }
        }
        return $headers;
    }
}
