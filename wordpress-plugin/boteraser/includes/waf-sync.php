<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_waf_cache_path(): string {
    $up = wp_upload_dir();
    return trailingslashit($up['basedir']) . 'boteraser/waf-rules.php';
}

function bot_eraser_waf_id_category(string $id): string {
    $map = [
        '942' => 'sqli',
        '941' => 'xss',
        '932' => 'rce',
        '930' => 'lfi',
        '931' => 'rfi',
        '933' => 'php',
        '934' => 'ssti',
        '913' => 'scanner',
        '920' => 'protocol',
        '921' => 'protocol',
    ];
    return $map[substr($id, 0, 3)] ?? '';
}

function bot_eraser_waf_record_result(string $error = '') {
    if ($error === '') {
        update_option('bot_eraser_waf_checked', time(), false);
        update_option('bot_eraser_waf_last_error', '', false);
    } else {
        error_log('Boteraser WAF sync: ' . $error);
        update_option('bot_eraser_waf_last_error', $error, false);
        update_option('bot_eraser_waf_error_at', time(), false);
    }
}

function bot_eraser_waf_sync() {
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '') {
        return new WP_Error('boteraser_waf_no_key', __('No API key configured', 'bot-eraser'));
    }

    $response = wp_remote_post(BOT_ERASER_WAF_URL, [
        'body'    => ['api_key' => $api_key],
        'headers' => ['If-None-Match' => (string) get_option('bot_eraser_waf_etag', '')],
        'timeout' => 20,
    ]);

    if (is_wp_error($response)) {
        $msg = $response->get_error_message();
        bot_eraser_waf_record_result($msg);
        return new WP_Error('boteraser_waf_network', $msg);
    }

    $code = (int) wp_remote_retrieve_response_code($response);

    if ($code === 304) {

        bot_eraser_waf_record_result();
        return 'unchanged';
    }

    if ($code !== 200) {
        $msg = 'HTTP ' . $code;
        $detail = json_decode((string) wp_remote_retrieve_body($response), true);
        if (is_array($detail) && !empty($detail['message']) && is_string($detail['message'])) {
            $msg = sanitize_text_field($detail['message']);
        } elseif (is_array($detail) && !empty($detail['error']) && is_string($detail['error'])) {
            $msg .= ' ' . sanitize_text_field($detail['error']);
        }
        bot_eraser_waf_record_result($msg);
        return new WP_Error('boteraser_waf_http', $msg);
    }

    $body = (string) wp_remote_retrieve_body($response);
    if ($body === '') {
        bot_eraser_waf_record_result('empty response body');
        return new WP_Error('boteraser_waf_empty', 'empty response body');
    }

    $categories = [];
    $scoped     = [];
    $count = 0;
    foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $row = str_getcsv($line, ',', '"', '\\');
        if (count($row) < 4) {
            continue;
        }
        $id      = trim((string) $row[0]);
        $pattern = (string) $row[1];
        if ($pattern === '') {
            continue;
        }

        if (@preg_match($pattern, '') === false) {
            continue;
        }
        $cat = bot_eraser_waf_id_category($id);
        if ($cat === '') {
            continue;
        }

        $scope = isset($row[5]) ? trim((string) $row[5]) : 'url';
        if ($scope === '' || $scope === 'url') {
            $categories[$cat][] = $pattern;
        } elseif ($scope === 'method' || $scope === 'cookies') {
            $scoped[$scope][$cat][] = $pattern;
        } elseif (strpos($scope, 'headers:') === 0) {
            $hname = substr($scope, 8);
            if ($hname === '') {
                $hname = '*';
            }
            $scoped['headers'][$hname][$cat][] = $pattern;
        } else {
            continue;
        }
        $count++;
    }
    if ($scoped) {
        $categories['_scoped'] = $scoped;
    }

    if ($count === 0) {
        bot_eraser_waf_record_result('no valid rules parsed');
        return new WP_Error('boteraser_waf_parse', 'no valid rules parsed');
    }

    $export = "<?php\nif (!defined('ABSPATH')) { exit; }\nreturn "
        . var_export($categories, true) . ";\n";

    $path = bot_eraser_waf_cache_path();
    if (!is_dir(dirname($path))) {
        wp_mkdir_p(dirname($path));
    }
    if (file_put_contents($path, $export, LOCK_EX) === false) {
        bot_eraser_waf_record_result('failed to write ' . $path);
        return new WP_Error('boteraser_waf_write', 'failed to write rule cache');
    }

    update_option('bot_eraser_waf_etag', (string) wp_remote_retrieve_header($response, 'etag'), false);
    update_option('bot_eraser_waf_synced', time(), false);
    update_option('bot_eraser_waf_count', $count, false);
    bot_eraser_waf_record_result();
    return 'updated';
}
add_action('bot_eraser_waf_sync', 'bot_eraser_waf_sync');

function bot_eraser_waf_status(): array {
    $checked = (int) get_option('bot_eraser_waf_checked', 0);
    $ago = function (int $ts): string {
        return $ts > 0
            ? sprintf(__('%s ago', 'bot-eraser'), human_time_diff($ts))
            : __('never', 'bot-eraser');
    };
    return [
        'count'         => (int) get_option('bot_eraser_waf_count', 0),
        'checked_label' => $ago($checked),
        'error'         => (string) get_option('bot_eraser_waf_last_error', ''),
        'error_label'   => $ago((int) get_option('bot_eraser_waf_error_at', 0)),
    ];
}

function bot_eraser_waf_load_rules() {
    $path = bot_eraser_waf_cache_path();
    if (!is_file($path)) {
        return null;
    }
    $rules = include $path;
    return is_array($rules) ? $rules : null;
}

function bot_eraser_waf_schedule() {
    if (!wp_next_scheduled('bot_eraser_waf_sync')) {
        wp_schedule_event(time(), 'boteraser_6h', 'bot_eraser_waf_sync');
    }

    if (!is_file(bot_eraser_waf_cache_path())
        && (string) get_option('bot_eraser_api_key', '') !== ''
        && !wp_next_scheduled('bot_eraser_waf_sync_once')) {
        wp_schedule_single_event(time(), 'bot_eraser_waf_sync_once');
    }
}
add_action('bot_eraser_waf_sync_once', 'bot_eraser_waf_sync');
add_action('init', 'bot_eraser_waf_schedule');
