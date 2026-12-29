<?php


if (!defined('ABSPATH')) exit;

function boteraser_get_core_checksums() {
    global $wp_version;

    $locale = get_locale();
    $cache_key = 'boteraser_core_checksums_' . md5($wp_version . '|' . $locale);
    $cached = get_transient($cache_key);

    if (is_array($cached)) {
        return $cached;
    }

    $api_url  = "https://api.wordpress.org/core/checksums/1.0/?version={$wp_version}&locale={$locale}";
    $response = wp_remote_get($api_url, array('timeout' => 15));

    if (is_wp_error($response)) {
        return array();
    }

    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    $checksums = is_array($data['checksums'] ?? null) ? $data['checksums'] : array();

    if (!empty($checksums)) {
        set_transient($cache_key, $checksums, 12 * HOUR_IN_SECONDS);
    }

    return $checksums;
}

function boteraser_is_verified_core_file($rel_file) {
    if (strpos($rel_file, 'wp-admin/') !== 0 && strpos($rel_file, 'wp-includes/') !== 0) {
        return false;
    }

    $checksums = boteraser_get_core_checksums();
    if (empty($checksums[$rel_file])) {
        return false;
    }

    $full_path = ABSPATH . $rel_file;
    return file_exists($full_path) && md5_file($full_path) === $checksums[$rel_file];
}

function boteraser_is_core_path($rel_file) {
    return strpos($rel_file, 'wp-admin/') === 0
        || strpos($rel_file, 'wp-includes/') === 0;
}

function boteraser_is_known_vendor_js($rel_file) {
    $rel_file = strtolower($rel_file);

    if (substr($rel_file, -3) !== '.js') {
        return false;
    }

    foreach ((array) boteraser_scan_rule('vendor_js.paths') as $fragment) {
        if (strpos($rel_file, $fragment) !== false) {
            return true;
        }
    }

    $basename = basename($rel_file);
    foreach ((array) boteraser_scan_rule('vendor_js.names') as $pat) {
        if (strpos($basename, $pat) !== false) {
            return true;
        }
    }

    return false;
}

function boteraser_is_minified_js($rel_file, $content = null) {
    $rel_file = strtolower($rel_file);

    if (substr($rel_file, -3) !== '.js') {
        return false;
    }

    $min = boteraser_scan_rule('minified_js');
    if (!$min) {
        return false;
    }

    if (strpos($rel_file, $min['name']) !== false) {
        return true;
    }

    foreach ($min['paths'] as $fragment) {
        if (strpos($rel_file, $fragment) !== false) {
            return true;
        }
    }

    if ($content !== null
        && preg_match($min['banner_re'], $content, $m)
        && preg_match($min['banner_text_re'], $m[1])) {
        return true;
    }

    if ($content !== null && strlen($content) > $min['min_bytes']) {
        $len = strlen($content);

        $line_count = substr_count($content, "\n") + 1;
        $avg_line = $len / max(1, $line_count);
        if ($avg_line > $min['avg_line']) {
            return true;
        }

        $sample = substr($content, 0, 65536);
        $ws = preg_match_all('/\s/', $sample);
        if ($ws !== false && strlen($sample) > $min['min_bytes']) {
            $ratio = $ws / strlen($sample);
            if ($ratio < $min['ws_ratio']) {
                return true;
            }
        }

        $prefix = substr($content, 0, 4096);
        if (preg_match($min['prefix_re'], $prefix)) {
            return true;
        }
    }

    return false;
}

function boteraser_is_self_plugin_path($rel_file) {
    return strpos($rel_file, 'wp-content/plugins/boteraser/') !== false
        || strpos($rel_file, 'wp-content/uploads/boteraser/') !== false;
}

function boteraser_is_known_plugin_uploads_dir($rel_file) {
    if (strpos($rel_file, 'wp-content/uploads/') !== 0) {
        return false;
    }

    $upload_rel = substr($rel_file, strlen('wp-content/uploads/'));
    $slash = strpos($upload_rel, '/');
    $first_dir = ($slash !== false) ? substr($upload_rel, 0, $slash) : '';

    if ($first_dir === '') return false;

    if (preg_match('/^\d{4}$/', $first_dir)) return false;

    static $plugin_slugs = null;
    if ($plugin_slugs === null) {
        $plugin_slugs = array();
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = get_plugins();
        foreach ($all as $plugin_file => $data) {
            $slug = dirname($plugin_file);
            if ($slug !== '' && $slug !== '.') {
                $plugin_slugs[$slug] = true;
            }
        }

        $theme = wp_get_theme();
        if ($theme->exists()) {
            $plugin_slugs[$theme->get_stylesheet()] = true;
        }
    }

    if (isset($plugin_slugs[$first_dir])) {
        return $first_dir;
    }

    return false;
}

if (!defined('BOTERASER_LARGE_FILE_THRESHOLD')) {
    define('BOTERASER_LARGE_FILE_THRESHOLD', 1024 * 1024);
}

if (!defined('BOTERASER_CHUNK_BYTES')) {
    define('BOTERASER_CHUNK_BYTES', 262144);
}

if (!defined('BOTERASER_CHUNK_OVERLAP')) {
    define('BOTERASER_CHUNK_OVERLAP', 1024);
}

if (!defined('BOTERASER_MAX_SCAN_BYTES')) {
    define('BOTERASER_MAX_SCAN_BYTES', 20 * 1024 * 1024);
}

function boteraser_read_file_chunks($file) {
    $fp = @fopen($file, 'rb');
    if (!$fp) {
        return null;
    }

    $chunks       = array();
    $tail         = '';
    $bytes_read   = 0;
    $chunk_size   = BOTERASER_CHUNK_BYTES;
    $overlap_size = BOTERASER_CHUNK_OVERLAP;
    $max_bytes    = BOTERASER_MAX_SCAN_BYTES;

    while (!feof($fp) && $bytes_read < $max_bytes) {
        $remaining = $max_bytes - $bytes_read;
        $read_size = min($chunk_size, $remaining);
        $buf = fread($fp, $read_size);
        if ($buf === false || $buf === '') {
            break;
        }
        $bytes_read += strlen($buf);

        $chunks[] = $tail . $buf;

        $tail = (strlen($buf) >= $overlap_size)
            ? substr($buf, -$overlap_size)
            : $buf;
    }

    fclose($fp);
    return $chunks;
}

function boteraser_check_core_integrity() {
    $findings = array();
    $checksums = boteraser_get_core_checksums();

    if (empty($checksums)) {
        return array();
    }

    foreach ($checksums as $rel_file => $expected_hash) {
        $full_path = ABSPATH . $rel_file;

        if (!file_exists($full_path)) {

            $findings[] = array(
                'file'     => $rel_file,
                'findings' => array(array(
                    'type'    => 'core_missing',
                    'label'   => 'Missing WordPress core file',
                    'score'   => 70,
                    'details' => $rel_file,
                )),
                'ext'  => pathinfo($rel_file, PATHINFO_EXTENSION),
                'size' => 0,
            );
            continue;
        }

        $actual_hash = md5_file($full_path);

        if ($actual_hash !== $expected_hash) {
            $findings[] = array(
                'file'     => $rel_file,
                'findings' => array(array(
                    'type'    => 'core_modified',
                    'label'   => 'Modified WordPress core file',
                    'score'   => 85,
                    'details' => "Očekivani hash: {$expected_hash}, stvarni: {$actual_hash}",
                )),
                'ext'  => pathinfo($rel_file, PATHINFO_EXTENSION),
                'size' => filesize($full_path),
            );
        }
    }

    return $findings;
}

function boteraser_check_recently_modified() {
    $findings  = array();
    $threshold = time() - (7 * DAY_IN_SECONDS);

    $baseline = get_option('boteraser_file_baseline', array());
    if (empty($baseline)) {
        return array();
    }

    foreach ($baseline as $rel_path => $saved_hash) {
        $full_path = ABSPATH . $rel_path;

        if (!file_exists($full_path)) {
            $findings[] = array(
                'file'     => $rel_path,
                'findings' => array(array(
                    'type'    => 'file_deleted',
                    'label'   => 'File deleted since last baseline',
                    'score'   => 50,
                    'details' => $rel_path,
                )),
                'ext'  => pathinfo($rel_path, PATHINFO_EXTENSION),
                'size' => 0,
            );
            continue;
        }

        $current_hash = md5_file($full_path);
        if ($current_hash !== $saved_hash) {
            $mtime = filemtime($full_path);
            $findings[] = array(
                'file'     => $rel_path,
                'findings' => array(array(
                    'type'    => 'file_modified',
                    'label'   => 'File modified since last baseline',
                    'score'   => 45,
                    'details' => 'Modified: ' . date('d.m.Y H:i', $mtime),
                )),
                'ext'  => pathinfo($rel_path, PATHINFO_EXTENSION),
                'size' => filesize($full_path),
            );
        }
    }

    return $findings;
}

function boteraser_auto_reset_baseline_after_upgrade($upgrader, $hook_extra) {
    if (empty($hook_extra['action']) || $hook_extra['action'] !== 'update') {
        return;
    }
    if (empty($hook_extra['type']) || $hook_extra['type'] !== 'core') {
        return;
    }
    boteraser_save_baseline();
}
add_action('upgrader_process_complete', 'boteraser_auto_reset_baseline_after_upgrade', 10, 2);

function boteraser_save_baseline() {
    $dirs = array(
        ABSPATH . 'wp-admin',
        ABSPATH . WPINC,
    );

    $baseline = array();

    foreach ($dirs as $dir) {
        if (!is_dir($dir)) continue;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            if ($file->getExtension() !== 'php') continue;
            $rel = str_replace(ABSPATH, '', $file->getRealPath());
            $baseline[$rel] = md5_file($file->getRealPath());
        }
    }

    update_option('boteraser_file_baseline', $baseline);
    update_option('boteraser_baseline_time', time());

    return count($baseline);
}
