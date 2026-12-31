<?php

if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_store_dir(): string {
    return dirname(bot_eraser_list_dir()) . '/pages/';
}

function bot_eraser_store_rules(): ?array {
    static $out = false;
    if ($out !== false) {
        return $out;
    }
    $out   = null;
    $all   = bot_eraser_check_rules();
    $rules = $all['store'] ?? null;
    if (!is_array($rules) || (int) ($rules['ttl'] ?? 0) < 1 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
        || is_user_logged_in() || !bot_eraser_check_section($all)
        || !preg_match('#^/[\w\-./%~+,]*(\?|$)#', $_SERVER['REQUEST_URI'] ?? '')
        || strcasecmp($_SERVER['HTTP_HOST'] ?? '', (string) wp_parse_url(home_url(), PHP_URL_HOST)) !== 0) {
        return null;
    }

    foreach (['HTTP_X_FORWARDED_HOST', 'HTTP_X_ORIGINAL_URL', 'HTTP_X_REWRITE_URL', 'HTTP_AUTHORIZATION', 'HTTP_X_HTTP_METHOD_OVERRIDE'] as $h) {
        if (!empty($_SERVER[$h])) {
            return null;
        }
    }

    foreach (['cookie_re' => $_COOKIE, 'arg_re' => $_GET] as $key => $names) {
        $re = (string) ($rules[$key] ?? '');
        foreach ($names as $name => $v) {
            if ($re === '' || @preg_match($re, (string) $name) !== 1) {
                return null;
            }
        }
    }
    return $out = $rules;
}

function bot_eraser_store_path(): string {
    $id = implode('|', [is_ssl() ? 's' : 'p', strtok($_SERVER['REQUEST_URI'], '?'), wp_is_mobile() ? 'm' : 'd']);
    return bot_eraser_store_dir() . get_option('boteraser_pages_version', '0') . '-' . bot_eraser_check_mac('page', $id) . '.php';
}

function bot_eraser_store_handle(): void {
    $rules = bot_eraser_store_rules();
    if (!$rules || !empty($GLOBALS['bot_eraser_capture_token']) || get_query_var('boteraser_trap') || headers_sent()) {
        return;
    }
    $path = bot_eraser_store_path();
    if (is_file($path) && filemtime($path) > time() - (int) $rules['ttl']) {
        $raw  = (string) file_get_contents($path);
        $html = @gzuncompress(substr($raw, strlen(BOT_ERASER_STORE_GUARD)));
        if (is_string($html) && $html !== '') {
            bot_eraser_store_mark();
            status_header(200);
            header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
            echo bot_eraser_store_fresh($html);
            exit;
        }
    }
    if ($_GET || is_404() || is_search() || is_preview() || is_feed() || is_robots() || post_password_required()
        || !function_exists('gzcompress')) {
        return;
    }
    $GLOBALS['bot_eraser_store_open'] = true;
    ob_start('bot_eraser_store_keep');
}
add_action('template_redirect', 'bot_eraser_store_handle', 3);

define('BOT_ERASER_STORE_GUARD', "<?php exit; ?>\n");
define('BOT_ERASER_STORE_LINK', '{{be-link}}');

function bot_eraser_store_fresh(string $html): string {
    $html = str_replace(BOT_ERASER_STORE_LINK, bot_eraser_capture_link(bot_eraser_gen_token()), $html);
    return (string) preg_replace_callback('/\b(\d{10}\.(\d+)\.[a-f0-9]{32})\b/', function ($m) {
        return bot_eraser_cg_check_stamp($m[1], $m[2]) === '' ? bot_eraser_cg_make_stamp($m[2]) : $m[1];
    }, $html);
}

function bot_eraser_store_mark(): void {
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
}
add_action('shutdown', function () {

    if (did_action('init') && empty($GLOBALS['bot_eraser_store_open']) && bot_eraser_store_rules()) {
        bot_eraser_store_mark();
    }
}, 0);

function bot_eraser_store_keep(string $html, int $phase): string {
    $personal = defined('DONOTCACHEPAGE') || !($phase & PHP_OUTPUT_HANDLER_START) || !($phase & PHP_OUTPUT_HANDLER_FINAL);
    bot_eraser_store_mark();
    $err  = error_get_last();
    $size = strlen($html);
    if ($personal || http_response_code() !== 200 || $size < 500 || $size > 5 * MB_IN_BYTES
        || ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true))
        || stripos(substr($html, -4096), '</html>') === false) {
        return $html;
    }
    foreach (headers_list() as $h) {
        if (preg_match('/^(set-cookie:\s*+(?!be_)|cache-control:.*(no-cache|no-store|private)|location:|content-type:\s*+(?!text\/html))/i', $h)) {
            return $html;
        }
    }
    $dir   = bot_eraser_store_dir();
    $rules = bot_eraser_store_rules();
    if ((!is_dir($dir) && !wp_mkdir_p($dir)) || count((array) @scandir($dir)) > (int) ($rules['max'] ?? 0)) {
        return $html;
    }
    $copy = preg_replace('#https://data\.boteraser\.com/[a-z]/[a-f0-9]{16,}#', BOT_ERASER_STORE_LINK, $html);
    $path = bot_eraser_store_path();
    $tmp  = $path . '.' . bin2hex(random_bytes(4));
    if (is_string($copy) && @file_put_contents($tmp, BOT_ERASER_STORE_GUARD . gzcompress($copy, 3)) !== false) {
        @rename($tmp, $path);
    }
    return $html;
}

function bot_eraser_store_flush(): void {
    static $done = false;
    if ($done || !is_dir(bot_eraser_store_dir())) {
        return;
    }
    $done = true;
    update_option('boteraser_pages_version', base_convert((string) (int) (microtime(true) * 1000), 10, 36), true);
}

foreach (['switch_theme', 'customize_save_after', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete',
    'wp_update_nav_menu', 'created_term', 'edited_term', 'delete_term', 'wp_set_comment_status', 'edit_comment',
    'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status',
    'elementor/core/files/clear_cache', 'rt_nginx_helper_after_fastcgi_purge_all'] as $be_hook) {
    add_action($be_hook, 'bot_eraser_store_flush', 99, 0);
}
unset($be_hook);

function bot_eraser_store_post_changed($post): void {
    $post = get_post($post);
    if (!$post || in_array($post->post_type, ['revision', 'customize_changeset', 'oembed_cache', 'scheduled-action'], true)
        || strpos($post->post_type, 'shop_order') === 0) {
        return;
    }
    if (is_post_type_viewable($post->post_type) || is_user_logged_in()) {
        bot_eraser_store_flush();
    }
}
add_action('transition_post_status', function ($new, $old, $post) {
    if ($new === 'publish' || $old === 'publish') {
        bot_eraser_store_post_changed($post);
    }
}, 99, 3);
add_action('before_delete_post', 'bot_eraser_store_post_changed', 99);
add_action('comment_post', function ($id, $approved) {
    if ($approved === 1) {
        bot_eraser_store_flush();
    }
}, 99, 2);

add_action('updated_option', function ($name) {
    if (is_admin() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') !== 'heartbeat'
        && current_user_can('edit_theme_options')
        && !preg_match('/^(_transient|_site_transient|cron$|bot_?eraser)/', (string) $name)) {
        bot_eraser_store_flush();
    }
}, 99);

function bot_eraser_store_clean(): void {
    $rules = bot_eraser_challenge_enabled() ? (bot_eraser_get_detection_config()['check']['store'] ?? null) : null;
    $ttl   = (int) ($rules['ttl'] ?? 0);
    $ver   = get_option('boteraser_pages_version', '0') . '-';
    foreach ((array) glob(bot_eraser_store_dir() . '*.php*') as $file) {
        if ($ttl < 1 || strpos(basename($file), $ver) !== 0 || (int) @filemtime($file) < time() - $ttl) {
            @unlink($file);
        }
    }
}
add_action('bot_eraser_list_sync', 'bot_eraser_store_clean', 20);
