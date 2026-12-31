<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_challenge_enabled(): bool {
    return (bool) get_option('boteraser_bot_challenge', 0);
}

function bot_eraser_check_rules(): ?array {
    if (php_sapi_name() === 'cli' || bot_eraser_license_block() || (string) get_option('bot_eraser_api_key', '') === '') {
        return null;
    }
    $rules = bot_eraser_get_detection_config()['check'] ?? null;
    if (!is_array($rules) || empty($rules['mode']) || strpos((string) ($rules['url'] ?? ''), 'https://') !== 0) {
        return null;
    }
    $cookie = $_COOKIE['be_test'] ?? '';
    $tester = is_string($cookie) && $cookie !== '' && hash_equals((string) ($rules['test'] ?? ''), hash('sha256', $cookie));
    if (!$tester && !bot_eraser_challenge_enabled()) {
        return null;
    }
    if ($tester && is_array($rules['trial'] ?? null)) {
        $rules = array_merge($rules, $rules['trial']);
    }
    if ($rules['mode'] === 'test') {
        if (!$tester) {
            return null;
        }
    } elseif ($rules['mode'] !== 'on') {
        return null;
    }
    return $rules;
}

function bot_eraser_check_whitelisted(string $ip): bool {
    $list = bot_eraser_list_load('whitelist');
    return $list && (bot_eraser_list_ip_match($list, $ip) || bot_eraser_list_bot_match($list, $_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function bot_eraser_check_policy(): ?array {
    static $policy = false;
    if ($policy !== false) {
        return $policy;
    }
    $policy = null;
    $rules  = bot_eraser_check_rules();
    if (!$rules) {
        return null;
    }
    $ip = bot_eraser_get_visitor_ip();
    if ($ip === '0.0.0.0' || bot_eraser_is_self_ip($ip) || (function_exists('is_user_logged_in') && is_user_logged_in())
        || (in_array($ip, (array) ($rules['own_ips'] ?? []), true) && bot_eraser_check_ua_is($rules, 'own_re'))
        || bot_eraser_check_whitelisted($ip) || bot_eraser_is_good_bot($ip)) {
        return null;
    }
    $policy = $rules;
    return $policy;
}

function bot_eraser_check_mac(string $purpose, string $data): string {
    return hash_hmac('sha256', $purpose . '|' . $data, (string) get_option('bot_eraser_api_key', ''));
}

function bot_eraser_check_device(): string {
    $ip  = (string) inet_pton(bot_eraser_get_visitor_ip());
    $net = bin2hex(substr($ip, 0, strlen($ip) === 4 ? 3 : 6));
    return $net . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '');
}

function bot_eraser_check_url(string $return, int $level, bool $frame = false): string {
    $rand   = bin2hex(random_bytes(8));
    $ticket = [
        's' => substr(hash('sha256', (string) get_option('bot_eraser_api_key', '')), 0, 16),
        'u' => $return,
        'n' => $rand . substr(bot_eraser_check_mac('nonce', $rand . '|' . bot_eraser_check_device()), 0, 16),
        't' => time(),
        'l' => $level,
        'h' => substr(hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 16),
    ];
    $body = rtrim(strtr(base64_encode((string) wp_json_encode($ticket)), '+/', '-_'), '=');
    return (string) bot_eraser_check_policy()['url'] . '?k=' . $body . '.' . bot_eraser_check_mac('check', $body) . ($frame ? '&f=1' : '');
}

function bot_eraser_check_visitor_key(): string {
    return 'bot_eraser_seen_ok_' . md5(bot_eraser_get_visitor_ip() . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function bot_eraser_check_pass_level(bool $spend = false): int {
    $cookie = $_COOKIE['be_pass'] ?? '';
    if (!is_string($cookie) || !preg_match('/^([a-f0-9]{16})\.(\d{10})\.([12])\.([a-f0-9]{64})$/', $cookie, $m)) {
        return 0;
    }
    if ((int) $m[2] < time()
        || !hash_equals(bot_eraser_check_mac('pass', "$m[1].$m[2].$m[3]|" . bot_eraser_check_device()), $m[4])) {
        return 0;
    }
    if ($spend) {
        $key  = 'bot_eraser_pass_' . $m[1];
        $used = (int) get_transient($key);
        if ($used >= (int) (bot_eraser_check_policy()['pass_uses'] ?? 0)) {
            return 0;
        }
        set_transient($key, $used + 1, max(60, (int) $m[2] - time()));
    }
    return (int) $m[3];
}

function bot_eraser_check_measured(): bool {
    return !empty($_COOKIE['be_seen']) && !empty(bot_eraser_check_policy()['once']) && bot_eraser_check_pass_level() > 0;
}

function bot_eraser_check_redeem($grant): bool {
    $policy = bot_eraser_check_policy();
    if (!$policy || !is_string($grant)
        || !preg_match('/^(([a-f0-9]{16})([a-f0-9]{16}))\.(\d{10})\.([12])\.([a-f0-9]{64})$/', $grant, $m)) {
        return false;
    }
    if (abs(time() - (int) $m[4]) > 120
        || !hash_equals(bot_eraser_check_mac('grant', "$m[1].$m[4].$m[5]"), $m[6])
        || !hash_equals(substr(bot_eraser_check_mac('nonce', $m[2] . '|' . bot_eraser_check_device()), 0, 16), $m[3])
        || get_transient('bot_eraser_grant_' . $m[2]) !== false) {
        return false;
    }
    set_transient('bot_eraser_grant_' . $m[2], 1, 300);
    set_transient(bot_eraser_check_visitor_key(), 1, 600);
    setcookie('be_act', '', ['expires' => 1, 'path' => '/']);

    $exp  = time() + (int) ($policy[$m[5] === '2' ? 'strict_ttl' : 'pass_ttl'] ?? 3600);
    $body = bin2hex(random_bytes(8)) . '.' . $exp . '.' . $m[5];
    $pass = $body . '.' . bot_eraser_check_mac('pass', $body . '|' . bot_eraser_check_device());
    setcookie('be_pass', $pass, ['expires' => $exp, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE['be_pass'] = $pass;
    if (!empty($policy['once'])) {

        setcookie('be_seen', '1', ['expires' => $exp, 'path' => '/', 'secure' => is_ssl(), 'samesite' => 'Lax']);
    }
    return true;
}

function bot_eraser_check_up(): bool {
    $up = get_transient('bot_eraser_check_up');
    if ($up === false) {
        $r  = wp_remote_head((string) bot_eraser_check_policy()['url'], ['timeout' => 2, 'redirection' => 0]);
        $up = is_wp_error($r) || wp_remote_retrieve_response_code($r) >= 500 ? '0' : '1';
        set_transient('bot_eraser_check_up', $up, 60);
    }
    return $up === '1';
}

function bot_eraser_check_here(): string {
    $home = wp_parse_url(home_url());
    return 'https://' . ($home['host'] ?? '') . remove_query_arg('be_ok', wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));
}

function bot_eraser_check_no_cache(): void {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
}

function bot_eraser_check_guard(): void {
    if (wp_doing_ajax() || wp_doing_cron() || !bot_eraser_check_policy()) {
        return;
    }
    if (isset($_GET['be_ok'])) {
        $ok = bot_eraser_check_redeem($_GET['be_ok']);
        bot_eraser_check_no_cache();
        if ($ok) {
            wp_safe_redirect(bot_eraser_check_here());
            exit;
        }
    }
    $path   = strtolower((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    $strict = false;
    foreach ((array) (bot_eraser_check_policy()['strict'] ?? []) as $end) {
        if ($end !== '' && substr(rtrim($path, '/'), -strlen($end)) === $end) {
            $strict = true;
            break;
        }
    }
    if (!$strict) {
        return;
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if (bot_eraser_check_pass_level($post) >= 2 || !bot_eraser_check_up()) {
        return;
    }
    bot_eraser_check_no_cache();
    if (!$post) {
        wp_redirect(bot_eraser_check_url(bot_eraser_check_here(), 2));
        exit;
    }

    $back = wp_validate_redirect((string) wp_get_raw_referer(), home_url('/'));
    $back = preg_replace('#^http://#', 'https://', remove_query_arg('be_ok', $back));
    wp_die(
        '<p>' . esc_html__('Please confirm that you are not a robot, then send the form again.', 'boteraser') . '</p><p><a href="'
        . esc_url(bot_eraser_check_url($back, 2)) . '">' . esc_html__('Continue', 'boteraser') . '</a></p>',
        esc_html__('Browser check', 'boteraser'),
        ['response' => 403]
    );
}
add_action('init', 'bot_eraser_check_guard', 0);

function bot_eraser_check_ua_is(array $rules, string $key): bool {
    $re = (string) ($rules[$key] ?? '');
    return $re !== '' && @preg_match($re, $_SERVER['HTTP_USER_AGENT'] ?? '') === 1;
}

function bot_eraser_check_section(array $rules): bool {
    $path = strtolower((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    foreach ((array) ($rules['first'] ?? []) as $start) {
        if ($start !== '' && strpos($path, $start) === 0) {
            return true;
        }
    }
    return false;
}

function bot_eraser_check_walk_ok(array $policy, int $level): bool {
    $rules = $policy['walk'] ?? null;
    if (!is_array($rules) || stripos($_SERVER['HTTP_SEC_PURPOSE'] ?? '', 'prefetch') !== false) {
        return true;
    }
    $key  = 'bot_eraser_walk_' . substr((string) $_COOKIE['be_pass'], 0, 16);
    $w    = get_transient($key);
    $w    = is_array($w) ? $w : ['n' => 0, 'm' => 0, 'c' => 0];
    $min  = intdiv(time(), 60);
    $w    = ['n' => $w['n'] + 1, 'm' => $min, 'c' => $w['m'] === $min ? $w['c'] + 1 : 1];
    set_transient($key, $w, DAY_IN_SECONDS);
    $used = min($w['n'], max(0, (int) ($_COOKIE['be_act'] ?? 0)));
    $idle = (int) ($rules[$level >= 2 ? 'idle_button' : 'idle'] ?? 0);
    $fast = (int) ($rules['fast'] ?? 0);
    return !($idle > 0 && $w['n'] - $used > $idle) && !($fast > 0 && $w['c'] > $fast);
}

function bot_eraser_check_grace(array $policy): bool {
    if (!empty($_COOKIE['be_pass'])) {
        return false;
    }
    $key  = bot_eraser_check_visitor_key();
    $used = get_transient($key);
    $max  = (int) ($policy['walk']['grace'] ?? 0);
    if ($used === false || ($max > 0 && (int) $used > $max)) {
        return false;
    }
    if ($max > 0) {
        set_transient($key, (int) $used + 1, 600);
    }
    return true;
}

function bot_eraser_check_first(array $policy): bool {
    return bot_eraser_check_section($policy) && !bot_eraser_check_ua_is($policy, 'first_skip_re');
}

function bot_eraser_check_uncached(): void {
    $rules = wp_doing_cron() ? null : bot_eraser_check_rules();
    if (!$rules || empty($rules['no_store']) || !bot_eraser_check_section($rules)) {
        return;
    }
    if (!bot_eraser_store_rules()) {
        bot_eraser_store_mark();
    }
    header_register_callback(function () {
        header('X-Accel-Expires: 0');
        header('cf-edge-cache: no-cache');
        header('Cloudflare-CDN-Cache-Control: no-store');
        if (stripos(implode("\n", headers_list()), 'no-store') === false) {
            header('Cache-Control: private, no-cache, max-age=0', true);
        }
    });
}
add_action('init', 'bot_eraser_check_uncached', 0);

function bot_eraser_check_head_only(string $html): string {
    $end = stripos($html, '</head>');
    return $end === false ? '' : substr($html, 0, $end) . '</head><body></body></html>';
}

function bot_eraser_check_pages(int $count): void {
    $policy = bot_eraser_check_policy();
    if (!$policy) {
        return;
    }
    $free = (int) ($policy['free_pages'] ?? 0);
    if ((!bot_eraser_check_first($policy) && ($free < 1 || $count <= $free)) || is_feed() || is_robots() || headers_sent()
        || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $pass = bot_eraser_check_pass_level();
    $walk = $pass > 0 && !bot_eraser_check_walk_ok($policy, $pass);
    if (($pass > 0 && !$walk) || ($pass === 0 && bot_eraser_check_grace($policy)) || !bot_eraser_check_up()) {
        return;
    }
    bot_eraser_check_no_cache();
    if ($walk) {
        wp_redirect(bot_eraser_check_url(bot_eraser_check_here(), 2));
        exit;
    }
    if (bot_eraser_check_ua_is($policy, 'preview_re')) {
        header('X-Accel-Expires: 0');
        ob_start('bot_eraser_check_head_only');
        return;
    }
    wp_redirect(bot_eraser_check_url(bot_eraser_check_here(), 1));
    exit;
}

function bot_eraser_check_offer(): array {
    if (!bot_eraser_check_policy() || bot_eraser_check_pass_level() > 0) {
        return [];
    }
    $home = wp_parse_url(home_url(), PHP_URL_HOST);
    $page = (string) wp_get_raw_referer();
    if ($page === '' || strcasecmp((string) wp_parse_url($page, PHP_URL_HOST), (string) $home) !== 0) {
        $page = home_url('/');
    }
    $page = preg_replace('#^http://#', 'https://', $page);
    return ['check' => bot_eraser_check_url($page, 1, true), 'page' => bot_eraser_check_url($page, 1)];
}
