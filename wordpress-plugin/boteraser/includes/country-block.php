<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_country_enabled(): bool {
    $map = bot_eraser_get_map();
    return is_array($map) && !empty($map['country']['enabled']);
}

function bot_eraser_country_ttl(): int {
    $map = bot_eraser_get_map();
    return (int) ($map['country']['block_ttl'] ?? 86400);
}

function bot_eraser_country_count(): int {
    $map = bot_eraser_get_map();
    return (int) ($map['country']['threshold'] ?? 0);
}

function bot_eraser_country_networks(): int {
    if (!function_exists('bot_eraser_list_load')) {
        return 0;
    }
    $c = bot_eraser_list_load('country');
    return is_array($c) ? (int) ($c['count'] ?? 0) : 0;
}
