<?php


if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!function_exists('delete_option') || !function_exists('get_option')) {
    error_log('Boteraser: WordPress functions not available during uninstall');
    exit;
}

if (!defined('BOT_ERASER_PLUGIN_DIR')) {
    define('BOT_ERASER_PLUGIN_DIR', dirname(__FILE__) . '/');
}
if (!defined('BOT_ERASER_LOG_PATH')) {
    define('BOT_ERASER_LOG_PATH', WP_CONTENT_DIR . '/uploads/boteraser/logs/access.log');
}

error_log('Boteraser: Starting complete uninstall and data cleanup...');

$main_file = dirname(__FILE__) . '/boteraser.php';
if (file_exists($main_file)) {
    require_once $main_file;
}

if (function_exists('bot_eraser_cleanup_all_data')) {
    bot_eraser_cleanup_all_data();
    error_log('Boteraser: Complete cleanup executed via main function');
} else {
    error_log('Boteraser: ERROR - Main cleanup function not found, plugin may be corrupted');
}

if (function_exists('get_option')) {
    $remaining_options = [];
    $check_options = ['bot_eraser_api_key', 'bot_eraser_host_ip', 'bot_eraser_domain', 'bot_eraser_api_validation_state'];
    foreach ($check_options as $option) {
        if (get_option($option) !== false) {
            $remaining_options[] = $option;
        }
    }

    if (!empty($remaining_options)) {
        error_log('Boteraser: WARNING - Some options may still exist: ' . implode(', ', $remaining_options));
    } else {
        error_log('Boteraser: SUCCESS - All plugin data has been completely removed');
    }
}
