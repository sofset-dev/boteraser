<?php
if (!defined('ABSPATH')) {
    exit;
}

function boteraser_scan_rules_path(): string {
    return bot_eraser_list_dir() . 'scanner.php';
}

function boteraser_scan_rules(bool $reset = false): array {
    static $rules = null;
    if ($rules === null || $reset) {
        $path  = boteraser_scan_rules_path();
        $data  = (string) get_option('bot_eraser_api_key', '') !== '' && is_file($path) ? include $path : null;
        $rules = is_array($data) ? $data : [];
    }
    return $rules;
}

function boteraser_scan_rule(string $path) {
    $node = boteraser_scan_rules();
    foreach (explode('.', $path) as $key) {
        if (!is_array($node) || !array_key_exists($key, $node)) {
            return null;
        }
        $node = $node[$key];
    }
    return $node;
}

function boteraser_scan_rules_valid(array $rules): bool {
    foreach (['php_patterns', 'js_patterns'] as $list) {
        if (empty($rules[$list]) || !is_array($rules[$list])) {
            return false;
        }
        foreach ($rules[$list] as $p) {
            if (!is_array($p) || !isset($p['id'], $p['label'], $p['regex'], $p['score'], $p['context'])) {
                return false;
            }
        }
    }
    foreach (['js', 'php'] as $list) {
        foreach ($rules['upload'][$list] ?? [[]] as $p) {
            if (!is_array($p) || !isset($p['type'], $p['label'], $p['regex'], $p['score'])) {
                return false;
            }
        }
    }
    $needed = [
        'trackers', 'upload.max_bytes', 'upload.js_gate_re',
        'heuristics.skip_re', 'heuristics.non_ascii_max',
        'heuristics.long_base64.regex', 'heuristics.long_base64.score',
        'heuristics.entropy.min', 'heuristics.entropy.min_bytes', 'heuristics.entropy.score',
        'heuristics.packed.line', 'heuristics.packed.regex', 'heuristics.packed.token', 'heuristics.packed.score',
        'vendor_js.paths', 'vendor_js.names',
        'minified_js.name', 'minified_js.paths', 'minified_js.banner_re', 'minified_js.banner_text_re',
        'minified_js.min_bytes', 'minified_js.avg_line', 'minified_js.ws_ratio', 'minified_js.prefix_re',
        'risk.generic', 'risk.shell', 'risk.curl', 'risk.eval',
        'risk.trust_soft', 'risk.trust_cap', 'risk.trust_reduce',
        'risk.soften.shell', 'risk.soften.curl', 'risk.soften.eval',
    ];
    foreach ($needed as $path) {
        $node = $rules;
        foreach (explode('.', $path) as $key) {
            if (!is_array($node) || !isset($node[$key])) {
                return false;
            }
            $node = $node[$key];
        }
    }
    return true;
}

function boteraser_scan_rules_ensure(): bool {
    if (boteraser_scan_rules()) {
        return true;
    }
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '' || get_transient('bot_eraser_scan_rules_try') !== false) {
        return false;
    }
    set_transient('bot_eraser_scan_rules_try', 1, 5 * MINUTE_IN_SECONDS);
    bot_eraser_list_sync_one('scanner', $api_key);
    if (boteraser_scan_rules(true)) {
        return true;
    }
    error_log('Boteraser scanner: deep-scan rules are not available yet');
    return false;
}

function boteraser_scan_rules_message(): string {
    return __('Deep scan rules have not been received from the Boteraser server yet. Try again in a few minutes, or turn off the deep code scan to run the basic scan.', 'bot-eraser');
}
