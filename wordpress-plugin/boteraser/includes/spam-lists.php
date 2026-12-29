<?php
if (!defined('ABSPATH')) {
    exit;
}

define('BOT_ERASER_SPAM_LISTS_URL', 'https://user.boteraser.com/srv/spam-lists.php');

function bot_eraser_spam_list_names(): array {
    return ['phrases', 'disposable'];
}

function bot_eraser_spam_list_path(string $name): string {
    return bot_eraser_list_dir() . 'spam_' . $name . '.php';
}

function bot_eraser_spam_list_load(string $name): array {
    static $cache = [];
    if (isset($cache[$name])) {
        return $cache[$name];
    }
    $file = bot_eraser_spam_list_path($name);
    $data = is_file($file) ? include $file : null;
    $cache[$name] = is_array($data) ? $data : [];
    return $cache[$name];
}

function bot_eraser_spam_list_compile(string $name, string $body): array {
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
        $val = trim($line);
        if ($val === '' || $val[0] === '#') {
            continue;
        }
        $val = mb_strtolower($val, 'UTF-8');
        if ($name === 'disposable') {
            if (preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', $val)) {
                $out[$val] = 1;
            }
        } else {
            $out[$val] = 1;
        }
    }
    return $name === 'disposable' ? $out : array_keys($out);
}

function bot_eraser_spam_list_sync_one(string $name, string $api_key): bool {
    $response = wp_remote_post(BOT_ERASER_SPAM_LISTS_URL, [
        'body'    => ['api_key' => $api_key, 'list' => $name],
        'headers' => ['If-None-Match' => (string) get_option('bot_eraser_spam_etag_' . $name, '')],
        'timeout' => 20,
    ]);

    if (is_wp_error($response)) {
        error_log('Boteraser spam list sync (' . $name . '): ' . $response->get_error_message());
        return false;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 304) {
        return false;
    }
    if ($code !== 200) {
        error_log('Boteraser spam list sync (' . $name . '): unexpected HTTP ' . $code);
        return false;
    }

    $compiled = bot_eraser_spam_list_compile($name, (string) wp_remote_retrieve_body($response));

    $dir = bot_eraser_list_dir();
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    $path   = bot_eraser_spam_list_path($name);
    $export = "<?php\nif (!defined('ABSPATH')) { exit; }\nreturn " . var_export($compiled, true) . ";\n";
    if (file_put_contents($path, $export, LOCK_EX) === false) {
        error_log('Boteraser spam list sync (' . $name . '): failed to write ' . $path);
        return false;
    }
    if (function_exists('bot_eraser_invalidate_opcache')) {
        bot_eraser_invalidate_opcache($path);
    }

    update_option('bot_eraser_spam_etag_' . $name, (string) wp_remote_retrieve_header($response, 'etag'), false);
    update_option('bot_eraser_spam_synced_' . $name, time(), false);
    return true;
}

function bot_eraser_spam_list_sync(): void {
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '' || !bot_eraser_cg_is_enabled()) {
        return;
    }
    foreach (bot_eraser_spam_list_names() as $name) {
        bot_eraser_spam_list_sync_one($name, $api_key);
    }
}
add_action('bot_eraser_spam_list_sync', 'bot_eraser_spam_list_sync');
add_action('bot_eraser_spam_list_sync_once', 'bot_eraser_spam_list_sync');

function bot_eraser_spam_list_schedule(): void {
    if (!wp_next_scheduled('bot_eraser_spam_list_sync')) {
        wp_schedule_event(time(), 'boteraser_15min', 'bot_eraser_spam_list_sync');
    }
    if (!is_file(bot_eraser_spam_list_path('phrases'))
        && (string) get_option('bot_eraser_api_key', '') !== ''
        && !wp_next_scheduled('bot_eraser_spam_list_sync_once')) {
        wp_schedule_single_event(time(), 'bot_eraser_spam_list_sync_once');
    }
}
add_action('init', 'bot_eraser_spam_list_schedule');
