<?php


if (!defined('ABSPATH')) exit;

define('BOTERASER_SCAN_VERSION', '1.0');
define('BOTERASER_SCAN_CHUNK_SIZE', 50);
define('BOTERASER_SCAN_CORE_CHUNK_SIZE', 200);
define('BOTERASER_SCAN_TRANSIENT', 'boteraser_scan_state');
define('BOTERASER_SCAN_RESULTS', 'boteraser_scan_results');
define('BOTERASER_SCAN_WHITELIST', 'boteraser_scan_whitelist');
define('BOTERASER_SCAN_EXCLUDE_PATHS', 'boteraser_scan_exclude_paths');

function boteraser_scan_is_excluded($rel_file) {
    static $patterns = null;

    if ($patterns === null) {
        $patterns = array();
        $raw = (string) get_option(BOTERASER_SCAN_EXCLUDE_PATHS, '');
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = ltrim(trim($line), '/');
            if ($line !== '') {
                $patterns[] = $line;
            }
        }
    }

    if (!$patterns || $rel_file === '') {
        return false;
    }

    $rel_file = ltrim($rel_file, '/');
    foreach ($patterns as $pattern) {
        if (function_exists('fnmatch') && fnmatch($pattern, $rel_file)) {
            return true;
        }
        if (strpbrk($pattern, '*?') === false
            && strpos($rel_file, rtrim($pattern, '/') . '/') === 0) {
            return true;
        }
    }
    return false;
}

function boteraser_scan_workdir() {
    $upload = wp_upload_dir();
    $dir = trailingslashit($upload['basedir']) . 'boteraser/scan';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
        @file_put_contents($dir . '/.htaccess', "Order allow,deny\nDeny from all\n");
        @file_put_contents($dir . '/index.php', "<?php // silence\n");
    }
    return $dir;
}

function boteraser_scan_queue_path()    { return boteraser_scan_workdir() . '/queue.txt'; }
function boteraser_scan_core_path()     { return boteraser_scan_workdir() . '/core.txt'; }
function boteraser_scan_findings_path() { return boteraser_scan_workdir() . '/findings.jsonl'; }

function boteraser_scan_set_state($state, $ttl = HOUR_IN_SECONDS) {
    set_transient(BOTERASER_SCAN_TRANSIENT, $state, $ttl);
    update_option('boteraser_scan_state_backup', $state, false);
}

function boteraser_scan_reset_workdir() {
    foreach (array(
        boteraser_scan_queue_path(),
        boteraser_scan_core_path(),
        boteraser_scan_findings_path(),
    ) as $f) {
        if (file_exists($f)) @unlink($f);
    }
}

function boteraser_scan_append_finding($finding) {
    $path = boteraser_scan_findings_path();
    @file_put_contents(
        $path,
        wp_json_encode($finding) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function boteraser_scan_load_findings() {
    $path = boteraser_scan_findings_path();
    if (!file_exists($path)) return array();
    $findings = array();
    $fp = @fopen($path, 'r');
    if (!$fp) return array();
    while (($line = fgets($fp)) !== false) {
        $line = trim($line);
        if ($line === '') continue;
        $row = json_decode($line, true);
        if (is_array($row)) {
            $findings[] = $row;
        }
    }
    fclose($fp);
    return $findings;
}

require_once __DIR__ . '/scan-rules.php';
require_once __DIR__ . '/scan-patterns.php';
require_once __DIR__ . '/scan-files.php';
require_once __DIR__ . '/scan-database.php';
require_once __DIR__ . '/scan-cron.php';
require_once __DIR__ . '/scan-risk-score.php';
require_once __DIR__ . '/scan-integrity.php';
require_once __DIR__ . '/scan-malware-api.php';

function boteraser_scan_init($modules = array()) {

    $default_modules = array(
        'core'        => true,
        'plugins'     => true,
        'themes'      => true,
        'filenames'   => true,
        'uploads'     => true,
        'htaccess'    => true,
        'database'    => true,
        'cron'        => true,

        'patterns'    => false,
        'files'       => true,
        'permissions' => true,

        'malware_api' => false,
    );

    $modules = wp_parse_args($modules, $default_modules);

    boteraser_scan_reset_workdir();

    $queue_path = boteraser_scan_queue_path();
    $fp = @fopen($queue_path, 'w');
    $total_files = 0;
    if ($fp) {
        $files = boteraser_collect_files($modules);
        foreach ($files as $f) {
            fwrite($fp, $f . "\n");
            $total_files++;
        }
        fclose($fp);
        unset($files);
    }

    $core_total = 0;
    if (!empty($modules['core'])) {
        $checksums = boteraser_get_core_checksums();
        if (is_array($checksums) && !empty($checksums)) {
            $core_path = boteraser_scan_core_path();
            $cf = @fopen($core_path, 'w');
            if ($cf) {
                foreach ($checksums as $rel_file => $hash) {
                    if (strpos($rel_file, 'wp-admin/') === 0
                        || strpos($rel_file, 'wp-includes/') === 0) {
                        fwrite($cf, $rel_file . "\n");
                        $core_total++;
                    }
                }
                fclose($cf);
            }
        }
    }

    $plugin_records = !empty($modules['plugins'])
        ? boteraser_integrity_enumerate_plugins() : array();
    $theme_records = !empty($modules['themes'])
        ? boteraser_integrity_enumerate_themes() : array();

    $first_phase = 'done';
    if (!empty($modules['files']))         $first_phase = 'files';
    elseif (!empty($modules['core']))      $first_phase = 'core';
    elseif (!empty($modules['plugins']))   $first_phase = 'plugins';
    elseif (!empty($modules['themes']))    $first_phase = 'themes';
    elseif (!empty($modules['filenames'])) $first_phase = 'filenames';
    elseif (!empty($modules['uploads']))   $first_phase = 'uploads';
    elseif (!empty($modules['htaccess']))  $first_phase = 'htaccess';
    elseif (!empty($modules['database']))  $first_phase = 'database';
    elseif (!empty($modules['cron']))      $first_phase = 'cron';
    elseif (!empty($modules['malware_api'])) $first_phase = 'malware_api';

    $state = array(
        'status'           => 'running',
        'modules'          => $modules,
        'total_files'      => $total_files,
        'scanned_files'    => 0,
        'queue_offset'     => 0,
        'core_total'       => $core_total,
        'core_scanned'     => 0,
        'core_offset'      => 0,
        'plugin_records'   => $plugin_records,
        'plugin_index'     => 0,
        'plugins_total'    => count($plugin_records),
        'plugins_scanned'  => 0,
        'theme_records'    => $theme_records,
        'theme_index'      => 0,
        'themes_total'     => count($theme_records),
        'themes_scanned'   => 0,
        'unverified_packages' => array(),
        'current_file'     => '',
        'phase'            => $first_phase,
        'phases_done'      => array(),
        'started_at'       => time(),
        'findings_count'   => 0,
    );

    boteraser_scan_set_state($state);
    return $state;
}

function boteraser_scan_next_phase($current, $modules) {
    $order = array('files', 'core', 'plugins', 'themes', 'filenames', 'uploads', 'htaccess', 'database', 'cron', 'malware_api', 'done');
    $module_for_phase = array(
        'files'       => 'files',
        'core'        => 'core',
        'plugins'     => 'plugins',
        'themes'      => 'themes',
        'filenames'   => 'filenames',
        'uploads'     => 'uploads',
        'htaccess'    => 'htaccess',
        'database'    => 'database',
        'cron'        => 'cron',
        'malware_api' => 'malware_api',
        'done'        => null,
    );

    $idx = array_search($current, $order, true);
    if ($idx === false) return 'done';

    for ($i = $idx + 1; $i < count($order); $i++) {
        $phase = $order[$i];
        $mod = $module_for_phase[$phase];
        if ($mod === null) return $phase;
        if (!empty($modules[$mod])) return $phase;
    }
    return 'done';
}

function boteraser_scan_read_queue($path, $offset, $count) {
    if (!file_exists($path)) {
        return array(array(), $offset);
    }
    $fp = @fopen($path, 'r');
    if (!$fp) {
        return array(array(), $offset);
    }
    if ($offset > 0) {
        @fseek($fp, $offset);
    }
    $items = array();
    while (count($items) < $count && ($line = fgets($fp)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line !== '') {
            $items[] = $line;
        }
    }
    $new_offset = ftell($fp);
    fclose($fp);
    return array($items, $new_offset);
}

function boteraser_scan_chunk() {
    $state = get_transient(BOTERASER_SCAN_TRANSIENT);

    if (!$state || $state['status'] !== 'running') {
        $backup = get_option('boteraser_scan_state_backup', false);
        if ($backup && isset($backup['status']) && $backup['status'] === 'running') {
            $state = $backup;

            set_transient(BOTERASER_SCAN_TRANSIENT, $state, 4 * HOUR_IN_SECONDS);
        }
    }

    if (!$state || $state['status'] !== 'running') {
        delete_option('boteraser_scan_state_backup');
        return array('status' => 'error', 'message' => 'No active scan session.');
    }

    if (!empty($state['modules']['patterns']) && !boteraser_scan_rules()) {
        return array('status' => 'error', 'message' => boteraser_scan_rules_message());
    }

    if (function_exists('set_time_limit')) {
        @set_time_limit(60);
    }

    $chunk_size = BOTERASER_SCAN_CHUNK_SIZE;

    $start_time   = microtime(true);
    $time_budget  = 25.0;
    $memory_limit = boteraser_memory_limit_bytes();
    $memory_ceiling = $memory_limit > 0
        ? (int) ($memory_limit * 0.80)
        : 0;

    if ($state['phase'] === 'malware_api') {
        if (empty($state['modules']['malware_api'])) {
            $state['phases_done'][] = 'malware_api';
            $state['phase']         = boteraser_scan_next_phase('malware_api', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $malware_offset = isset($state['malware_api_offset']) ? $state['malware_api_offset'] : 0;

        $queue_path = boteraser_scan_queue_path();
        list($batch, $next_offset) = boteraser_scan_read_queue(
            $queue_path,
            $malware_offset,
            BOTERASER_HASH_BATCH_SIZE
        );

        if (empty($batch)) {
            $state['phases_done'][] = 'malware_api';
            $state['phase']         = boteraser_scan_next_phase('malware_api', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $findings = boteraser_malware_scan_batch($batch);
        foreach ($findings as $f) {
            boteraser_scan_append_finding($f);
            $state['findings_count']++;
        }

        $state['malware_api_offset'] = $next_offset;
        $state['malware_api_scanned'] = ($state['malware_api_scanned'] ?? 0) + count($batch);

        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'files') {
        $queue_path = boteraser_scan_queue_path();
        list($batch, $next_offset) = boteraser_scan_read_queue(
            $queue_path,
            $state['queue_offset'],
            $chunk_size
        );

        if (empty($batch)) {
            $state['phases_done'][] = 'files';
            $state['phase'] = boteraser_scan_next_phase('files', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $processed = 0;
        foreach ($batch as $file) {

            $over_budget = (microtime(true) - $start_time) > $time_budget;
            $over_memory = $memory_ceiling > 0 && memory_get_usage(true) > $memory_ceiling;
            if ($processed > 0 && ($over_budget || $over_memory)) break;

            $state['current_file'] = str_replace(ABSPATH, '', $file);
            $result = boteraser_scan_single_file($file, $state['modules']);
            if ($result) {
                boteraser_scan_append_finding($result);
                $state['findings_count']++;
            }
            $state['scanned_files']++;
            $processed++;

            if (($processed & 0x0F) === 0 && function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
        }

        if ($processed === count($batch)) {
            $state['queue_offset'] = $next_offset;
        } else {
            $bytes_consumed = 0;
            for ($i = 0; $i < $processed; $i++) {
                $bytes_consumed += strlen($batch[$i]) + 1;
            }
            $state['queue_offset'] += $bytes_consumed;
        }

        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'core') {
        if (empty($state['modules']['core']) || $state['core_total'] === 0) {
            $state['phases_done'][] = 'core';
            $state['phase']         = boteraser_scan_next_phase('core', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        static $cached_checksums = null;
        if ($cached_checksums === null) {
            $cached_checksums = boteraser_get_core_checksums();
        }
        $checksums = $cached_checksums;

        if (empty($checksums)) {
            $state['phases_done'][] = 'core';
            $state['phase']         = boteraser_scan_next_phase('core', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        list($batch, $next_offset) = boteraser_scan_read_queue(
            boteraser_scan_core_path(),
            $state['core_offset'],
            BOTERASER_SCAN_CORE_CHUNK_SIZE
        );

        if (empty($batch)) {
            $state['phases_done'][] = 'core';
            $state['phase']         = boteraser_scan_next_phase('core', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $processed = 0;
        foreach ($batch as $rel_file) {
            $over_budget = (microtime(true) - $start_time) > $time_budget;
            $over_memory = $memory_ceiling > 0 && memory_get_usage(true) > $memory_ceiling;
            if ($processed > 0 && ($over_budget || $over_memory)) break;

            $expected_hash = $checksums[$rel_file] ?? null;
            if (!$expected_hash) {
                $state['core_scanned']++;
                $processed++;
                continue;
            }

            $state['current_file'] = $rel_file;
            $full_path = ABSPATH . $rel_file;
            $file_ext  = strtolower(pathinfo($rel_file, PATHINFO_EXTENSION));
            $is_executable = in_array($file_ext, array('php', 'phtml', 'phar'), true);

            if (!file_exists($full_path)) {
                boteraser_scan_append_finding(array(
                    'file'     => $rel_file,
                    'findings' => array(array(
                        'type'    => 'core_missing',
                        'label'   => $is_executable
                            ? 'Missing WordPress core file'
                            : 'Missing WordPress core asset (non-executable)',
                        'score'   => $is_executable ? 70 : 18,
                        'details' => $rel_file,
                    )),
                    'ext'  => $file_ext,
                    'size' => 0,
                ));
                $state['findings_count']++;
            } else {
                $actual_hash = md5_file($full_path);
                if ($actual_hash !== $expected_hash) {
                    boteraser_scan_append_finding(array(
                        'file'     => $rel_file,
                        'findings' => array(array(
                            'type'    => 'core_modified',
                            'label'   => $is_executable
                                ? 'Modified WordPress core file'
                                : 'Modified WordPress core asset (non-executable)',
                            'score'   => $is_executable ? 85 : 22,
                            'details' => "Expected hash: {$expected_hash}, actual: {$actual_hash}",
                        )),
                        'ext'  => $file_ext,
                        'size' => filesize($full_path),
                    ));
                    $state['findings_count']++;
                }
            }

            $state['core_scanned']++;
            $processed++;
        }

        if ($processed === count($batch)) {
            $state['core_offset'] = $next_offset;
        } else {
            $bytes_consumed = 0;
            for ($i = 0; $i < $processed; $i++) {
                $bytes_consumed += strlen($batch[$i]) + 1;
            }
            $state['core_offset'] += $bytes_consumed;
        }

        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'plugins') {
        if (empty($state['plugin_records']) || $state['plugin_index'] >= count($state['plugin_records'])) {
            $state['phases_done'][] = 'plugins';
            $state['phase']         = boteraser_scan_next_phase('plugins', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $record = $state['plugin_records'][$state['plugin_index']];
        $state['current_file'] = $record['rel'];

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $result = boteraser_integrity_verify_package($record, 'plugin');

        if ($result['status'] === 'unverified') {
            $state['unverified_packages'][] = array(
                'kind' => 'plugin',
                'slug' => $record['slug'],
                'rel'  => $record['rel'],
            );
        }

        foreach ($result['findings'] as $f) {
            boteraser_scan_append_finding($f);
            $state['findings_count']++;
        }

        $state['plugin_index']++;
        $state['plugins_scanned']++;

        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'themes') {
        if (empty($state['theme_records']) || $state['theme_index'] >= count($state['theme_records'])) {
            $state['phases_done'][] = 'themes';
            $state['phase']         = boteraser_scan_next_phase('themes', $state['modules']);
            boteraser_scan_set_state($state);
            return boteraser_scan_progress($state);
        }

        $record = $state['theme_records'][$state['theme_index']];
        $state['current_file'] = $record['rel'];

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $result = boteraser_integrity_verify_package($record, 'theme');

        if ($result['status'] === 'unverified') {
            $state['unverified_packages'][] = array(
                'kind' => 'theme',
                'slug' => $record['slug'],
                'rel'  => $record['rel'],
            );
        }

        foreach ($result['findings'] as $f) {
            boteraser_scan_append_finding($f);
            $state['findings_count']++;
        }

        $state['theme_index']++;
        $state['themes_scanned']++;

        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'filenames') {
        if (!empty($state['modules']['filenames'])) {

            $roots = array();
            if (is_dir(WP_PLUGIN_DIR))         $roots[] = WP_PLUGIN_DIR;
            if (is_dir(WP_CONTENT_DIR . '/themes')) $roots[] = WP_CONTENT_DIR . '/themes';
            if (is_dir(WP_CONTENT_DIR . '/mu-plugins')) $roots[] = WP_CONTENT_DIR . '/mu-plugins';

            foreach ($roots as $root) {
                $stack = array($root);
                while ($stack) {
                    if ((microtime(true) - $start_time) > $time_budget) break 2;
                    $dir = array_pop($stack);
                    $dh = @opendir($dir);
                    if (!$dh) continue;
                    while (($entry = readdir($dh)) !== false) {
                        if ($entry === '.' || $entry === '..') continue;
                        $full = $dir . '/' . $entry;
                        if (is_dir($full)) {

                            if (boteraser_should_skip_dir($full)) continue;
                            $stack[] = $full;
                            continue;
                        }
                        if (!is_file($full)) continue;
                        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                        if (!in_array($ext, array('php', 'phtml', 'phar'), true)) continue;

                        $rel = str_replace(ABSPATH, '', $full);
                        $hit = boteraser_integrity_check_filename($rel);
                        if ($hit) {
                            boteraser_scan_append_finding(array(
                                'file'     => $rel,
                                'findings' => array($hit),
                                'ext'      => $ext,
                                'size'     => filesize($full),
                            ));
                            $state['findings_count']++;
                        }
                    }
                    closedir($dh);
                }
            }
        }
        $state['phases_done'][] = 'filenames';
        $state['phase']         = boteraser_scan_next_phase('filenames', $state['modules']);
        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'uploads') {
        if (!empty($state['modules']['uploads'])) {
            if (function_exists('set_time_limit')) @set_time_limit(60);
            $uploads_findings = boteraser_integrity_scan_uploads_php();
            foreach ($uploads_findings as $f) {
                boteraser_scan_append_finding($f);
                $state['findings_count']++;
            }
        }
        $state['phases_done'][] = 'uploads';
        $state['phase']         = boteraser_scan_next_phase('uploads', $state['modules']);
        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'htaccess') {
        if (!empty($state['modules']['htaccess'])) {
            if (function_exists('set_time_limit')) @set_time_limit(30);
            $htaccess_findings = boteraser_integrity_scan_uploads_htaccess();
            foreach ($htaccess_findings as $f) {
                boteraser_scan_append_finding($f);
                $state['findings_count']++;
            }
        }
        $state['phases_done'][] = 'htaccess';
        $state['phase']         = boteraser_scan_next_phase('htaccess', $state['modules']);
        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'database') {
        if (!empty($state['modules']['database'])) {
            if (function_exists('set_time_limit')) @set_time_limit(60);
            $db_findings = boteraser_scan_database();
            foreach ($db_findings as $f) {
                boteraser_scan_append_finding($f);
                $state['findings_count']++;
            }
        }
        $state['phases_done'][] = 'database';
        $state['phase']         = boteraser_scan_next_phase('database', $state['modules']);
        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'cron') {
        if (!empty($state['modules']['cron'])) {
            $cron_findings = boteraser_scan_cron_jobs();
            foreach ($cron_findings as $f) {
                boteraser_scan_append_finding($f);
                $state['findings_count']++;
            }
        }
        $state['phases_done'][] = 'cron';
        $state['phase']         = boteraser_scan_next_phase('cron', $state['modules']);
        boteraser_scan_set_state($state);
        return boteraser_scan_progress($state);
    }

    if ($state['phase'] === 'done') {
        $raw_findings = boteraser_scan_load_findings();
        $scored = array();
        foreach ($raw_findings as $finding) {
            if (boteraser_scan_is_excluded($finding['file'] ?? '')) {
                continue;
            }
            $scored[] = boteraser_calculate_risk($finding);
        }
        unset($raw_findings);

        usort($scored, function($a, $b) {
            return $b['score'] - $a['score'];
        });

        $summary = boteraser_scan_summary($scored, $state);

        $results = array(
            'findings'     => $scored,
            'summary'      => $summary,
            'completed_at' => time(),
            'duration'     => time() - $state['started_at'],
            'modules'      => $state['modules'],
        );

        update_option('boteraser_last_scan_results', $results, false);
        update_option('boteraser_last_scan_time', time(), false);

        $scan_history = get_option('boteraser_scan_history', array());
        $scan_history[] = array(
            'time'  => time(),
            'score' => $summary['score'],
            'high'  => $summary['high'],
            'medium'=> $summary['medium'],
            'low'   => $summary['low'],
            'total' => $summary['total'],
        );
        if (count($scan_history) > 30) {
            $scan_history = array_slice($scan_history, -30);
        }
        update_option('boteraser_scan_history', $scan_history, false);

        $aq_validation = get_option('bot_eraser_api_validation_state', array());
        if (get_option('boteraser_auto_quarantine') && !empty($aq_validation['is_valid']) && function_exists('boteraser_quarantine_move')) {
            $abspath = rtrim(ABSPATH, '/');
            foreach ($scored as &$finding) {
                $has_sig = false;
                foreach ($finding['findings'] as $item) {
                    if (($item['type'] ?? '') === 'malware_signature') {
                        $has_sig = true;
                        break;
                    }
                }
                if (!$has_sig) continue;

                $full_path = $abspath . '/' . ltrim($finding['file'], '/');
                if (!file_exists($full_path)) continue;

                $result = boteraser_quarantine_move($full_path, $finding['file'], $finding['severity'] ?? 'HIGH');
                if (!is_wp_error($result)) {
                    $finding['auto_quarantined'] = true;
                }
            }
            unset($finding);

            $summary = boteraser_scan_summary($scored, $state);
            update_option('boteraser_last_scan_results', array_merge($results, array(
                'findings' => $scored,
                'summary'  => $summary,
            )), false);
        }

        if (!empty($state['modules']['malware_api'])) {
            boteraser_send_scan_report($state, $summary, $scored);
        }

        delete_transient(BOTERASER_SCAN_TRANSIENT);
        delete_option('boteraser_scan_state_backup');
        boteraser_scan_reset_workdir();

        return array(
            'status'   => 'complete',
            'progress' => 100,
            'summary'  => $summary,
            'findings' => $scored,
        );
    }

    return boteraser_scan_progress($state);
}

function boteraser_scan_progress($state) {
    $modules = $state['modules'];

    $weights = array(
        'malware_api' => !empty($modules['malware_api']) ? 5 : 0,
        'files'       => !empty($modules['files'])     ? 30 : 0,
        'core'        => !empty($modules['core'])      ? 15 : 0,
        'plugins'     => !empty($modules['plugins'])   ? 25 : 0,
        'themes'      => !empty($modules['themes'])    ? 10 : 0,
        'filenames'   => !empty($modules['filenames']) ?  5 : 0,
        'uploads'     => !empty($modules['uploads'])   ?  5 : 0,
        'htaccess'    => !empty($modules['htaccess'])  ?  2 : 0,
        'database'    => !empty($modules['database'])  ?  5 : 0,
        'cron'        => !empty($modules['cron'])      ?  4 : 0,
    );
    $total_weight = max(1, array_sum($weights));
    $scale = 99 / $total_weight;

    $progress = 0;
    foreach ($weights as $phase => $w) {
        if ($w === 0) continue;
        if (in_array($phase, $state['phases_done'], true)) {
            $progress += $w * $scale;
            continue;
        }
        if ($state['phase'] === $phase) {

            $pct = 0;
            switch ($phase) {
                case 'malware_api':
                    $pct = $state['total_files'] > 0
                        ? ($state['malware_api_scanned'] ?? 0) / $state['total_files'] : 0;
                    break;
                case 'files':
                    $pct = $state['total_files'] > 0
                        ? $state['scanned_files'] / $state['total_files'] : 0;
                    break;
                case 'core':
                    $pct = $state['core_total'] > 0
                        ? $state['core_scanned'] / $state['core_total'] : 0;
                    break;
                case 'plugins':
                    $pct = $state['plugins_total'] > 0
                        ? $state['plugins_scanned'] / $state['plugins_total'] : 0;
                    break;
                case 'themes':
                    $pct = $state['themes_total'] > 0
                        ? $state['themes_scanned'] / $state['themes_total'] : 0;
                    break;
            }
            $progress += $w * $scale * min(1.0, $pct);
        }
    }

    $progress = min(99, max(0, round($progress)));

    $phase_labels = array(
        'malware_api' => 'Verifying signatures via cloud',
        'files'       => 'Scanning files',
        'core'        => 'Verifying WordPress core',
        'plugins'     => 'Verifying plugins against WordPress.org',
        'themes'      => 'Verifying themes against WordPress.org',
        'filenames'   => 'Checking for known malware filenames',
        'uploads'     => 'Scanning uploads folder',
        'htaccess'    => 'Checking .htaccess in uploads',
        'database'    => 'Scanning database',
        'cron'        => 'Checking cron jobs',
        'done'        => 'Finishing analysis',
    );

    return array(
        'status'           => 'running',
        'progress'         => $progress,
        'scanned'          => $state['scanned_files'],
        'total'            => $state['total_files'],
        'core_scanned'     => $state['core_scanned'] ?? 0,
        'core_total'       => $state['core_total'] ?? 0,
        'plugins_scanned'  => $state['plugins_scanned'] ?? 0,
        'plugins_total'    => $state['plugins_total'] ?? 0,
        'themes_scanned'   => $state['themes_scanned'] ?? 0,
        'themes_total'     => $state['themes_total'] ?? 0,
        'current_file'     => $state['current_file'],
        'phase'            => $state['phase'],
        'phase_label'      => $phase_labels[$state['phase']] ?? $state['phase'],
        'findings_count'   => $state['findings_count'] ?? 0,
    );
}

function boteraser_memory_limit_bytes() {
    $raw = trim((string) ini_get('memory_limit'));
    if ($raw === '' || $raw === '-1') return 0;

    $unit  = strtolower(substr($raw, -1));
    $value = (int) $raw;

    switch ($unit) {
        case 'g': return $value * 1024 * 1024 * 1024;
        case 'm': return $value * 1024 * 1024;
        case 'k': return $value * 1024;
        default:  return $value;
    }
}

function boteraser_skip_dir_names() {
    return array(

        '.git', '.svn', '.hg',

        'node_modules', 'bower_components',
        'vendor', 'vendor_prefixed', 'vendor-prefixed',
        'third-party', 'third_party',

        'dist', 'build', '_build',
        '.next', '.nuxt', '.parcel-cache',

        '.cache', 'cache',
        '.tmp', 'tmp',
        'backup', 'backups',
        '.wp-cli',
    );
}

function boteraser_should_skip_dir($path) {
    static $skip = null;
    if ($skip === null) {
        $skip = array_flip(boteraser_skip_dir_names());
    }
    $name = basename($path);
    return isset($skip[$name]);
}

function boteraser_collect_files($modules) {
    $files = array();
    $valid_ext = array_flip(array('php', 'js', 'html', 'htm', 'ico', 'jpg', 'jpeg', 'png', 'gif'));

    $roots = array(
        ABSPATH . 'wp-admin',
        ABSPATH . WPINC,
        WP_CONTENT_DIR,
    );

    foreach ($roots as $root) {
        if (!is_dir($root)) continue;

        $stack = array($root);
        while ($stack) {
            $dir = array_pop($stack);
            $dh = @opendir($dir);
            if (!$dh) continue;

            while (($entry = readdir($dh)) !== false) {
                if ($entry === '.' || $entry === '..') continue;
                $path = $dir . DIRECTORY_SEPARATOR . $entry;

                if (is_dir($path)) {
                    if (boteraser_should_skip_dir($path)) continue;
                    $stack[] = $path;
                    continue;
                }

                if (!is_file($path)) continue;

                $dot = strrpos($entry, '.');
                if ($dot === false) continue;
                $ext = strtolower(substr($entry, $dot + 1));
                if (!isset($valid_ext[$ext])) continue;

                $files[] = $path;
            }
            closedir($dh);
        }
    }

    return $files;
}

function boteraser_scan_single_file($file, $modules) {
    if (!is_readable($file)) return null;

    $whitelist = get_option(BOTERASER_SCAN_WHITELIST, array());
    $rel_path  = str_replace(ABSPATH, '', $file);
    if (in_array($rel_path, $whitelist)) return null;

    $findings = array();
    $ext      = strtolower(pathinfo($file, PATHINFO_EXTENSION));

    if (boteraser_is_self_plugin_path($rel_path)) {
        return null;
    }

    if (!empty($modules['patterns']) && in_array($ext, array('php', 'js'))) {
        $pattern_hits = boteraser_check_file_patterns($file, $ext);
        $findings = array_merge($findings, $pattern_hits);
    }

    if (!empty($modules['files'])) {
        $upload_dir = wp_upload_dir();
        if ($ext === 'php' && strpos($file, $upload_dir['basedir']) !== false) {
            $own_workdir = realpath($upload_dir['basedir'] . '/boteraser/scan') ?: '';
            $real_file   = realpath($file) ?: $file;
            $in_own_workdir = $own_workdir && strpos($real_file, $own_workdir) === 0;
            $is_stub = filesize($file) < 512 && function_exists('boteraser_integrity_is_silence_stub')
                       && boteraser_integrity_is_silence_stub($file);
            $is_known_plugin_dir = function_exists('boteraser_is_known_plugin_uploads_dir')
                                   && boteraser_is_known_plugin_uploads_dir($rel_path);
            if (!$in_own_workdir && !$is_stub && !$is_known_plugin_dir) {
                $findings[] = array(
                    'type'    => 'php_in_uploads',
                    'label'   => 'PHP file in uploads folder',
                    'details' => $rel_path,
                );
            }
        }

        $basename = basename($file);
        if (preg_match('/\.(php\.(jpg|jpeg|png|gif|ico)|ico\.php|shell\.php)$/i', $basename)) {
            $findings[] = array(
                'type'    => 'suspicious_extension',
                'label'   => 'Suspicious double extension',
                'details' => $basename,
            );
        }

        if (!empty($modules['permissions'])) {
            $perms = fileperms($file) & 0777;
            if ($perms === 0777 || $perms === 0775) {
                $findings[] = array(
                    'type'    => 'bad_permissions',
                    'label'   => 'Overly permissive file permissions (' . decoct($perms) . ')',
                    'details' => $rel_path,
                );
            }
        }
    }

    if (empty($findings)) return null;

    return array(
        'file'     => $rel_path,
        'findings' => $findings,
        'ext'      => $ext,
        'size'     => filesize($file),
    );
}

function boteraser_scan_summary($scored_findings, $state) {
    $high   = 0;
    $medium = 0;
    $low    = 0;

    foreach ($scored_findings as $f) {
        if ($f['severity'] === 'HIGH')        $high++;
        elseif ($f['severity'] === 'MEDIUM')  $medium++;
        elseif ($f['severity'] === 'LOW')     $low++;
    }

    $severity_penalty = 0;
    if ($high > 0) {
        $severity_penalty = 50;
    } elseif ($medium > 0) {
        $severity_penalty = 25;
    } elseif ($low > 0) {
        $severity_penalty = 5;
    }

    $count_penalty = 0;
    if ($high > 0) {
        $count_penalty += min(20, ($high - 1) * 5);
    }
    if ($medium > 0) {
        $count_penalty += min(10, ($medium - 1) * 2);
    }
    if ($low > 0) {
        $count_penalty += min(5, intval($low / 5));
    }

    $score = max(0, min(100, 100 - $severity_penalty - $count_penalty));

    $grade = 'EXCELLENT';
    if ($score < 40)      $grade = 'CRITICAL';
    elseif ($score < 60)  $grade = 'POOR';
    elseif ($score < 75)  $grade = 'WARNING';
    elseif ($score < 90)  $grade = 'GOOD';

    return array(
        'score'        => $score,
        'grade'        => $grade,
        'high'         => $high,
        'medium'       => $medium,
        'low'          => $low,
        'total'        => count($scored_findings),
        'files_scanned'=> $state['scanned_files'],
        'duration'     => time() - $state['started_at'],
    );
}

function boteraser_scan_cancel() {
    delete_transient(BOTERASER_SCAN_TRANSIENT);
    delete_option('boteraser_scan_state_backup');
    boteraser_scan_reset_workdir();
}

function boteraser_get_last_scan() {
    return get_option('boteraser_last_scan_results', null);
}

function boteraser_whitelist_add($rel_path) {
    $whitelist   = get_option(BOTERASER_SCAN_WHITELIST, array());
    $whitelist[] = $rel_path;
    update_option(BOTERASER_SCAN_WHITELIST, array_unique($whitelist));
}

function boteraser_whitelist_remove($rel_path) {
    $whitelist = get_option(BOTERASER_SCAN_WHITELIST, array());
    $whitelist = array_filter($whitelist, fn($f) => $f !== $rel_path);
    update_option(BOTERASER_SCAN_WHITELIST, array_values($whitelist));
}
