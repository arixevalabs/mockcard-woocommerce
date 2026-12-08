<?php
/**
 * MockCard API calls and event delivery over the WordPress HTTP API.
 *
 * The plugin bundles only mockcard-php's Probe class (pure logic). The SDK's Client and ChaosRunner
 * talk to the network through ext-curl, which WordPress.org plugins must not do, so this class does the
 * same three jobs with wp_remote_request() and WpOrg\Requests\Requests::request_multiple():
 *  - create a pull run and report its results (MockCard API, https://www.mockcard.io/openapi.yaml);
 *  - deliver the planned events to the store's webhook URL at their offsets, sending deliveries that
 *    are due at the same moment concurrently (that is what makes the duplicate scenario a real race).
 *    The WordPress HTTP API has no concurrent request, so deliveries use Requests::request_multiple(),
 *    which WordPress itself bundles. Deliveries only ever go to this site's own host, checked with
 *    is_store_url() (wp_http_validate_url() plus a same-host check), and redirects are not followed.
 *
 * Author: Arixeva Labs <hello@arixevalabs.com>
 */

namespace MockCardWoo;

use WpOrg\Requests\Requests;

defined('ABSPATH') || exit;

final class Api
{
    private const BASE_URL = 'https://www.mockcard.io';
    private const API_TIMEOUT = 30;
    private const DELIVERY_TIMEOUT = 10;

    /** @var string */
    private $api_key;

    /**
     * @param string $api_key A MockCard CI key.
     * @throws \RuntimeException When the key is empty.
     */
    public function __construct(string $api_key)
    {
        if ($api_key === '') {
            throw new \RuntimeException(esc_html__('Add your MockCard API key first.', 'mockcard-payment-health'));
        }
        $this->api_key = $api_key;
    }

    /**
     * Creates a run.
     *
     * @param array $options project_id (required), mode, scenarios, time_scale.
     * @return array The run; pull runs also include "deliveries" and "expectations".
     * @throws \RuntimeException When MockCard rejects the request or can't be reached.
     */
    public function create_run(array $options): array
    {
        return $this->request('POST', '/api/v1/runs', $options);
    }

    /**
     * Reports pull-run results (once per run).
     *
     * @param string $run_id     The run.
     * @param array  $deliveries What happened to each delivery.
     * @param array  $assertions Outcome assertions.
     * @return array The scored run.
     * @throws \RuntimeException When MockCard rejects the request or can't be reached.
     */
    public function report_results(string $run_id, array $deliveries, array $assertions): array
    {
        $out = $this->request('POST', '/api/v1/runs/' . rawurlencode($run_id) . '/results', ['deliveries' => $deliveries, 'assertions' => $assertions]);
        return $out['run'] ?? [];
    }

    /**
     * Sends an authenticated JSON request to MockCard.
     *
     * @param string     $method HTTP method.
     * @param string     $path   API path, e.g. "/api/v1/runs".
     * @param array|null $body   JSON body, if any.
     * @return array The decoded JSON response.
     * @throws \RuntimeException For network failures and non-2xx responses (with MockCard's message).
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $args = [
            'method' => $method,
            'timeout' => self::API_TIMEOUT,
            'headers' => ['X-Api-Key' => $this->api_key, 'Accept' => 'application/json', 'User-Agent' => 'mockcard-payment-health/' . MOCKCARD_WOO_VERSION],
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        // MOCKCARD_WOO_API_BASE (wp-config.php) points the plugin at a local MockCard during development.
        $base = defined('MOCKCARD_WOO_API_BASE') ? rtrim((string) MOCKCARD_WOO_API_BASE, '/') : self::BASE_URL;
        $response = wp_remote_request($base . $path, $args);
        if (is_wp_error($response)) {
            throw new \RuntimeException(esc_html($response->get_error_message()));
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $data = is_array($data) ? $data : [];
        if ($status < 200 || $status >= 300) {
            /* translators: %d: HTTP status code. */
            $fallback = sprintf(__('MockCard answered HTTP %d.', 'mockcard-payment-health'), $status);
            throw new \RuntimeException(esc_html($data['error']['message'] ?? $fallback));
        }
        return $data;
    }

    /**
     * Whether a URL may receive test webhooks: an http(s) URL on this site's own host that also passes
     * WordPress's safe-URL check. Test webhooks are only ever meant for the store itself, so any other
     * host, including internal or private-network addresses, is refused.
     *
     * @param string $url The URL.
     * @return bool True when deliveries may go to it.
     */
    public static function is_store_url(string $url): bool
    {
        $home = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = wp_parse_url($url, PHP_URL_HOST);
        return is_string($home) && is_string($host) && strtolower($home) === strtolower($host)
            && wp_http_validate_url($url) !== false;
    }

    /**
     * Delivers planned events at their offsets, in the same order and timing MockCard planned.
     *
     * @param array  $deliveries Planned deliveries from the API (id, at_ms, headers, body).
     * @param string $target     The store's gateway webhook URL (must pass is_store_url()).
     * @return array One result per delivery, in delivery order (delivery_id, status_code, duration_ms, error?).
     * @throws \RuntimeException When the target is not a URL on this site.
     */
    public static function deliver_all(array $deliveries, string $target): array
    {
        if (!self::is_store_url($target)) {
            throw new \RuntimeException(esc_html__('Test webhooks can only be sent to a URL on this site.', 'mockcard-payment-health'));
        }
        $batches = [];
        foreach ($deliveries as $d) {
            $batches[(int) $d['at_ms']][] = $d;
        }
        ksort($batches);
        $by_id = [];
        $elapsed = 0;
        foreach ($batches as $at => $batch) {
            if ($at > $elapsed) {
                usleep(($at - $elapsed) * 1000);
            }
            $elapsed = $at;
            foreach (self::send_batch($target, $batch) as $result) {
                $by_id[$result['delivery_id']] = $result;
            }
        }
        // Results go back in the original delivery order, which is what MockCard scores against.
        return array_map(static fn ($d) => $by_id[$d['id']], $deliveries);
    }

    /**
     * Sends deliveries that are due at the same moment concurrently.
     *
     * @param string $target The webhook URL.
     * @param array  $batch  Deliveries due at the same moment.
     * @return array One result per delivery.
     */
    private static function send_batch(string $target, array $batch): array
    {
        $requests = [];
        foreach ($batch as $i => $d) {
            $requests[$i] = [
                'url' => $target,
                'type' => Requests::POST,
                'headers' => ['Content-Type' => 'application/json'] + $d['headers'],
                'data' => $d['body'],
                'options' => ['timeout' => self::DELIVERY_TIMEOUT, 'follow_redirects' => false],
            ];
        }
        $started = microtime(true);
        $responses = Requests::request_multiple($requests);
        $duration = (int) round((microtime(true) - $started) * 1000);

        $results = [];
        foreach ($batch as $i => $d) {
            $response = $responses[$i] ?? null;
            $result = ['delivery_id' => $d['id'], 'status_code' => null, 'duration_ms' => $duration];
            if ($response instanceof \WpOrg\Requests\Response) {
                $result['status_code'] = (int) $response->status_code ?: null;
            } else {
                $result['error'] = $response instanceof \Throwable ? $response->getMessage() : 'No response';
            }
            $results[] = $result;
        }
        return $results;
    }
}
