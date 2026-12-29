<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bot_eraser_request_verdict')) {

define('BOT_ERASER_VERDICT_URL', 'https://data.boteraser.com/verdict.php');
define('BOT_ERASER_VERDICT_CACHE_TTL', 900);

function bot_eraser_request_verdict(array $signals, array $ctx = []): array {
    $verdict = bot_eraser_fetch_verdict($signals);

    if (!empty($verdict['bot']) && bot_eraser_is_good_bot((string) ($ctx['ip'] ?? ''))) {
        return ['bot' => false, 'score' => 0, 'reasons' => []];
    }
    return $verdict;
}

function bot_eraser_fetch_verdict(array $signals): array {
    $signals = array_values($signals);

    if (empty($signals)) {
        return ['bot' => false, 'score' => 0, 'reasons' => []];
    }

    $sig_sorted = $signals;
    sort($sig_sorted);
    $cache_key = 'bot_eraser_v_' . md5(implode(',', $sig_sorted));
    $cached = get_transient($cache_key);
    if ($cached !== false && is_array($cached)) {
        return $cached;
    }

    $api_key = (string) get_option('bot_eraser_api_key', '');
    $response = wp_remote_post(BOT_ERASER_VERDICT_URL, [
        'body'     => [
            'signals'  => $signals,
            'site_key' => $api_key,
        ],
        'timeout'  => 2,
        'headers'  => ['X-Api-Key' => $api_key],
    ]);

    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($body) && isset($body['bot'])) {

            $verdict = [
                'bot'     => (bool) $body['bot'],
                'reasons' => $signals,
            ];
            set_transient($cache_key, $verdict, BOT_ERASER_VERDICT_CACHE_TTL);
            return $verdict;
        }
    }

    return bot_eraser_fallback_verdict($signals);
}

function bot_eraser_fallback_verdict(array $signals): array {
    $rules  = function_exists('bot_eraser_get_detection_config') ? bot_eraser_get_detection_config() : [];
    $rules  = $rules['fallback'] ?? [];
    $hits   = array_intersect($signals, (array) ($rules['infra'] ?? []));
    $min    = (int) ($rules['infra_min'] ?? 0);
    if ($min > 0 && in_array($rules['require'] ?? '', $signals, true) && count($hits) >= $min) {
        return [
            'bot'     => true,
            'score'   => 10,
            'path'    => 'B',
            'reasons' => array_values($hits),
        ];
    }

    $a_hits = array_intersect($signals, (array) ($rules['attack'] ?? []));
    if (!empty($a_hits)) {
        return [
            'bot'     => true,
            'score'   => 10,
            'path'    => 'A',
            'reasons' => array_values($a_hits),
        ];
    }

    return [
        'bot'    => false,
        'score'  => 0,
        'reasons' => [],
    ];
}

}
