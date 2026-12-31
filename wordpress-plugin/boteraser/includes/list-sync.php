<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_list_names(): array {
    return [
        'map',
        'detection',
        'scanner',
        'rate_limited_bots',
        'blacklist_ips',
        'blacklist_bots',
        'whitelist',
        'good_bots',
        'greylist',
        'blacklist',
        'country',
    ];
}

function bot_eraser_list_compile(string $body): array {
    $exact        = [];
    $v4           = [];
    $v6           = [];
    $bot_patterns = [];
    $count        = 0;

    foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
        $val = trim($line);
        if ($val === '' || $val[0] === '#') {
            continue;
        }

        if (strpos($val, ',') !== false) {
            $row = str_getcsv($val, ',', '"', '\\');
            $val = trim((string) $row[0]);
        }
        if ($val === '' || strcasecmp($val, 'ip') === 0) {
            continue;
        }

        if (strpos($val, '/') !== false) {
            list($net, $prefix) = array_pad(explode('/', $val, 2), 2, '');
            if (ctype_digit($prefix) && filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $r = bot_eraser_cidr4_range($net, (int) $prefix);
                if ($r) { $v4[] = $r; $count++; }
                continue;
            }
            if (ctype_digit($prefix) && filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $r = bot_eraser_cidr6_range($net, (int) $prefix);
                if ($r) { $v6[] = $r; $count++; }
                continue;
            }
        }

        if (filter_var($val, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $exact[$val] = 1; $count++;
        } elseif (filter_var($val, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = @inet_pton($val);
            if ($bin !== false) { $v6[] = [$bin, $bin]; $count++; }
        } else {

            $bot_patterns[] = $val; $count++;
        }
    }

    return [
        'exact' => $exact,
        'v4'    => bot_eraser_merge_ranges($v4),
        'v6'    => $v6,
        'bots'  => bot_eraser_compile_bot_patterns($bot_patterns),
        'count' => $count,
    ];
}

function bot_eraser_compile_bot_patterns(array $patterns): array {

    $canaries = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0',
    ];

    $safe = [];
    foreach ($patterns as $p) {
        if ($p === '') {
            continue;
        }
        if (@preg_match('~' . $p . '~i', '') === false) {
            $p = preg_quote($p, '~');
        }
        $rx = '~' . $p . '~i';
        foreach ($canaries as $canary) {
            if (@preg_match($rx, $canary)) {
                continue 2;
            }
        }
        $safe[] = $p;
    }
    if (empty($safe)) {
        return [];
    }

    $chunks = [];
    foreach (array_chunk($safe, 200) as $group) {
        $chunk = '~(?:' . implode('|', $group) . ')~i';
        if (@preg_match($chunk, '') === false) {
            $chunk = '~(?:' . implode('|', array_map(function ($p) {
                return preg_quote($p, '~');
            }, $group)) . ')~i';
        }
        $chunks[] = $chunk;
    }
    return $chunks;
}

function bot_eraser_cidr4_range(string $net, int $prefix) {
    if ($prefix < 0 || $prefix > 32) {
        return null;
    }
    $base = ip2long($net);
    if ($base === false) {
        return null;
    }
    $base = $base & 0xFFFFFFFF;
    $mask = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
    $start = $base & $mask;
    $end   = $start | (~$mask & 0xFFFFFFFF);
    return [$start, $end];
}

function bot_eraser_cidr6_range(string $net, int $prefix) {
    if ($prefix < 0 || $prefix > 128) {
        return null;
    }
    $bin = @inet_pton($net);
    if ($bin === false || strlen($bin) !== 16) {
        return null;
    }
    $start = str_repeat("\0", 16);
    $end   = str_repeat("\0", 16);
    for ($i = 0; $i < 16; $i++) {
        $bits = $prefix - ($i * 8);
        if ($bits >= 8) {
            $mask = 0xFF;
        } elseif ($bits <= 0) {
            $mask = 0x00;
        } else {
            $mask = (0xFF << (8 - $bits)) & 0xFF;
        }
        $byte = ord($bin[$i]);
        $start[$i] = chr($byte & $mask);
        $end[$i]   = chr(($byte & $mask) | (~$mask & 0xFF));
    }
    return [$start, $end];
}

function bot_eraser_merge_ranges(array $ranges): array {
    if (empty($ranges)) {
        return [];
    }
    usort($ranges, function ($a, $b) {
        return $a[0] <=> $b[0];
    });
    $merged = [];
    $cur    = $ranges[0];
    $n      = count($ranges);
    for ($i = 1; $i < $n; $i++) {
        $r = $ranges[$i];
        if ($r[0] <= $cur[1] + 1) {
            if ($r[1] > $cur[1]) {
                $cur[1] = $r[1];
            }
        } else {
            $merged[] = $cur;
            $cur = $r;
        }
    }
    $merged[] = $cur;
    return $merged;
}

require_once __DIR__ . '/scanner/scan-rules.php';

function bot_eraser_detection_rules_path(): string {
    return bot_eraser_list_dir() . 'detection.php';
}

function bot_eraser_detection_rules_load(): array {
    if ((string) get_option('bot_eraser_api_key', '') === '') {
        return [];
    }
    $path  = bot_eraser_detection_rules_path();
    $rules = is_file($path) ? include $path : null;
    return is_array($rules) ? $rules : [];
}

function bot_eraser_rules_regex_ok(array $rules, bool $all = false): bool {
    foreach ($rules as $key => $val) {
        if (is_array($val)) {
            if (!bot_eraser_rules_regex_ok($val, $all)) {
                return false;
            }
        } elseif (is_string($val) && $val !== ''
            && ($all || $key === 'regex' || substr((string) $key, -3) === '_re')
            && @preg_match($val, '') === false) {
            return false;
        }
    }
    return true;
}

function bot_eraser_rules_parse(string $name, string $body): ?array {
    $rules = json_decode($body, true);
    if (!is_array($rules)) {
        return null;
    }
    if ($name === 'scanner') {
        return boteraser_scan_rules_valid($rules) && bot_eraser_rules_regex_ok($rules) ? $rules : null;
    }
    if (empty($rules['patterns']) || !is_array($rules['patterns'])
        || (isset($rules['waf']) && !is_array($rules['waf']))) {
        return null;
    }
    return bot_eraser_rules_regex_ok($rules['patterns'], true)
        && bot_eraser_rules_regex_ok($rules['waf'] ?? [], true) ? $rules : null;
}

function bot_eraser_list_sync_one(string $name, string $api_key): bool {
    $is_rules = $name === 'detection' || $name === 'scanner';

    $etag = $is_rules && !is_file(bot_eraser_list_dir() . $name . '.php')
        ? '' : (string) get_option('bot_eraser_list_etag_' . $name, '');
    $response = wp_remote_post(BOT_ERASER_LIST_URL, [
        'body'    => ['api_key' => $api_key, 'list' => $name, 'challenge' => bot_eraser_challenge_enabled() ? 1 : 0],
        'headers' => ['If-None-Match' => $etag],
        'timeout' => 20,
    ]);

    if (is_wp_error($response)) {
        error_log('Boteraser list sync (' . $name . '): ' . $response->get_error_message());
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 304) {
        return false;
    }
    if ($code !== 200) {
        error_log('Boteraser list sync (' . $name . '): unexpected HTTP ' . $code);
        return false;
    }

    $body = (string) wp_remote_retrieve_body($response);

    if ($name === 'map') {

        $dir = bot_eraser_list_dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        $raw = $dir . 'map.txt';
        if (file_put_contents($raw, $body, LOCK_EX) === false) {
            error_log('Boteraser list sync (map): failed to write ' . $raw);
        }
        update_option('bot_eraser_list_etag_map', (string) wp_remote_retrieve_header($response, 'etag'), false);
        update_option('bot_eraser_list_synced_map', time(), false);
        return true;
    }

    if ($is_rules) {
        $compiled = bot_eraser_rules_parse($name, $body);
        if ($compiled === null) {
            error_log('Boteraser list sync (' . $name . '): invalid payload, keeping the previous copy');
            return false;
        }
        $count = count($compiled);
    } else {
        $compiled = bot_eraser_list_compile($body);
        $count    = (int) $compiled['count'];
        unset($compiled['count']);
    }

    $dir = bot_eraser_list_dir();
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    $path   = $dir . $name . '.php';

    $export = "<?php\nif (!defined('ABSPATH') && !defined('BOT_ERASER_PREPEND')) { exit; }\nreturn " . var_export($compiled, true) . ";\n";
    if (file_put_contents($path, $export, LOCK_EX) === false) {
        error_log('Boteraser list sync (' . $name . '): failed to write ' . $path);
        return false;
    }
    if (function_exists('bot_eraser_invalidate_opcache')) {
        bot_eraser_invalidate_opcache($path);
    }

    update_option('bot_eraser_list_etag_' . $name, (string) wp_remote_retrieve_header($response, 'etag'), false);
    update_option('bot_eraser_list_synced_' . $name, time(), false);
    update_option('bot_eraser_list_count_' . $name, $count, false);

    return true;
}

function bot_eraser_list_reconcile_blocks(): int {
    $file = bot_eraser_list_blocked_path();
    if (!is_file($file)) {
        return 0;
    }
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    $blocked = include $file;
    if (!is_array($blocked) || empty($blocked)) {
        return 0;
    }

    $reasons = get_option('bot_eraser_block_reasons', []);
    if (!is_array($reasons)) {
        $reasons = [];
    }

    if (function_exists('opcache_invalidate')) {
        foreach (bot_eraser_list_names() as $ln) {
            $lf = bot_eraser_list_dir() . $ln . '.php';
            if (is_file($lf)) {
                opcache_invalidate($lf, true);
            }
        }
    }

    $blocking = ['blacklist_ips', 'blacklist_bots', 'blacklist', 'rate_limited_bots', 'greylist'];

    $whitelist = bot_eraser_list_load('whitelist', true);

    $now      = time();
    $released = [];

    foreach ($blocked as $ip => $expiry) {
        if ($expiry <= $now) {
            continue;
        }
        if (!isset($reasons[$ip]) || !is_array($reasons[$ip])) {
            continue;
        }

        $ua    = (string) ($reasons[$ip]['ua'] ?? '');
        $parts = array_filter(explode('|', (string) ($reasons[$ip]['source'] ?? '')));
        if (empty($parts)) {
            continue;
        }

        if ($whitelist
            && (bot_eraser_list_ip_match($whitelist, $ip) || bot_eraser_list_bot_match($whitelist, $ua))) {
            $released[] = $ip;
            continue;
        }

        $still_matches = false;
        $list_sourced  = true;
        foreach ($parts as $part) {
            list($name, $kind) = array_pad(explode(':', $part, 2), 2, '');
            if (!in_array($name, $blocking, true)) {
                $list_sourced = false;
                break;
            }
            $c = bot_eraser_list_load($name);
            if (!$c) {
                continue;
            }
            if ($kind === 'ua' ? bot_eraser_list_bot_match($c, $ua) : bot_eraser_list_ip_match($c, $ip)) {
                $still_matches = true;
                break;
            }
        }

        if ($list_sourced && !$still_matches) {
            $released[] = $ip;
        }
    }

    if (empty($released)) {
        return 0;
    }

    foreach ($released as $ip) {
        unset($blocked[$ip], $reasons[$ip]);
    }
    $blocked = array_filter($blocked, function ($expiry) use ($now) {
        return $expiry > $now;
    });

    bot_eraser_write_ip_cache($file, $blocked);
    update_option('bot_eraser_block_reasons', $reasons);
    set_transient('bot_eraser_blocked_ips', $blocked, DAY_IN_SECONDS);

    return count($released);
}

function bot_eraser_list_sync(): void {
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '') {
        return;
    }
    $changed = false;
    foreach (bot_eraser_list_names() as $name) {
        if (bot_eraser_list_sync_one($name, $api_key)) {
            $changed = true;
        }
    }
    if ($changed) {
        bot_eraser_list_reconcile_blocks();
    }
}
add_action('bot_eraser_list_sync', 'bot_eraser_list_sync');
add_action('bot_eraser_list_sync_once', 'bot_eraser_list_sync');

function bot_eraser_list_schedule(): void {
    if (!wp_next_scheduled('bot_eraser_list_sync')) {
        wp_schedule_event(time(), 'boteraser_15min', 'bot_eraser_list_sync');
    }

    $rules_due = (!is_file(bot_eraser_detection_rules_path()) || !is_file(boteraser_scan_rules_path()))
        && get_transient('bot_eraser_rules_boot') === false;
    if (($rules_due || !is_file(bot_eraser_list_dir() . 'blacklist_ips.php'))
        && (string) get_option('bot_eraser_api_key', '') !== ''
        && !wp_next_scheduled('bot_eraser_list_sync_once')) {
        if ($rules_due) {
            set_transient('bot_eraser_rules_boot', 1, 15 * MINUTE_IN_SECONDS);
        }
        wp_schedule_single_event(time(), 'bot_eraser_list_sync_once');
    }
}
add_action('init', 'bot_eraser_list_schedule');
