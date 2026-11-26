<?php
/**
 * The webhook check: delivers MockCard's signed test events to the store's gateway plugin webhook and
 * reports how it received them.
 *
 *  1. Ask MockCard for a pull run: a successful payment, the same webhook twice at the same moment, and
 *     a declined payment, signed with the project's test-mode gateway secret.
 *  2. Deliver them to the gateway plugin's webhook URL. They refer to payments this store has never
 *     seen, so the gateway plugin finds no order and changes nothing (WooCommerce Stripe logs "could
 *     not find order"; Razorpay for WooCommerce ignores them).
 *  3. Judge reachability, redirects, speed and, for Stripe, whether its plugin accepted the signature.
 *  4. Report to MockCard: the run appears in the dashboard history.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

defined('ABSPATH') || exit;

final class Webhook_Check
{
    private const SCENARIOS = ['success', 'duplicate', 'insufficient_funds'];

    /**
     * Runs the check.
     *
     * @param array $settings api_key, project_id, webhook_url ("" = the gateway plugin's own URL).
     * @param array $gateways Enabled supported gateways, at least one, all in test mode.
     * @return array The scored run from MockCard.
     * @throws \RuntimeException When MockCard cannot be reached or refuses the request.
     */
    public static function run(array $settings, array $gateways): array
    {
        $api = new Api((string) $settings['api_key']);
        $created = $api->create_run(['project_id' => $settings['project_id'], 'mode' => 'pull', 'scenarios' => self::SCENARIOS, 'time_scale' => 0]);
        $deliveries = $created['deliveries'] ?? [];
        $gateway = Gateways::for_format($gateways, Health::event_format($deliveries));
        $target = $settings['webhook_url'] !== '' ? (string) $settings['webhook_url'] : $gateway['webhook_url'];

        $started = time();
        $results = Api::deliver_all($deliveries, $target);
        $assertions = Health::assess($gateway, $deliveries, $results, self::stripe_rejection($gateway, $started));
        return $api->report_results($created['run']['id'], $results, $assertions);
    }

    /**
     * Whether WooCommerce Stripe accepted the signatures, from the webhook status it records itself
     * (it answers 2xx even when it rejects an event, so the status code can't tell).
     *
     * @param array $gateway The gateway the events went to.
     * @param int   $since   When delivery started (Unix time).
     * @return string|null Null when not Stripe or unknown, "" when accepted, else the plugin's reason.
     */
    private static function stripe_rejection(array $gateway, int $since): ?string
    {
        if ($gateway['id'] !== 'stripe' || !class_exists('WC_Stripe_Webhook_State')) {
            return null;
        }
        // The webhooks were handled in other requests: drop this request's cached copy of the options.
        wp_cache_delete('alloptions', 'options');
        foreach (['wc_stripe_wh_test_last_failure_at', 'wc_stripe_wh_test_last_error'] as $option) {
            wp_cache_delete($option, 'options');
        }
        return \WC_Stripe_Webhook_State::get_last_webhook_failure_at() >= $since ? (string) \WC_Stripe_Webhook_State::get_last_error_reason() : '';
    }
}
