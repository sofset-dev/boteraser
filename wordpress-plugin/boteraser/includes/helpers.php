<?php

if (!defined('ABSPATH') && !defined('BOT_ERASER_PREPEND')) {
    exit;
}

define('BOT_ERASER_BLOCK_DURATION', 86400);
define('BOT_ERASER_LOG_MAX_ENTRIES', 10000);
define('BOT_ERASER_LOG_RETENTION_DAYS', 30);
define('BOT_ERASER_SCAN_TIMEOUT', 180);
define('BOT_ERASER_BF_MAX_ENTRIES', 1000);
define('BOT_ERASER_BF_TRIM_TO', 500);
define('BOT_ERASER_FP_RATE_LIMIT', 30);
define('BOT_ERASER_SERVER_MAX_IPS', 512);

function bot_eraser_prepend_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $root = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : dirname(__DIR__, 3);
        $file = $root . '/uploads/boteraser/lists/prepend-config.php';
        $data = is_file($file) ? include $file : null;
        $cfg  = is_array($data) ? $data : [];
    }
    return $cfg;
}

function bot_eraser_get_visitor_ip() {
    static $ip = null;
    if ($ip !== null) return $ip;

    $remote = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
    if ($remote === false) {
        $ip = '0.0.0.0';
        return $ip;
    }

    $source = function_exists('get_option')
        ? get_option('bot_eraser_ip_source', 'remote_addr')
        : (string) (bot_eraser_prepend_config()['ip_source'] ?? 'remote_addr');

    $manual = [
        'cloudflare'      => ['HTTP_CF_CONNECTING_IP'],
        'x_forwarded_for' => ['HTTP_X_FORWARDED_FOR'],
        'x_real_ip'       => ['HTTP_X_REAL_IP'],
    ];
    $ip = isset($manual[$source])
        ? (bot_eraser_first_ip_from_headers($manual[$source]) ?? $remote)
        : $remote;
    return $ip;
}

function bot_eraser_first_ip_from_headers(array $keys) {
    foreach ($keys as $h) {
        if (empty($_SERVER[$h])) continue;
        foreach (explode(',', $_SERVER[$h]) as $part) {
            $candidate = filter_var(trim($part), FILTER_VALIDATE_IP);
            if ($candidate !== false) {
                return $candidate;
            }
        }
    }
    return null;
}

function bot_eraser_is_self_ip($ip) {
    if (!is_string($ip) || $ip === '' || $ip === '0.0.0.0') {
        return false;
    }

    if (strpos($ip, '127.') === 0 || $ip === '::1') {
        return true;
    }

    foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $k) {
        if (!empty($_SERVER[$k]) && $ip === $_SERVER[$k]) {
            return true;
        }
    }

    if (!function_exists('get_transient')) {
        return in_array($ip, (array) (bot_eraser_prepend_config()['self_ips'] ?? []), true);
    }

    static $self_ips = null;
    if ($self_ips === null) {
        $self_ips = false;
        if (function_exists('get_transient')) {
            $cached = get_transient('bot_eraser_self_ips');
            if (is_array($cached)) {
                $self_ips = $cached;
            }
        }
        if ($self_ips === false) {
            $self_ips = [];
            $host = function_exists('home_url') ? (parse_url(home_url(), PHP_URL_HOST) ?: '') : '';
            if ($host === '' && !empty($_SERVER['HTTP_HOST'])) {
                $host = $_SERVER['HTTP_HOST'];
            }
            if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP)) {
                $recs = @dns_get_record($host, DNS_A + DNS_AAAA);
                if (is_array($recs)) {
                    foreach ($recs as $r) {
                        if (!empty($r['ip']))   $self_ips[] = $r['ip'];
                        if (!empty($r['ipv6'])) $self_ips[] = $r['ipv6'];
                    }
                }
            }
            if (function_exists('set_transient')) {
                set_transient('bot_eraser_self_ips', $self_ips, 6 * HOUR_IN_SECONDS);
            }
        }
    }

    return in_array($ip, $self_ips, true);
}

function bot_eraser_gen_token(): string {
    $host = function_exists('home_url') ? (parse_url(home_url(), PHP_URL_HOST) ?: '') : '';
    if ($host === '' && !empty($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
    }
    $site = substr(md5($host), 0, 8);
    return $site . bin2hex(random_bytes(16)) . dechex((int) round(microtime(true) * 1000000));
}

function bot_eraser_contributes_signals() {
    return (bool) get_option('boteraser_contribute_signals', 1);
}

function bot_eraser_send_min_signal($ip, $token, $reason = 'blocked_reentry') {
    if (!bot_eraser_contributes_signals()) return;
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '') return;
    $ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    $met = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $ver = function_exists('bot_eraser_get_detection_config')
        ? (string) (bot_eraser_get_detection_config()['version'] ?? '')
        : '';
    $fields = [
        time(),
        '',
        $ver,
        $ip,
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        $ua,
        '',
        $uri,
        '',
        $met,
        '',
        '',
        0,
        '',
        0,
        0,
        0,
        '',
        $reason,
        $token,
    ];
    $enc = [];
    foreach ($fields as $f) {
        $s = (string) $f;
        if (strpbrk($s, ",\"\n\r") !== false || strpos($s, ' ') !== false) {
            $enc[] = '"' . str_replace('"', '""', $s) . '"';
        } else {
            $enc[] = $s;
        }
    }
    wp_remote_post('https://data.boteraser.com/signal.php', [
        'body'     => implode(',', $enc) . "\n",
        'timeout'  => 1,
        'blocking' => false,
        'headers'  => ['Content-Type' => 'text/plain; charset=utf-8', 'X-Api-Key' => $api_key],
    ]);
}

function bot_eraser_never_cache(): void {
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
    header('Pragma: no-cache', true);
    header('X-Accel-Expires: 0', true);
    header('X-LiteSpeed-Cache-Control: no-cache', true);
    header('Cloudflare-CDN-Cache-Control: no-store', true);
}

function bot_eraser_emit_analyze_capture($token = '', $use_302 = false) {

    if ($token === '') {
        $token = bot_eraser_gen_token();
    }
    $url = 'https://data.boteraser.com/' . chr(random_int(97, 122)) . '/' . $token;
    bot_eraser_never_cache();
    if (!headers_sent()) {
        header('Refresh: 0; url=' . $url, true);
        if ($use_302) {
            header('Location: ' . $url, true, 302);
        }
    }
    $u = htmlspecialchars($url, ENT_QUOTES);
    $origin = '';
    $pu = parse_url($url);
    if (!empty($pu['scheme']) && !empty($pu['host'])) {
        $origin = $pu['scheme'] . '://' . $pu['host'];
    }
    $o = htmlspecialchars($origin, ENT_QUOTES);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
    echo '<meta http-equiv="refresh" content="0;url=' . $u . '">';

    if ($origin !== '') {
        echo '<link rel="preconnect" href="' . $o . '" crossorigin>';
    }

    echo '<link rel="stylesheet" href="' . $u . '">';
    echo '</head><body>';

    $hidden = 'position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);border:0';
    echo '<img src="' . $u . '" alt="" width="1" height="1" style="' . $hidden . '">';

    echo '<a href="' . $u . '" style="' . $hidden . ';white-space:nowrap">.</a>';

    echo '<iframe src="' . $u . '" style="' . $hidden . '" aria-hidden="true" tabindex="-1"></iframe>';

    echo '<script>try{fetch(' . json_encode($url) . ',{mode:"no-cors",cache:"no-store"})}catch(e){}location.replace(' . json_encode($url) . ')</script>';
    echo '</body></html>';
    exit;
}

function bot_eraser_b1_done_path(): string {
    return __DIR__ . '/sig-snap.php';
}

function bot_eraser_b1_done(string $ip): bool {
    $file = bot_eraser_b1_done_path();
    $data = is_file($file) ? include $file : null;
    return is_array($data) && isset($data[$ip]) && time() < $data[$ip];
}

function bot_eraser_b1_mark_done(string $ip, int $expiry): void {
    $file = bot_eraser_b1_done_path();
    $data = is_file($file) ? include $file : [];
    if (!is_array($data)) {
        $data = [];
    }
    $now  = time();
    $data = array_filter($data, function ($exp) use ($now) {
        return $exp > $now;
    });
    $data[$ip] = max($now + 60, $expiry);
    file_put_contents($file, '<?php return ' . var_export($data, true) . ';', LOCK_EX);
    bot_eraser_invalidate_opcache($file);
}

function bot_eraser_hits_file(): string {
    return __DIR__ . '/hits.log';
}

function bot_eraser_hit_incr(string $ip): void {
    if ($ip === '' || $ip === '0.0.0.0') {
        return;
    }
    if (function_exists('apcu_inc')) {
        $ok = false;
        apcu_inc('be_hits_' . md5($ip), 1, $ok, 86400);
        return;
    }

    $file = bot_eraser_hits_file();
    if (@filesize($file) > 1048576) {
        return;
    }
    @file_put_contents($file, $ip . "\n", FILE_APPEND);
}

function bot_eraser_hit_flush(): void {
    if (!function_exists('get_option')) {
        return;
    }
    $reasons = get_option('bot_eraser_block_reasons', []);
    if (!is_array($reasons)) {
        $reasons = [];
    }
    $changed = false;

    if (function_exists('apcu_fetch') && function_exists('apcu_dec')) {
        foreach ($reasons as $ip => $r) {
            $ok    = false;
            $delta = apcu_fetch('be_hits_' . md5($ip), $ok);
            if ($ok && (int) $delta > 0) {
                $reasons[$ip]['count'] = max(1, (int) ($r['count'] ?? 1)) + (int) $delta;
                apcu_dec('be_hits_' . md5($ip), (int) $delta);
                $changed = true;
            }
        }
    }

    $file = bot_eraser_hits_file();
    if (is_file($file)) {
        $tmp = @tempnam(dirname($file), '.betmp');
        if (@rename($file, $tmp)) {
            $lines = @file($tmp, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            @unlink($tmp);
            foreach (array_count_values($lines) as $ip => $delta) {
                if (isset($reasons[$ip])) {
                    $reasons[$ip]['count'] = max(1, (int) ($reasons[$ip]['count'] ?? 1)) + (int) $delta;
                    $changed = true;
                }
            }
        }
    }

    if ($changed) {
        update_option('bot_eraser_block_reasons', $reasons);
    }
}

function bot_eraser_license_block_path(): string {
    $root = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : dirname(__DIR__, 3);
    return $root . '/uploads/boteraser/license-block.php';
}

function bot_eraser_license_block(): ?array {
    $file = bot_eraser_license_block_path();
    if (!is_file($file)) {
        return null;
    }
    $data = @include $file;
    return is_array($data) ? $data : null;
}

function bot_eraser_invalidate_opcache($file) {
    static $scheduled = [];
    if (isset($scheduled[$file])) return;
    $scheduled[$file] = true;
    register_shutdown_function(function() use ($file) {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    });
}

function bot_eraser_write_ip_cache($file, array $ips) {
    $php = '<?php return ' . var_export($ips, true) . ';';
    $tmp = @tempnam(dirname($file), '.betmp');
    if ($tmp === false) {

        return @file_put_contents($file, $php, LOCK_EX) !== false;
    }
    if (@file_put_contents($tmp, $php, LOCK_EX) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    @chmod($file, 0644);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    return true;
}

function bot_eraser_debug_log($message) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('Boteraser: ' . $message);
    }
}
