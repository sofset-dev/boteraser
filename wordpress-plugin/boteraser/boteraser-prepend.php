<?php


if (defined('ABSPATH') || defined('BOT_ERASER_PREPEND') || PHP_SAPI === 'cli') {
    return;
}
define('BOT_ERASER_PREPEND', true);

function bot_eraser_prepend_run(): void {
    require_once __DIR__ . '/includes/helpers.php';
    require_once __DIR__ . '/includes/list-match.php';

    if (bot_eraser_license_block()) {
        return;
    }

    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (strpos($uri, '/wp-admin') !== false || strpos($uri, '/wp-login.php') !== false) {
        return;
    }
    foreach ($_COOKIE as $name => $value) {
        if (strpos($name, 'wordpress_logged_in_') === 0) {
            return;
        }
    }

    $ip = bot_eraser_get_visitor_ip();
    if ($ip === '' || $ip === '0.0.0.0' || bot_eraser_is_self_ip($ip)) {
        return;
    }

    $file = bot_eraser_list_blocked_path();
    if (is_file($file)) {
        $blocked = include $file;
        if (is_array($blocked) && isset($blocked[$ip]) && time() < $blocked[$ip]) {
            if (bot_eraser_b1_done($ip)) {
                bot_eraser_hit_incr($ip);
                bot_eraser_list_deny();
            }
            return;
        }
    }

    bot_eraser_enforce_lists($ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
}

try {
    bot_eraser_prepend_run();
} catch (\Throwable $e) {

}
