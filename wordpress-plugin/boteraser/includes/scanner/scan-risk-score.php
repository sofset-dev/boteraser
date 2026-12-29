<?php


if (!defined('ABSPATH')) exit;

function boteraser_generic_indicator_types() {
    return (array) boteraser_scan_rule('risk.generic');
}

function boteraser_shell_exec_pattern_types() {
    return (array) boteraser_scan_rule('risk.shell');
}

function boteraser_findings_are_shell_exec_only($finding) {
    $shell_types = boteraser_shell_exec_pattern_types();
    if (empty($finding['findings'])) {
        return false;
    }
    foreach ($finding['findings'] as $item) {
        if (!in_array($item['type'] ?? '', $shell_types, true)) {
            return false;
        }
    }
    return true;
}

function boteraser_findings_are_curl_remote_only($finding) {
    if (empty($finding['findings'])) {
        return false;
    }
    foreach ($finding['findings'] as $item) {
        if (!in_array($item['type'] ?? '', (array) boteraser_scan_rule('risk.curl'), true)) {
            return false;
        }
    }
    return true;
}

function boteraser_findings_are_eval_only($finding) {
    if (empty($finding['findings'])) {
        return false;
    }
    foreach ($finding['findings'] as $item) {
        $type = $item['type'] ?? '';
        if (!in_array($type, (array) boteraser_scan_rule('risk.eval'), true)) {
            return false;
        }
    }
    return true;
}

function boteraser_is_plugin_or_theme_path($rel_file) {
    return strpos($rel_file, 'wp-content/plugins/') === 0
        || strpos($rel_file, 'wp-content/themes/') === 0;
}

function boteraser_findings_are_generic_only($finding) {
    $generic_types = boteraser_generic_indicator_types();
    if (empty($finding['findings'])) {
        return false;
    }
    foreach ($finding['findings'] as $item) {
        if (!in_array($item['type'] ?? '', $generic_types, true)) {
            return false;
        }
    }
    return true;
}

function boteraser_is_benign_uploads_placeholder($finding) {
    $rel_file = str_replace('\\', '/', $finding['file'] ?? '');
    if ($rel_file === '' || basename($rel_file) !== 'index.php') {
        return false;
    }

    if (strpos($rel_file, 'wp-content/uploads/boteraser/scan/') === 0) {
        return true;
    }

    $full_path = ABSPATH . ltrim($rel_file, '/');
    if (!file_exists($full_path)) {
        return false;
    }

    return function_exists('boteraser_integrity_is_silence_stub')
        && boteraser_integrity_is_silence_stub($full_path);
}

function boteraser_trust_factor($finding) {
    $rel_file = $finding['file'] ?? '';

    if (function_exists('boteraser_is_verified_core_file')
        && boteraser_is_verified_core_file($rel_file)) {
        return 1.0;
    }

    if (function_exists('boteraser_is_verified_package_file')
        && boteraser_is_verified_package_file($rel_file)) {
        return 1.0;
    }

    $is_core_path = function_exists('boteraser_is_core_path')
        && boteraser_is_core_path($rel_file);

    $is_vendor_js = function_exists('boteraser_is_known_vendor_js')
        && boteraser_is_known_vendor_js($rel_file);

    $is_minified_js = function_exists('boteraser_is_minified_js')
        && boteraser_is_minified_js($rel_file);

    if ($is_core_path || $is_vendor_js || $is_minified_js) {
        return (float) boteraser_scan_rule('risk.trust_soft');
    }

    return 0.0;
}

function boteraser_calculate_risk($finding) {
    $base_score = 0;
    $location_multiplier = 1.0;

    foreach ($finding['findings'] as $f) {
        $base_score += $f['score'] ?? 30;
    }

    if (count($finding['findings']) > 1) {
        $base_score = $base_score / count($finding['findings']);

        $base_score += 10 * (count($finding['findings']) - 1);
    }

    $file = $finding['file'];
    $upload_dir = wp_upload_dir();
    $upload_rel = str_replace(ABSPATH, '', $upload_dir['basedir']);

    if (strpos($file, $upload_rel) !== false) {
        $location_multiplier = 1.4;
    } elseif (strpos($file, 'wp-content/themes') !== false) {
        $location_multiplier = 1.1;
    } elseif (strpos($file, 'wp-content/plugins') !== false) {
        $location_multiplier = 1.0;
    } elseif (strpos($file, 'wp-admin') !== false || strpos($file, 'wp-includes') !== false) {
        $location_multiplier = 1.3;
    } elseif ($finding['ext'] === 'db') {
        $location_multiplier = 1.2;
    } elseif ($finding['ext'] === 'cron') {
        $location_multiplier = 1.3;
    }

    $final_score = min(100, round($base_score * $location_multiplier));

    $trust  = boteraser_trust_factor($finding);
    $generic_only = boteraser_findings_are_generic_only($finding);

    if ($trust >= 1.0) {

        if ($generic_only) {
            $final_score = min($final_score, boteraser_scan_rule('risk.trust_cap'));
        }
    } elseif ($trust > 0.0 && $generic_only) {

        $final_score = (int) round($final_score * (1 - $trust * boteraser_scan_rule('risk.trust_reduce')));
        $final_score = max(0, $final_score);
    }

    if (boteraser_is_plugin_or_theme_path($finding['file'] ?? '')
        && boteraser_findings_are_shell_exec_only($finding)) {
        $final_score = (int) round($final_score * boteraser_scan_rule('risk.soften.shell'));
        $final_score = max(0, $final_score);
    }

    if (boteraser_is_plugin_or_theme_path($finding['file'] ?? '')
        && boteraser_findings_are_curl_remote_only($finding)) {
        $final_score = (int) round($final_score * boteraser_scan_rule('risk.soften.curl'));
        $final_score = max(0, $final_score);
    }

    if (boteraser_is_plugin_or_theme_path($finding['file'] ?? '')
        && boteraser_findings_are_eval_only($finding)) {
        $final_score = (int) round($final_score * boteraser_scan_rule('risk.soften.eval'));
        $final_score = max(0, $final_score);
    }

    if ($final_score >= 71) {
        $severity = 'HIGH';
    } elseif ($final_score >= 31) {
        $severity = 'MEDIUM';
    } else {
        $severity = 'LOW';
    }

    return array_merge($finding, array(
        'score'    => $final_score,
        'severity' => $severity,
    ));
}
