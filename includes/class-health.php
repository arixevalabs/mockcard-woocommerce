<?php
/**
 * Judges a webhook check: did the store's gateway plugin receive MockCard's signed test events the way
 * it must receive real ones? Pure logic over the deliveries and their results, so it is unit-tested
 * without WordPress. MockCard itself also checks that every delivery got a 2xx, including the two
 * copies of the duplicate sent at the same moment.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

defined('ABSPATH') || exit;

final class Health
{
    /** Slower than this and gateways start retrying or giving up. */
    public const SLOW_MS = 5000;

    /**
     * The event format a MockCard project sends, read from the delivery headers.
     *
     * @param array $deliveries Planned deliveries from the API.
     * @return string "razorpay" or "stripe".
     */
    public static function event_format(array $deliveries): string
    {
        return isset($deliveries[0]['headers']['X-Razorpay-Signature']) ? 'razorpay' : 'stripe';
    }

    /**
     * The outcome assertions for a check.
     *
     * @param array       $gateway    The store's gateway (Gateways::describe()).
     * @param array       $deliveries Planned deliveries (id, headers, …).
     * @param array       $results    Delivery results (delivery_id, status_code, duration_ms, error?).
     * @param string|null $rejection  Stripe only: null when not known, "" when the Stripe plugin accepted
     *                                the signatures, otherwise its reason for rejecting them.
     * @return array<int, array{scenario: string, name: string, passed: bool, message?: string}> The assertions.
     */
    public static function assess(array $gateway, array $deliveries, array $results, ?string $rejection): array
    {
        $out = [];
        $format = self::event_format($deliveries);
        $out[] = $format === $gateway['id']
            ? self::pass(__('project matches the store’s gateway', 'mockcard-payment-health'))
            /* translators: 1: event format of the MockCard project, 2: the store's gateway plugin. */
            : self::fail(__('project matches the store’s gateway', 'mockcard-payment-health'), sprintf(__('Your MockCard project sends %1$s events, but this store takes payments with %2$s. Use a project with the matching gateway.', 'mockcard-payment-health'), ucfirst($format), $gateway['label']));

        if ($format === 'stripe' && $gateway['id'] === 'stripe') {
            $name = __('Stripe webhook secret stored on the project', 'mockcard-payment-health');
            if (!isset($deliveries[0]['headers']['Stripe-Signature'])) {
                $out[] = self::fail($name, __('Store your Stripe test-mode webhook signing secret (whsec_…) on the MockCard project. Without it, the Stripe plugin rejects every test event.', 'mockcard-payment-health'));
            } else {
                $out[] = self::pass($name);
                if ($rejection !== null) {
                    $accepted = __('WooCommerce Stripe accepted the signature', 'mockcard-payment-health');
                    $out[] = $rejection === ''
                        ? self::pass($accepted)
                        /* translators: %s: the Stripe plugin's reason, e.g. "The webhook was not signed with the expected signing secret". */
                        : self::fail($accepted, sprintf(__('WooCommerce Stripe rejected it: %s. It answers 2xx anyway, so real Stripe events are ignored silently in the same way. Make sure the test webhook secret in WooCommerce → Settings → Payments → Stripe is your Stripe test endpoint’s signing secret, and that the same secret is stored on the MockCard project.', 'mockcard-payment-health'), rtrim($rejection, '.')));
                }
            }
        }

        $redirect = current(array_filter(array_column($results, 'status_code'), static fn ($c) => $c !== null && $c >= 300 && $c < 400));
        $out[] = $redirect === false
            ? self::pass(__('webhook URL answers without redirecting', 'mockcard-payment-health'))
            /* translators: %d: HTTP status code, e.g. 301. */
            : self::fail(__('webhook URL answers without redirecting', 'mockcard-payment-health'), sprintf(__('Answered %d. Gateways do not follow redirects, so use the final URL (https, with or without www) in your gateway dashboard.', 'mockcard-payment-health'), $redirect));

        $slowest = (int) max(array_column($results, 'duration_ms') ?: [0]);
        $out[] = $slowest <= self::SLOW_MS
            ? self::pass(__('answers within 5 seconds', 'mockcard-payment-health'))
            /* translators: %d: milliseconds. */
            : self::fail(__('answers within 5 seconds', 'mockcard-payment-health'), sprintf(__('Took %d ms. Slow webhook answers make gateways retry, which sends the same event again.', 'mockcard-payment-health'), $slowest));

        return array_map(static fn (array $a) => ['scenario' => 'success'] + $a, $out);
    }

    /**
     * A passed assertion.
     *
     * @param string $name What was checked.
     * @return array{name: string, passed: bool} The assertion.
     */
    private static function pass(string $name): array
    {
        return ['name' => $name, 'passed' => true];
    }

    /**
     * A failed assertion.
     *
     * @param string $name    What was checked.
     * @param string $message What went wrong and how to fix it.
     * @return array{name: string, passed: bool, message: string} The assertion.
     */
    private static function fail(string $name, string $message): array
    {
        return ['name' => $name, 'passed' => false, 'message' => $message];
    }
}
