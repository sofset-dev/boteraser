<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_ts_is_enabled() {
    return (bool) get_option('boteraser_ts_enabled', true);
}

function bot_eraser_ts_get_ptr($ip) {
    $key = 'bot_eraser_ts_ptr_' . md5($ip);
    $cached = get_transient($key);
    if ($cached !== false) return $cached === '0' ? false : $cached;

    $host = @gethostbyaddr($ip);
    $result = ($host && $host !== $ip) ? $host : false;
    set_transient($key, $result === false ? '0' : $result, 6 * HOUR_IN_SECONDS);
    return $result;
}

function bot_eraser_ts_fcrdns_ok($ip, $ptr_host) {
    $key = 'bot_eraser_ts_fcrdns_' . md5($ip);
    $cached = get_transient($key);
    if ($cached !== false) return $cached === '1';

    $forward = @gethostbyname($ptr_host);
    $ok = ($forward && $forward === $ip);
    if (!$ok && strpos($ip, ':') !== false) {
        foreach ((array) @dns_get_record($ptr_host, DNS_AAAA) as $r) {
            $ok = $ok || inet_pton((string) ($r['ipv6'] ?? '::')) === inet_pton($ip);
        }
    }
    set_transient($key, $ok ? '1' : '0', 6 * HOUR_IN_SECONDS);
    return $ok;
}

function bot_eraser_ts_rate_id($ip, $ua) {
    $sid = $_COOKIE['be_sid'] ?? '';
    if (is_string($sid) && preg_match('/^[a-f0-9]{32}$/', $sid)) {
        return 'sid:' . $sid;
    }
    if (!headers_sent()) {
        $new    = bin2hex(random_bytes(16));
        $secure = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        setcookie('be_sid', $new, [
            'expires'  => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        $_COOKIE['be_sid'] = $new;
        return 'sid:' . $new;
    }
    return 'ip:' . $ip . '|' . substr((string) $ua, 0, 30);
}

function bot_eraser_ts_track_request($rate_id, $window) {
    $key = 'bot_eraser_ts_cnt_' . md5($rate_id);
    $count = (int) get_transient($key);
    $count++;
    set_transient($key, $count, $window);
    return $count;
}

function bot_eraser_ts_get_first_seen($rate_id, $window) {
    $key = 'bot_eraser_ts_first_' . md5($rate_id);
    $first = get_transient($key);
    if ($first === false) {
        $first = time();
        set_transient($key, $first, $window);
    }
    return (int) $first;
}

function bot_eraser_build_server_context($ip, array $overrides = []) {
    $config = bot_eraser_get_detection_config();

    $ua      = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $window  = (int) ($config['rate_window'] ?? 0);
    $rate_id = bot_eraser_ts_rate_id($ip, $ua);
    $count   = $window > 0 ? bot_eraser_ts_track_request($rate_id, $window) : 0;
    $first   = $window > 0 ? bot_eraser_ts_get_first_seen($rate_id, $window) : time();

    $ptr       = bot_eraser_ts_get_ptr($ip);
    $fcrdns_ok = $ptr !== false ? bot_eraser_ts_fcrdns_ok($ip, $ptr) : null;
    $wba       = function_exists('bot_eraser_wba_status') ? bot_eraser_wba_status() : 'none';

    $grace = (int) ($config['js_grace_seconds'] ?? 0);
    $js_missing = $grace > 0 && (time() - $first) >= $grace
        && function_exists('bot_eraser_check_js_signal_missing')
        && bot_eraser_check_js_signal_missing($ip)
        && !bot_eraser_check_measured();

    $uri  = $_SERVER['REQUEST_URI'] ?? '';

    $ctx = [
        'ua'            => $ua,
        'headers'       => bot_eraser_ts_raw_headers(),
        'ptr'           => $ptr,
        'fcrdns_ok'     => $fcrdns_ok,
        'request_count' => $count,

        'ip_request_count' => $window > 0 ? bot_eraser_ts_track_request('ipagg:' . $ip, $window) : 0,
        'wba_status'    => $wba,
        'js_missing'    => $js_missing,
        'request_path'  => parse_url($uri, PHP_URL_PATH) ?: '',
        'query_string'  => $_SERVER['QUERY_STRING'] ?? '',

        'method'        => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'cookie_header' => $_SERVER['HTTP_COOKIE'] ?? '',
        'waf_headers'   => bot_eraser_ts_waf_headers(),
        'honeypot_url'  => (bool) get_query_var('boteraser_trap'),
        'failed_count'  => function_exists('bot_eraser_bf_count_for_ip') ? bot_eraser_bf_count_for_ip($ip) : 0,

        'bf_max'        => function_exists('bot_eraser_bf_max_attempts') ? bot_eraser_bf_max_attempts() : 0,
        'ip'            => $ip,
        'is_self'       => bot_eraser_is_self_ip($ip),
    ];

    return array_merge($ctx, $overrides);
}

function bot_eraser_ts_waf_headers(): array {
    $map = [
        'user-agent'       => 'HTTP_USER_AGENT',
        'x-forwarded-for'  => 'HTTP_X_FORWARDED_FOR',
        'x-real-ip'        => 'HTTP_X_REAL_IP',
        'x-forwarded-host' => 'HTTP_X_FORWARDED_HOST',
        'true-client-ip'   => 'HTTP_TRUE_CLIENT_IP',
        'client-ip'        => 'HTTP_CLIENT_IP',
        'forwarded'        => 'HTTP_FORWARDED',
    ];
    $out = [];
    foreach ($map as $name => $sv) {
        if (!empty($_SERVER[$sv])) {
            $out[$name] = (string) $_SERVER[$sv];
        }
    }
    return $out;
}

function bot_eraser_ts_raw_headers(): array {
    return [
        'accept'          => $_SERVER['HTTP_ACCEPT'] ?? '',
        'accept_language' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
        'accept_encoding' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '',
        'connection'      => $_SERVER['HTTP_CONNECTION'] ?? '',
        'sec_fetch_site'  => $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '',
        'sec_fetch_mode'  => $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '',
        'sec_fetch_dest'  => $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '',
    ];
}

function bot_eraser_ts_handle_request() {
    if (!bot_eraser_ts_is_enabled()) return;
    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return;

    foreach ($_COOKIE as $name => $value) {
        if (strpos($name, 'wordpress_logged_in_') === 0) return;
    }

    $ip = bot_eraser_get_visitor_ip();
    if ($ip === '0.0.0.0') return;
    if (current_user_can('manage_options')) return;

    if (function_exists('bot_eraser_is_ip_blocked') && bot_eraser_is_ip_blocked($ip)) return;

    $config = bot_eraser_get_detection_config();
    $ctx    = bot_eraser_build_server_context($ip);
    $result = bot_eraser_detect($ctx, $config);

    if (!empty($result['bot'])) {
        $token = bot_eraser_gen_token();
        bot_eraser_send_telemetry($result, ['ip' => $ip, 'ptr' => $ctx['ptr'] ?: '', 'token' => $token]);
        $GLOBALS['bot_eraser_capture_token'] = $token;

        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
            header('Pragma: no-cache', true);
        }

        if (($result['path'] ?? '') === 'B' && function_exists('bot_eraser_emit_analyze_capture')) {
            bot_eraser_emit_analyze_capture($token, true);
        }

        $key = 'bot_eraser_cap_toggle_' . md5($ip);
        $n   = (int) get_transient($key);
        set_transient($key, $n + 1, 300);
        if (($n % 2) === 1 && function_exists('bot_eraser_emit_analyze_capture')) {
            bot_eraser_emit_analyze_capture($token, true);
        }

    }
    bot_eraser_check_pages((int) $ctx['request_count']);
}
add_action('template_redirect', 'bot_eraser_ts_handle_request', 2);

function bot_eraser_ts_check_endpoint() {
    if (!bot_eraser_ts_is_enabled()) return;
    if (function_exists('wp_doing_cron') && wp_doing_cron()) return;
    foreach ($_COOKIE as $name => $value) {
        if (strpos($name, 'wordpress_logged_in_') === 0) return;
    }
    $ip = bot_eraser_get_visitor_ip();
    if ($ip === '0.0.0.0') return;
    if (function_exists('current_user_can') && current_user_can('manage_options')) return;
    if (function_exists('bot_eraser_is_ip_blocked') && bot_eraser_is_ip_blocked($ip)) return;

    $config = bot_eraser_get_detection_config();
    $ctx    = bot_eraser_build_server_context($ip);
    $result = bot_eraser_detect($ctx, $config);
    if (!empty($result['bot'])) {
        $token = bot_eraser_gen_token();
        bot_eraser_send_telemetry($result, ['ip' => $ip, 'ptr' => $ctx['ptr'] ?: '', 'token' => $token]);
        if (function_exists('bot_eraser_redirect_to_analyze')) {
            bot_eraser_redirect_to_analyze($token, ($result['path'] ?? '') === 'B');
        }
    }
}
add_action('xmlrpc_call', 'bot_eraser_ts_check_endpoint', 1);
add_filter('rest_pre_dispatch', function($result) {
    bot_eraser_ts_check_endpoint();
    return $result;
}, 1);
