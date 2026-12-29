<?php


if (!defined('ABSPATH')) exit;

if (!defined('BOTERASER_INTEGRITY_BATCH')) {
    define('BOTERASER_INTEGRITY_BATCH', 25);
}

if (!defined('BOTERASER_ZIP_CACHE_TTL')) {
    define('BOTERASER_ZIP_CACHE_TTL', DAY_IN_SECONDS);
}

function boteraser_integrity_cache_dir() {
    $upload = wp_upload_dir();
    $dir = trailingslashit($upload['basedir']) . 'boteraser/scan/integrity-cache';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
        @file_put_contents($dir . '/.htaccess', "Order allow,deny\nDeny from all\n");
        @file_put_contents($dir . '/index.php', "<?php // silence\n");
    }
    return $dir;
}

function boteraser_integrity_plugin_meta($plugin_dir) {
    if (!is_dir($plugin_dir)) return null;
    $slug = basename($plugin_dir);

    $candidates = array($plugin_dir . '/' . $slug . '.php');
    $iter = @scandir($plugin_dir);
    if (is_array($iter)) {
        foreach ($iter as $entry) {
            if (substr($entry, -4) === '.php') {
                $candidates[] = $plugin_dir . '/' . $entry;
            }
        }
    }

    foreach (array_unique($candidates) as $file) {
        if (!is_file($file)) continue;
        $head = @file_get_contents($file, false, null, 0, 8192);
        if ($head === false) continue;
        if (!preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $head)) continue;

        $version = '';
        if (preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $head, $m)) {
            $version = trim($m[1]);
        }
        return array(
            'slug'    => $slug,
            'version' => $version,
            'file'    => $file,
        );
    }
    return null;
}

function boteraser_integrity_theme_meta($theme_dir) {
    $style = $theme_dir . '/style.css';
    if (!is_file($style)) return null;
    $head = @file_get_contents($style, false, null, 0, 8192);
    if ($head === false) return null;

    $slug = basename($theme_dir);
    $version = '';
    if (preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $head, $m)) {
        $version = trim($m[1]);
    }
    if (!preg_match('/^[ \t\/*#@]*Theme Name:\s*(.+)$/mi', $head)) {
        return null;
    }
    return array(
        'slug'    => $slug,
        'version' => $version,
    );
}

function boteraser_integrity_plugin_info($slug, $version = '') {
    $cache_key = 'boteraser_plugin_info_' . md5($slug . '|' . $version);
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        return $cached === 'NOT_FOUND' ? null : $cached;
    }

    $url = 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&slug=' . rawurlencode($slug);
    $response = wp_remote_get($url, array('timeout' => 15));

    if (is_wp_error($response)) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $code = wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['download_link']) || empty($data['version'])) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $api_version   = $data['version'];
    $target_version = ($version !== '' && $version !== $api_version) ? $version : $api_version;

    if ($target_version === $api_version) {
        $download_link = $data['download_link'];
    } else {

        $download_link = 'https://downloads.wordpress.org/plugin/'
            . rawurlencode($slug) . '.' . rawurlencode($target_version) . '.zip';
    }

    $info = array(
        'slug'          => $slug,
        'version'       => $target_version,
        'download_link' => $download_link,
    );
    set_transient($cache_key, $info, BOTERASER_ZIP_CACHE_TTL);
    return $info;
}

function boteraser_integrity_theme_info($slug, $version = '') {
    $cache_key = 'boteraser_theme_info_' . md5($slug . '|' . $version);
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        return $cached === 'NOT_FOUND' ? null : $cached;
    }

    $url = 'https://api.wordpress.org/themes/info/1.2/?action=theme_information&slug=' . rawurlencode($slug);
    $response = wp_remote_get($url, array('timeout' => 15));

    if (is_wp_error($response)) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $code = wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['download_link']) || empty($data['version'])) {
        set_transient($cache_key, 'NOT_FOUND', HOUR_IN_SECONDS);
        return null;
    }

    $api_version    = $data['version'];
    $target_version = ($version !== '' && $version !== $api_version) ? $version : $api_version;

    if ($target_version === $api_version) {
        $download_link = $data['download_link'];
    } else {
        $download_link = 'https://downloads.wordpress.org/theme/'
            . rawurlencode($slug) . '.' . rawurlencode($target_version) . '.zip';
    }

    $info = array(
        'slug'          => $slug,
        'version'       => $target_version,
        'download_link' => $download_link,
    );
    set_transient($cache_key, $info, BOTERASER_ZIP_CACHE_TTL);
    return $info;
}

function boteraser_integrity_build_hashmap($info, $kind  ) {
    $cache_dir = boteraser_integrity_cache_dir();
    $cache_file = $cache_dir . '/' . $kind . '-' . $info['slug'] . '-' . md5($info['version']) . '.json';

    if (file_exists($cache_file)) {
        $cached = @file_get_contents($cache_file);
        if ($cached !== false) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded)) return $decoded;
        }
    }

    $tmp_zip = $cache_dir . '/tmp-' . $info['slug'] . '-' . wp_generate_password(8, false) . '.zip';
    $response = wp_remote_get($info['download_link'], array(
        'timeout'  => 30,
        'stream'   => true,
        'filename' => $tmp_zip,
    ));

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        @unlink($tmp_zip);
        return null;
    }

    if (!file_exists($tmp_zip) || filesize($tmp_zip) < 100) {
        @unlink($tmp_zip);
        return null;
    }

    if (!class_exists('ZipArchive')) {
        @unlink($tmp_zip);
        return null;
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp_zip) !== true) {
        @unlink($tmp_zip);
        return null;
    }

    $hashmap = array();
    $slug = $info['slug'];
    $prefix = $slug . '/';
    $prefix_len = strlen($prefix);

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!$stat) continue;
        $name = $stat['name'];

        if (substr($name, -1) === '/') continue;

        if (strpos($name, $prefix) === 0) {
            $rel = substr($name, $prefix_len);
        } else {
            $rel = $name;
        }

        if ($rel === '' || strpos($rel, '..') !== false) continue;

        $contents = $zip->getFromIndex($i);
        if ($contents === false) continue;
        $hashmap[$rel] = md5($contents);
    }

    $zip->close();
    @unlink($tmp_zip);

    @file_put_contents($cache_file, wp_json_encode($hashmap));
    return $hashmap;
}

function boteraser_is_verified_package_file($rel_file) {
    static $hashmaps = array();

    if (!preg_match('#^wp-content/(plugins|themes)/([^/]+)/(.+)$#', $rel_file, $m)) {
        return false;
    }
    list(, $dir, $slug, $rel_in_pkg) = $m;
    $kind = $dir === 'plugins' ? 'plugin' : 'theme';
    $key  = $kind . '/' . $slug;

    if (!array_key_exists($key, $hashmaps)) {
        $hashmaps[$key] = null;
        $meta = $kind === 'plugin'
            ? boteraser_integrity_plugin_meta(WP_PLUGIN_DIR . '/' . $slug)
            : boteraser_integrity_theme_meta(WP_CONTENT_DIR . '/themes/' . $slug);
        if ($meta && $meta['version'] !== '') {
            $cache_file = boteraser_integrity_cache_dir() . '/' . $kind . '-' . $slug . '-' . md5($meta['version']) . '.json';
            $cached = is_file($cache_file) ? @file_get_contents($cache_file) : false;
            $decoded = $cached !== false ? json_decode($cached, true) : null;
            if (is_array($decoded)) {
                $hashmaps[$key] = $decoded;
            }
        }
    }

    if (empty($hashmaps[$key][$rel_in_pkg])) {
        return false;
    }

    $full_path = ABSPATH . $rel_file;
    return is_file($full_path) && md5_file($full_path) === $hashmaps[$key][$rel_in_pkg];
}

function boteraser_integrity_known_malware_basenames() {
    return array(

        'wso.php', 'wso2.php', 'wso25.php', 'wsoyanz.php',
        'c99.php', 'c100.php', 'c999.php',
        'r57.php', 'r58.php',
        'b374k.php', 'b374k-3.2.3.php',
        'gel4y.php', 'gel4y_mini.php',
        'mini-shell.php', 'p0wny.php', 'p0wny-shell.php',
        'phpspy.php',
        'wp-conflg.php', 'wp-includ3s.php', 'wp-confg.php',
        'wp-load1.php', 'wp-cron1.php',
        'alfa.php', 'alfashell.php', 'alfa-shell.php',
        'foxshell.php',
        'indoxploit.php',
    );
}

function boteraser_integrity_filename_is_suspicious($basename) {

    if (preg_match('/\.php\.(jpg|jpeg|png|gif|ico|svg|txt|bak|suspected|hide|hidden)$/i', $basename)) {
        return 'Double extension (PHP disguised as another type)';
    }

    if (preg_match('/^[a-f0-9]{16,64}\.php$/i', $basename)) {
        return 'Hex-encoded PHP filename';
    }

    return null;
}

function boteraser_integrity_check_filename($rel_path) {
    $basename = strtolower(basename($rel_path));
    $blacklist = array_flip(array_map('strtolower', boteraser_integrity_known_malware_basenames()));

    if (isset($blacklist[$basename])) {
        return array(
            'type'  => 'malware_filename',
            'label' => 'Known malware filename: ' . $basename,
            'score' => 95,
            'details' => $rel_path,
        );
    }

    $reason = boteraser_integrity_filename_is_suspicious(basename($rel_path));
    if ($reason !== null) {
        return array(
            'type'  => 'suspicious_filename',
            'label' => $reason,
            'score' => 80,
            'details' => $rel_path,
        );
    }

    return null;
}

function boteraser_integrity_enumerate_plugins() {
    $plugins_root = WP_PLUGIN_DIR;
    if (!is_dir($plugins_root)) return array();

    $records = array();
    $dh = @opendir($plugins_root);
    if (!$dh) return $records;

    while (($entry = readdir($dh)) !== false) {
        if ($entry === '.' || $entry === '..') continue;
        $full = $plugins_root . '/' . $entry;
        if (!is_dir($full)) continue;

        $meta = boteraser_integrity_plugin_meta($full);
        if (!$meta) continue;

        $records[] = array(
            'slug'    => $meta['slug'],
            'version' => $meta['version'],
            'abs'     => $full,
            'rel'     => 'wp-content/plugins/' . $meta['slug'],
        );
    }
    closedir($dh);
    return $records;
}

function boteraser_integrity_enumerate_themes() {
    $themes_root = WP_CONTENT_DIR . '/themes';
    if (!is_dir($themes_root)) return array();

    $records = array();
    $dh = @opendir($themes_root);
    if (!$dh) return $records;

    while (($entry = readdir($dh)) !== false) {
        if ($entry === '.' || $entry === '..') continue;
        $full = $themes_root . '/' . $entry;
        if (!is_dir($full)) continue;

        $meta = boteraser_integrity_theme_meta($full);
        if (!$meta) continue;

        $records[] = array(
            'slug'    => $meta['slug'],
            'version' => $meta['version'],
            'abs'     => $full,
            'rel'     => 'wp-content/themes/' . $meta['slug'],
        );
    }
    closedir($dh);
    return $records;
}

function boteraser_integrity_is_runtime_generated($rel_in_pkg, $slug) {

    $p = str_replace('\\', '/', $rel_in_pkg);

    static $runtime_dirs = null;
    if ($runtime_dirs === null) {
        $runtime_dirs = array_flip(array(
            'css', 'fonts', 'uploads',
            'cache', 'caches', 'tmp', 'temp',
            'logs', 'log',
            'generated', 'generate',
            'data', 'gtg',
        ));
    }
    $top_dir = strtolower(strtok($p, '/'));
    if (isset($runtime_dirs[$top_dir])) {
        return true;
    }

    if (preg_match('#(?:^|/)autoload_real\.php$#i', $p)) {
        return true;
    }

    return false;
}

function boteraser_integrity_verify_package($record, $kind) {
    $local_version = $record['version'] ?? '';
    $info = ($kind === 'plugin')
        ? boteraser_integrity_plugin_info($record['slug'], $local_version)
        : boteraser_integrity_theme_info($record['slug'], $local_version);

    if (!$info) {

        return array('status' => 'unverified', 'findings' => array());
    }

    $hashmap = boteraser_integrity_build_hashmap($info, $kind);
    if ($hashmap === null) {
        return array('status' => 'unverified', 'findings' => array());
    }

    $findings = array();

    $stack = array($record['abs']);
    $base_len = strlen($record['abs']) + 1;

    $skip_subdirs = array(
        'vendor', 'node_modules',
        'dist', 'build', '_build',
        '.next', '.nuxt', '.parcel-cache',
        'cache', '.cache', 'tmp', '.tmp',
    );
    $skip_lookup = array_flip($skip_subdirs);

    $theme_user_editable_ext = array('css', 'json', 'pot', 'po', 'mo', 'txt', 'md');

    while ($stack) {
        $dir = array_pop($stack);
        $dh = @opendir($dir);
        if (!$dh) continue;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                if (isset($skip_lookup[strtolower($entry)])) continue;
                $stack[] = $full;
                continue;
            }
            if (!is_file($full)) continue;

            $rel_in_pkg = substr($full, $base_len);
            $rel_full   = $record['rel'] . '/' . $rel_in_pkg;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));

            if (!in_array($ext, array('php', 'js', 'css', 'html', 'htm'), true)) {
                continue;
            }

            if ($kind === 'theme' && in_array($ext, $theme_user_editable_ext, true)) {
                continue;
            }

            $expected = $hashmap[$rel_in_pkg] ?? null;
            $actual   = md5_file($full);

            if ($expected === null) {

                if (boteraser_integrity_is_runtime_generated($rel_in_pkg, $record['slug'])) {
                    continue;
                }

                $is_php = in_array($ext, array('php', 'phtml', 'phar'), true);
                $findings[] = array(
                    'file'     => $rel_full,
                    'findings' => array(array(
                        'type'    => 'unknown_file',
                        'label'   => $is_php
                            ? 'PHP file not present in upstream ' . $kind . ' (' . $record['slug'] . ' v' . $info['version'] . ')'
                            : 'Extra asset not present in upstream ' . $kind,
                        'score'   => $is_php ? 80 : 20,
                        'details' => 'Local file has no upstream counterpart',
                    )),
                    'ext'  => $ext,
                    'size' => filesize($full),
                );
                continue;
            }

            if ($actual !== $expected) {
                $is_executable = in_array($ext, array('php'), true);
                $findings[] = array(
                    'file'      => $rel_full,
                    'findings'  => array(array(
                        'type'    => 'modified_file',
                        'label'   => $is_executable
                            ? 'Modified file (does not match upstream)'
                            : 'Modified asset (does not match upstream)',
                        'score'   => $is_executable ? 85 : 25,
                        'details' => "Expected hash: {$expected}, actual: {$actual}",
                    )),
                    'ext'       => $ext,
                    'size'      => filesize($full),
                    'restorable' => true,
                );
            }
        }
        closedir($dh);
    }

    return array('status' => 'verified', 'findings' => $findings);
}

function boteraser_integrity_is_silence_stub($full_path) {
    $body = @file_get_contents($full_path, false, null, 0, 512);
    if ($body === false) return false;

    $stripped = preg_replace('/^\s*<\?php\b/i', '', $body, 1);
    if ($stripped === null) return false;

    $stripped = preg_replace('/\/\*[\s\S]*?\*\//', '', $stripped);
    $stripped = preg_replace('/(\/\/|#)[^\r\n]*/', '', $stripped);
    $stripped = trim($stripped);

    if ($stripped === '' || $stripped === '?' . '>') return true;

    if (preg_match('/\b(?:eval|assert|base64_decode|gzinflate|gzuncompress|str_rot13|create_function|shell_exec|system|exec|passthru|popen|proc_open|include|include_once|require|require_once|file_get_contents|file_put_contents|fopen|curl_exec|preg_replace_callback)\b/i', $stripped)) {
        return false;
    }

    if (preg_match('/\$_(?:GET|POST|REQUEST|COOKIE|FILES)\b/', $stripped)) {
        return false;
    }
    if (preg_match('/\b(?:function|class|trait|interface)\s+[A-Za-z_]/', $stripped)) {
        return false;
    }

    $allowed_pattern = '/^(?:'
        . 'header\s*\([^)]*\)\s*;?'
        . '|status_header\s*\(\s*\d+\s*\)\s*;?'
        . '|http_response_code\s*\(\s*\d+\s*\)\s*;?'
        . '|exit\s*\(?[^()]*\)?\s*;?'
        . '|die\s*\(?[^()]*\)?\s*;?'
        . '|return\s*[^;]*;?'
        . '|echo\s+[\'"][^\'"]*[\'"]\s*;?'
        . '|defined\s*\(\s*[\'"]ABSPATH[\'"]\s*\)\s*(?:\|\|\s*(?:exit|die)\s*\(?[^()]*\)?\s*;?|or\s+(?:exit|die)\s*\(?[^()]*\)?\s*;?)?'
        . '|if\s*\(\s*!\s*defined\s*\(\s*[\'"]ABSPATH[\'"]\s*\)\s*\)\s*(?:exit|die)\s*\(?[^()]*\)?\s*;?'
        . '|\$_SERVER\s*\[[^\]]*\]\s*;?'
        . '|[;\s]|\?' . '>'
        . ')*$/i';

    return (bool) preg_match($allowed_pattern, $stripped);
}

function boteraser_integrity_scan_uploads_htaccess() {
    $upload = wp_upload_dir();
    $base = $upload['basedir'];
    if (!is_dir($base)) return array();

    $findings = array();
    $htaccess_path = $base . '/.htaccess';
    if (is_file($htaccess_path)) {
        $size = filesize($htaccess_path);
        if ($size !== false && $size < 65536) {
            $body = @file_get_contents($htaccess_path);
            if ($body !== false) {
                $is_hardening      = (bool) preg_match('/(deny\s+from\s+all|<Files[^>]*\.(?:php|phtml|phar))/i', $body);
                $enables_php       = (bool) preg_match('/(AddHandler|AddType|SetHandler|application\/x-httpd-php)/i', $body);
                $external_redirect = (bool) preg_match('/RewriteRule\s+.*\s+https?:\/\/(?!' . preg_quote($_SERVER['SERVER_NAME'] ?? '', '/') . ')/i', $body);

                if (!$is_hardening && ($enables_php || $external_redirect)) {
                    $findings[] = array(
                        'file'     => str_replace(ABSPATH, '', $htaccess_path),
                        'findings' => array(array(
                            'type'    => 'htaccess_in_uploads',
                            'label'   => '.htaccess in uploads enabling PHP execution or external redirect',
                            'score'   => 95,
                            'details' => $enables_php
                                ? 'Enables PHP execution in uploads folder'
                                : 'Contains rewrite to external domain',
                        )),
                        'ext'  => 'htaccess',
                        'size' => $size,
                    );
                }
            }
        }
    }
    return $findings;
}

function boteraser_integrity_scan_uploads_php() {
    $upload = wp_upload_dir();
    $base = $upload['basedir'];
    if (!is_dir($base)) return array();

    $own_workdir = realpath($base . '/boteraser/scan') ?: '';

    $findings = array();
    $stack = array($base);

    $max_entries = 50000;
    $seen = 0;

    while ($stack && $seen < $max_entries) {
        $dir = array_pop($stack);
        $real_dir = realpath($dir) ?: $dir;
        if ($own_workdir && strpos($real_dir, $own_workdir) === 0) continue;

        $dh = @opendir($dir);
        if (!$dh) continue;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $dir . '/' . $entry;
            $seen++;
            if (is_dir($full)) {
                $stack[] = $full;
                continue;
            }
            if (!is_file($full)) continue;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if ($ext !== 'php' && $ext !== 'phtml' && $ext !== 'phar') continue;

            $size = filesize($full);
            if ($size !== false && $size < 512 && boteraser_integrity_is_silence_stub($full)) {
                continue;
            }

            $rel = str_replace(ABSPATH, '', $full);

            if (function_exists('boteraser_is_known_plugin_uploads_dir')
                && boteraser_is_known_plugin_uploads_dir($rel)) {
                continue;
            }

            $findings[] = array(
                'file'     => $rel,
                'findings' => array(array(
                    'type'    => 'php_in_uploads',
                    'label'   => 'PHP file in uploads folder',
                    'score'   => 95,
                    'details' => 'Uploads is for media — executable code here is almost always malware',
                )),
                'ext'  => $ext,
                'size' => $size ?: 0,
            );
        }
        closedir($dh);
    }
    return $findings;
}
