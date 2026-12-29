<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bot_eraser_detect')) {

function bot_eraser_detect(array $ctx, array $config): array {
    if (empty($config['patterns'])) {
        return ['bot' => false, 'score' => 0, 'reasons' => []];
    }
    $triggered = bot_eraser_build_signals($ctx, $config);
    return bot_eraser_request_verdict($triggered, $ctx);
}

}
