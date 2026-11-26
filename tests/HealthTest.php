<?php

/**
 * Tests for the webhook check's judgement and gateway mode detection (pure logic, no WordPress needed).
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

declare(strict_types=1);

defined('ABSPATH') || define('ABSPATH', __DIR__ . '/'); // the plugin files refuse to load outside WordPress otherwise
if (!function_exists('__')) {
    /**
     * WordPress translation stand-in: returns the text unchanged.
     *
     * @param string $text   The text.
     * @param string $domain The text domain.
     * @return string The text.
     */
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}
require_once __DIR__ . '/../includes/class-health.php';
require_once __DIR__ . '/../includes/class-gateways.php';

use MockCardWoo\Gateways;
use MockCardWoo\Health;
use PHPUnit\Framework\TestCase;

final class HealthTest extends TestCase
{
    private const STRIPE = ['id' => 'stripe', 'label' => 'WooCommerce Stripe'];
    private const RAZORPAY = ['id' => 'razorpay', 'label' => 'Razorpay for WooCommerce'];

    /**
     * Deliveries as the API plans them, with the given headers.
     *
     * @param array $headers Headers of every delivery.
     * @return array The deliveries.
     */
    private static function deliveries(array $headers): array
    {
        return [['id' => 'dlv_1', 'headers' => $headers], ['id' => 'dlv_2', 'headers' => $headers]];
    }

    /**
     * Delivery results with one status code and duration.
     *
     * @param int|null $status   Status code of every delivery.
     * @param int      $duration Milliseconds.
     * @return array The results.
     */
    private static function results(?int $status, int $duration = 120): array
    {
        return [['delivery_id' => 'dlv_1', 'status_code' => $status, 'duration_ms' => $duration], ['delivery_id' => 'dlv_2', 'status_code' => $status, 'duration_ms' => $duration]];
    }

    /**
     * Assertion name => passed.
     *
     * @param array $assertions From Health::assess().
     * @return array<string, bool> The map.
     */
    private static function verdicts(array $assertions): array
    {
        return array_column($assertions, 'passed', 'name');
    }

    public function testHealthyStripeStorePassesEverything(): void
    {
        $a = Health::assess(self::STRIPE, self::deliveries(['Stripe-Signature' => 't=1,v1=x']), self::results(200), '');
        self::assertNotContains(false, self::verdicts($a));
        self::assertArrayHasKey('WooCommerce Stripe accepted the signature', self::verdicts($a));
        self::assertSame(['success'], array_values(array_unique(array_column($a, 'scenario'))));
    }

    public function testRejectedStripeSignatureFailsWithThePluginsReason(): void
    {
        $a = Health::assess(self::STRIPE, self::deliveries(['Stripe-Signature' => 't=1,v1=x']), self::results(204), 'The webhook was not signed with the expected signing secret');
        self::assertFalse(self::verdicts($a)['WooCommerce Stripe accepted the signature']);
        self::assertStringContainsString('not signed with the expected signing secret', implode(' ', array_column($a, 'message')));
    }

    public function testProjectWithoutStripeSecretIsCalledOut(): void
    {
        $a = Health::assess(self::STRIPE, self::deliveries(['X-MockCard-Signature' => 'sha256=x']), self::results(204), 'whatever');
        self::assertFalse(self::verdicts($a)['Stripe webhook secret stored on the project']);
        self::assertArrayNotHasKey('WooCommerce Stripe accepted the signature', self::verdicts($a));
    }

    public function testRazorpayProjectOnStripeStoreIsAMismatch(): void
    {
        $a = Health::assess(self::STRIPE, self::deliveries(['X-Razorpay-Signature' => 'x']), self::results(200), null);
        self::assertFalse(self::verdicts($a)['project matches the store’s gateway']);
    }

    public function testRazorpayStoreGetsNoSignatureVerdict(): void
    {
        $a = Health::assess(self::RAZORPAY, self::deliveries(['X-Razorpay-Signature' => 'x']), self::results(200), null);
        self::assertSame(['project matches the store’s gateway' => true, 'webhook URL answers without redirecting' => true, 'answers within 5 seconds' => true], self::verdicts($a));
    }

    public function testRedirectAndSlowAnswersFail(): void
    {
        $v = self::verdicts(Health::assess(self::RAZORPAY, self::deliveries(['X-Razorpay-Signature' => 'x']), self::results(301, 7000), null));
        self::assertFalse($v['webhook URL answers without redirecting']);
        self::assertFalse($v['answers within 5 seconds']);
    }

    public function testGatewayModeIsReadLikeTheGatewayPluginsReadIt(): void
    {
        self::assertSame('test', Gateways::mode('stripe', ['testmode' => 'yes']));
        self::assertSame('live', Gateways::mode('stripe', ['testmode' => 'no']));
        self::assertSame('live', Gateways::mode('stripe', []));
        self::assertSame('test', Gateways::mode('razorpay', ['key_id' => 'rzp_test_abc']));
        self::assertSame('live', Gateways::mode('razorpay', ['key_id' => 'rzp_live_abc']));
        self::assertSame('unknown', Gateways::mode('razorpay', []));
    }

    public function testProjectFormatPicksTheMatchingGatewayOnStoresWithBoth(): void
    {
        $both = [Gateways::describe('stripe', [], 'https://s'), Gateways::describe('razorpay', [], 'https://r')];
        self::assertSame('razorpay', Gateways::for_format($both, 'razorpay')['id']);
        self::assertSame('stripe', Gateways::for_format([$both[0]], 'razorpay')['id']);
    }
}
