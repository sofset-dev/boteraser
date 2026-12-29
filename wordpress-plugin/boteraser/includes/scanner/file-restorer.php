<?php


if (!defined('ABSPATH')) exit;

function boteraser_restorer_resolve_source($rel_path) {
    $rel_path = ltrim($rel_path, '/');

    $core_prefixes = array('wp-includes/', 'wp-admin/');
    $is_core_root  = !preg_match('#^wp-content/#', $rel_path) && !strpos($rel_path, '/');

    foreach ($core_prefixes as $pfx) {
        if (strpos($rel_path, $pfx) === 0) {
            return array(
                'type'       => 'core',
                'slug'       => '',
                'rel_in_pkg' => $rel_path,
                'wp_version' => get_bloginfo('version'),
            );
        }
    }

    if ($is_core_root && substr($rel_path, -4) === '.php') {
        return array(
            'type'       => 'core',
            'slug'       => '',
            'rel_in_pkg' => $rel_path,
            'wp_version' => get_bloginfo('version'),
        );
    }

    if (preg_match('#^wp-content/plugins/([^/]+)/(.+)$#', $rel_path, $m)) {
        return array(
            'type'       => 'plugin',
            'slug'       => $m[1],
            'rel_in_pkg' => $m[2],
            'wp_version' => '',
        );
    }

    if (preg_match('#^wp-content/themes/([^/]+)/(.+)$#', $rel_path, $m)) {
        return array(
            'type'       => 'theme',
            'slug'       => $m[1],
            'rel_in_pkg' => $m[2],
            'wp_version' => '',
        );
    }

    return null;
}

function boteraser_restorer_fetch_original($source) {
    if ($source['type'] === 'core') {
        return boteraser_restorer_fetch_core_file($source['rel_in_pkg'], $source['wp_version']);
    }

    require_once __DIR__ . '/scan-integrity.php';

    if ($source['type'] === 'plugin') {
        $info = boteraser_integrity_plugin_info($source['slug']);
    } else {
        $info = boteraser_integrity_theme_info($source['slug']);
    }

    if (!$info) {
        return new WP_Error('not_on_wporg',
            sprintf('"%s" is not available on WordPress.org — cannot fetch original.', $source['slug'])
        );
    }

    return boteraser_restorer_fetch_from_zip($info['download_link'], $source['slug'], $source['rel_in_pkg']);
}

function boteraser_restorer_fetch_core_file($rel_path, $wp_version) {

    $checksums_url = 'https://api.wordpress.org/core/checksums/1.0/?version=' . rawurlencode($wp_version) . '&locale=en_US';
    $resp = wp_remote_get($checksums_url, array('timeout' => 15));

    if (is_wp_error($resp)) return $resp;
    if (wp_remote_retrieve_response_code($resp) !== 200) {
        return new WP_Error('api_error', 'WordPress.org checksums API returned non-200.');
    }

    $body = json_decode(wp_remote_retrieve_body($resp), true);
    $checksums = $body['checksums'] ?? null;

    if (!is_array($checksums)) {
        return new WP_Error('parse_error', 'Could not parse WordPress.org checksums response.');
    }

    if (!isset($checksums[$rel_path])) {
        return new WP_Error('not_core_file', sprintf('"%s" is not a known WordPress core file.', $rel_path));
    }

    $zip_url = 'https://downloads.wordpress.org/release/wordpress-' . rawurlencode($wp_version) . '-no-content.zip';
    $content = boteraser_restorer_fetch_from_zip($zip_url, 'wordpress', $rel_path, 'wordpress/');

    if (!is_wp_error($content)) {
        return $content;
    }

    $zip_url_full = 'https://downloads.wordpress.org/release/wordpress-' . rawurlencode($wp_version) . '.zip';
    return boteraser_restorer_fetch_from_zip($zip_url_full, 'wordpress', $rel_path, 'wordpress/');
}

function boteraser_restorer_fetch_from_zip($zip_url, $slug, $rel_in_pkg, $prefix_override = '') {
    if (!class_exists('ZipArchive')) {
        return new WP_Error('no_zip', 'ZipArchive PHP extension is not available.');
    }

    require_once __DIR__ . '/scan-integrity.php';
    $cache_dir = boteraser_integrity_cache_dir();
    $tmp_zip   = $cache_dir . '/restore-' . $slug . '-' . wp_generate_password(8, false) . '.zip';

    $resp = wp_remote_get($zip_url, array(
        'timeout'  => 60,
        'stream'   => true,
        'filename' => $tmp_zip,
    ));

    if (is_wp_error($resp)) {
        @unlink($tmp_zip);
        return $resp;
    }
    if (wp_remote_retrieve_response_code($resp) !== 200) {
        @unlink($tmp_zip);
        return new WP_Error('download_failed', 'Failed to download ZIP from WordPress.org.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp_zip) !== true) {
        @unlink($tmp_zip);
        return new WP_Error('zip_open_failed', 'Could not open downloaded ZIP.');
    }

    $prefix = $prefix_override !== '' ? $prefix_override : ($slug . '/');
    $candidates = array(
        $prefix . $rel_in_pkg,
        $rel_in_pkg,
    );

    $content = false;
    foreach ($candidates as $path_in_zip) {
        $content = $zip->getFromName($path_in_zip);
        if ($content !== false) break;
    }

    $zip->close();
    @unlink($tmp_zip);

    if ($content === false) {
        return new WP_Error('file_not_in_zip',
            sprintf('File "%s" not found inside the downloaded ZIP.', $rel_in_pkg)
        );
    }

    return $content;
}

function boteraser_restorer_backup($full_path, $rel_path) {
    $backup_base = WP_CONTENT_DIR . '/boteraser-backups/' . gmdate('Y-m-d');
    if (!wp_mkdir_p($backup_base)) {
        return new WP_Error('mkdir_failed', 'Could not create backup directory.');
    }

    $htaccess = dirname($backup_base) . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Order allow,deny\nDeny from all\n");
    }
    $index = dirname($backup_base) . '/index.php';
    if (!file_exists($index)) {
        @file_put_contents($index, "<?php // silence\n");
    }

    $safe_name  = str_replace(array('/', '\\', ':'), '_', ltrim($rel_path, '/'));
    $backup_path = $backup_base . '/' . $safe_name . '.' . gmdate('His') . '.bak';

    if (!@copy($full_path, $backup_path)) {
        return new WP_Error('backup_failed', 'Could not write backup file.');
    }

    return $backup_path;
}

function boteraser_restorer_restore($rel_path) {
    $rel_path  = ltrim(sanitize_text_field($rel_path), '/');
    $full_path = ABSPATH . $rel_path;
    $real_path = realpath($full_path);

    if (!$real_path || strpos($real_path, realpath(ABSPATH)) !== 0) {
        return new WP_Error('path_traversal', 'Invalid file path.');
    }

    if (!is_file($real_path)) {
        return new WP_Error('not_found', 'File does not exist: ' . $rel_path);
    }

    $source = boteraser_restorer_resolve_source($rel_path);
    if (!$source) {
        return new WP_Error('unresolvable',
            'Cannot determine source for this file — it may be a custom/premium file not on WordPress.org.'
        );
    }

    $original = boteraser_restorer_fetch_original($source);
    if (is_wp_error($original)) {
        return $original;
    }

    $backup = boteraser_restorer_backup($real_path, $rel_path);
    if (is_wp_error($backup)) {
        return $backup;
    }

    $written = @file_put_contents($real_path, $original);
    if ($written === false) {
        return new WP_Error('write_failed', 'Could not write restored file. Check file permissions.');
    }

    $log_msg = sprintf(
        '[%s] Restored: %s (type=%s, slug=%s) — backup at %s — user=%s',
        gmdate('Y-m-d H:i:s'),
        $rel_path,
        $source['type'],
        $source['slug'] ?: 'core',
        $backup,
        wp_get_current_user()->user_login
    );
    $log_file = WP_CONTENT_DIR . '/boteraser-backups/restore.log';
    @file_put_contents($log_file, $log_msg . PHP_EOL, FILE_APPEND | LOCK_EX);

    return array(
        'backup_path'    => $backup,
        'restored_from'  => $source['type'] === 'core'
            ? 'WordPress core v' . $source['wp_version']
            : 'WordPress.org (' . $source['type'] . ': ' . $source['slug'] . ')',
    );
}

function boteraser_restorer_get_diff_data($rel_path) {
    $rel_path  = ltrim(sanitize_text_field($rel_path), '/');
    $full_path = ABSPATH . $rel_path;
    $real_path = realpath($full_path);

    if (!$real_path || strpos($real_path, realpath(ABSPATH)) !== 0) {
        return new WP_Error('path_traversal', 'Invalid file path.');
    }

    if (!is_file($real_path)) {
        return new WP_Error('not_found', 'File does not exist.');
    }

    $source = boteraser_restorer_resolve_source($rel_path);
    if (!$source) {
        return new WP_Error('unresolvable', 'File source cannot be determined.');
    }

    $original = boteraser_restorer_fetch_original($source);
    if (is_wp_error($original)) {
        return $original;
    }

    $current = @file_get_contents($real_path);
    if ($current === false) {
        return new WP_Error('read_failed', 'Cannot read current file.');
    }

    if ($source['type'] === 'core') {
        $source_label = 'WordPress core v' . $source['wp_version'];
    } else {
        $source_label = ucfirst($source['type']) . ': ' . $source['slug'];
    }

    return array(
        'original'     => $original,
        'current'      => $current,
        'source_label' => $source_label,
        'file_name'    => basename($rel_path),
        'rel_path'     => $rel_path,
        'source_type'  => $source['type'],
    );
}
