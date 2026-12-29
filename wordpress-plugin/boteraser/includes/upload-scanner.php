<?php


if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/scanner/scan-files.php';
require_once __DIR__ . '/scanner/scan-risk-score.php';

function boteraser_upload_scan_file($file_path, $rel_path = '') {
    if (!is_readable($file_path)) return array();

    $findings = array();
    $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
    $basename = basename($file_path);

    $rules = boteraser_scan_rules_ensure() ? boteraser_scan_rule('upload') : null;

    if ($ext === 'js') {
        if (!$rules) {
            return array();
        }
        if (function_exists('boteraser_is_known_vendor_js')
            && boteraser_is_known_vendor_js($rel_path)) {
            return array();
        }
        $size = filesize($file_path);
        if ($size > 0 && $size < $rules['max_bytes']) {
            $content = @file_get_contents($file_path);
            if ($content !== false
                && function_exists('boteraser_is_minified_js')
                && boteraser_is_minified_js($rel_path, $content)) {
                return array();
            }

            if ($content !== false && preg_match($rules['js_gate_re'], $content)) {

                foreach ($rules['js'] as $p) {
                    if (preg_match($p['regex'], $content)) {
                        $findings[] = array(
                            'type'    => $p['type'],
                            'label'   => $p['label'],
                            'score'   => $p['score'],
                            'details' => $rel_path ?: $basename,
                        );
                    }
                }
            }
        }
        return $findings;
    }

    if ($ext === 'php' || $ext === 'phtml' || $ext === 'phar') {
        $upload_dir   = wp_upload_dir();
        $in_uploads   = !empty($upload_dir['basedir'])
                        && strpos(realpath($file_path) ?: $file_path, $upload_dir['basedir']) === 0;
        if ($in_uploads) {

            $size_now = @filesize($file_path);
            if ($size_now !== false && $size_now < 512
                && function_exists('boteraser_integrity_is_silence_stub')
                && boteraser_integrity_is_silence_stub($file_path)) {

            } elseif (function_exists('boteraser_is_known_plugin_uploads_dir')
                      && boteraser_is_known_plugin_uploads_dir($rel_path ?: (str_replace(ABSPATH, '', $file_path)))) {

            } else {
                $findings[] = array(
                    'type'    => 'php_in_uploads',
                    'label'   => 'PHP file uploaded to media library',
                    'score'   => 90,
                    'details' => $rel_path ?: $basename,
                );
            }
        }
    }

    if (preg_match('/\.(php\.(jpg|jpeg|png|gif|ico)|ico\.php|shell\.php|jpg\.php|png\.php)$/i', $basename)) {
        $findings[] = array(
            'type'    => 'suspicious_extension',
            'label'   => 'Suspicious double extension',
            'score'   => 85,
            'details' => $basename,
        );
    }

    if ($rules && in_array($ext, array('php', 'phtml', 'phar'), true)) {
        $size = filesize($file_path);
        if ($size > 0 && $size < $rules['max_bytes']) {
            $content = @file_get_contents($file_path);
            if ($content !== false) {
                foreach ($rules['php'] as $p) {
                    if (preg_match($p['regex'], $content)) {
                        $findings[] = array(
                            'type'    => $p['type'],
                            'label'   => $p['label'],
                            'score'   => $p['score'],
                            'details' => $rel_path ?: $basename,
                        );
                        break;
                    }
                }
            }
        }
    }

    return $findings;
}

function boteraser_upload_scan_severity($findings) {
    $max = 0;
    foreach ($findings as $f) {
        $max = max($max, (int) ($f['score'] ?? 0));
    }

    if ($max >= 71) return 'HIGH';
    if ($max >= 31) return 'MEDIUM';
    return 'LOW';
}

function boteraser_upload_store_alert($type, $name, $findings, $severity) {
    $alerts   = get_option('boteraser_upload_alerts', array());
    $alerts[] = array(
        'type'     => $type,
        'name'     => $name,
        'severity' => $severity,
        'findings' => $findings,
        'time'     => time(),
    );
    if (count($alerts) > 20) {
        $alerts = array_slice($alerts, -20);
    }
    update_option('boteraser_upload_alerts', $alerts, false);

    $dismissed = get_option('boteraser_upload_popup_dismissed', array());
    if (!empty($dismissed)) {
        delete_option('boteraser_upload_popup_dismissed');
    }
}

function boteraser_upload_notify_server($type, $name, $findings, $severity) {
    if (!defined('BOT_ERASER_HASH_SERVER_URL')) return;

    global $wpdb;
    $api_key = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
        'bot_eraser_api_key'
    ));
    if (empty($api_key)) return;

    $domain = get_option('bot_eraser_domain');
    if (empty($domain)) {
        $domain = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
        $domain = preg_replace('/^www\./', '', $domain);
    }

    $finding_lines = array();
    foreach ($findings as $f) {
        $finding_lines[] = implode('|', array(
            $f['type']    ?? 'unknown',
            $f['label']   ?? '',
            $f['score']   ?? 0,
            $f['details'] ?? '',
        ));
    }

    wp_remote_post(BOT_ERASER_HASH_SERVER_URL, array(
        'body' => array(
            'api_key'     => $api_key,
            'domain'      => $domain,
            'action'      => 'upload_alert',
            'alert_type'  => $type,
            'alert_name'  => $name,
            'severity'    => $severity,
            'findings'    => implode("\n", $finding_lines),
            'detected_at' => time(),
            'wp_version'  => get_bloginfo('version'),
            'php_version' => phpversion(),
        ),
        'timeout'   => 8,
        'sslverify' => true,
        'blocking'  => false,
    ));
}

function boteraser_upload_send_alert_email($type, $name, $findings, $severity) {
    $to        = get_option('boteraser_notify_email', get_option('admin_email'));
    $site      = get_bloginfo('name') ?: get_bloginfo('url');
    $panel_url = admin_url('admin.php?page=bot-eraser-scanner');
    $scan_time = date_i18n('d.m.Y H:i', time());

    $type_labels = array(
        'file'   => __('Uploaded File', 'bot-eraser'),
        'plugin' => __('Plugin', 'bot-eraser'),
        'theme'  => __('Theme', 'bot-eraser'),
    );
    $type_label = $type_labels[$type] ?? ucfirst($type);

    $subject = sprintf('[%s] ⚠️ Boteraser — Malware detected: %s', $site, strtolower($type_label));

    $tones = array('HIGH' => 'danger', 'MEDIUM' => 'warning', 'LOW' => 'success');

    $rows = array();
    foreach ($findings as $f) {
        $rows[] = array($f['label'] ?? $f['type'], '<span style="font-weight:400;color:#64748b;">' . esc_html($f['details'] ?? '') . '</span>');
    }

    $body = bot_eraser_mail_render(array(
        'tone'       => 'danger',
        'eyebrow'    => 'Security Alert',
        'title'      => 'Malware Detected',
        'subtitle'   => $site . ' · ' . $scan_time,
        'banner'     => array(
            'tone'  => $tones[$severity] ?? 'danger',
            'label' => $severity . ' Severity',
            'text'  => sprintf(__('A %s named %s was uploaded and contains suspicious code. Immediate action is recommended.', 'bot-eraser'), $type_label, $name),
        ),
        'rows_title' => 'Detected Threats',
        'rows'       => $rows,
        'cta'        => array('label' => 'View Scanner & Take Action', 'url' => $panel_url),
    ));

    $headers = array('Content-Type: text/html; charset=' . get_bloginfo('charset'));
    wp_mail($to, $subject, $body, $headers);
}

function boteraser_is_premium_active() {
    $state = get_option('bot_eraser_api_validation_state', array());
    return !empty($state['is_valid']);
}

function boteraser_on_media_upload($upload, $context = 'upload') {
    if (!boteraser_is_premium_active()) return $upload;
    if (empty($upload['file']) || !empty($upload['error'])) {
        return $upload;
    }

    $file_path = $upload['file'];
    $rel_path  = str_replace(ABSPATH, '', $file_path);
    $name      = basename($file_path);

    $findings = boteraser_upload_scan_file($file_path, $rel_path);

    if (!empty($findings)) {
        $severity = boteraser_upload_scan_severity($findings);

        $quarantined = array();
        if ($severity !== 'LOW') {
            $auto_q_enabled = (bool) get_option('boteraser_auto_quarantine_uploads', false);
            if ($auto_q_enabled && function_exists('boteraser_quarantine_move')) {
                require_once BOT_ERASER_PLUGIN_DIR . 'includes/quarantine.php';
                $result = boteraser_quarantine_move($file_path, $rel_path, $severity, null);
                if (!is_wp_error($result)) {
                    $quarantined[] = array(
                        'rel_path'    => $rel_path,
                        'stored_name' => $result['stored_name'],
                        'severity'    => $severity,
                    );
                }
            }
        }

        if (!empty($quarantined)) {
            foreach ($findings as &$f) {
                $f['_quarantined'] = true;
                $f['_quarantined_files'] = $quarantined;
            }
            unset($f);
        }

        boteraser_upload_store_alert('file', $name, $findings, $severity);
        boteraser_upload_send_alert_email('file', $name, $findings, $severity);
        boteraser_upload_notify_server('file', $name, $findings, $severity);
    }

    return $upload;
}
add_filter('wp_handle_upload', 'boteraser_on_media_upload', 10, 2);
add_filter('wp_handle_sideload', 'boteraser_on_media_upload', 10, 2);

function boteraser_on_upgrader_complete($upgrader, $hook_extra) {
    if (!boteraser_is_premium_active()) return;
    $type   = $hook_extra['type']   ?? '';
    $action = $hook_extra['action'] ?? '';

    if (!in_array($type, array('plugin', 'theme'), true)) return;
    if (!in_array($action, array('install', 'update'), true)) return;

    $dirs = array();
    $result = $upgrader->skin->result ?? null;
    if (is_array($result) && !empty($result['destination'])) {
        $dirs[] = $result['destination'];
    }

    if ($type === 'plugin' && !empty($hook_extra['plugins']) && is_array($hook_extra['plugins'])) {
        foreach ($hook_extra['plugins'] as $plugin_file) {
            $dirs[] = WP_PLUGIN_DIR . '/' . dirname($plugin_file);
        }
    }
    if ($type === 'theme' && !empty($hook_extra['themes']) && is_array($hook_extra['themes'])) {
        foreach ($hook_extra['themes'] as $theme_slug) {
            $dirs[] = get_theme_root($theme_slug) . '/' . $theme_slug;
        }
    }

    foreach (array_unique(array_map('untrailingslashit', $dirs)) as $destination) {
        if (!$destination || !is_dir($destination)) continue;

        if ($destination === untrailingslashit(WP_PLUGIN_DIR)) continue;
        boteraser_scan_installed_package($type, basename($destination), $destination);
    }
}
add_action('upgrader_process_complete', 'boteraser_on_upgrader_complete', 10, 2);

function boteraser_scan_installed_package($type, $slug, $dir) {
    if (!is_dir($dir)) return;

    $grouped = array();
    $stack   = array($dir);

    $skip_dirs = array(
        'node_modules', 'vendor', '.git', 'dist', 'build',
        'assets/vendor', 'assets/lib', 'lib', 'libraries',
        'bower_components', 'packages',
    );

    while ($stack) {
        $current = array_pop($stack);
        $dh = @opendir($current);
        if (!$dh) continue;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $current . '/' . $entry;
            $rel  = str_replace(ABSPATH, '', $full);
            if (is_dir($full)) {
                $skip = false;
                foreach ($skip_dirs as $skip_candidate) {
                    if ($entry === $skip_candidate
                        || strpos($rel, '/' . $skip_candidate . '/') !== false
                        || strpos($rel, '/' . $skip_candidate) === strlen($rel) - strlen('/' . $skip_candidate)) {
                        $skip = true;
                        break;
                    }
                }
                if (!$skip) {
                    $stack[] = $full;
                }
                continue;
            }
            if (!is_file($full)) continue;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, array('php', 'phtml', 'phar', 'js'), true)) continue;

            $hits = boteraser_upload_scan_file($full, $rel);

            foreach ($hits as $hit) {

                $file_key = $rel;
                if (!isset($grouped[$file_key])) {
                    $grouped[$file_key] = array(
                        'file'     => $rel,
                        'ext'      => $ext,
                        'findings' => array(),
                    );
                }
                $grouped[$file_key]['findings'][] = $hit;
            }

            $raw_count = 0;
            foreach ($grouped as $g) {
                $raw_count += count($g['findings']);
            }
            if ($raw_count >= 50) break 2;
        }
        closedir($dh);
    }

    if (empty($grouped)) return;

    $filtered = array();
    foreach ($grouped as $file_key => $finding) {
        if (!function_exists('boteraser_calculate_risk')) {

            foreach ($finding['findings'] as $f) {
                $filtered[] = $f;
            }
            continue;
        }

        $scored = boteraser_calculate_risk($finding);
        $severity = $scored['severity'] ?? 'LOW';

        if ($severity === 'HIGH' || $severity === 'MEDIUM') {

            foreach ($finding['findings'] as $f) {
                $f['_severity'] = $severity;
                $f['_score']    = $scored['score'] ?? 0;
                $filtered[] = $f;
            }
        }
    }

    if (!empty($filtered)) {
        $overall_severity = boteraser_upload_scan_severity($filtered);

        $quarantined = array();
        $deactivated_plugin_file = null;
        $auto_q_enabled = (bool) get_option('boteraser_auto_quarantine_uploads', false);

        if ($auto_q_enabled && function_exists('boteraser_quarantine_move')) {
            require_once BOT_ERASER_PLUGIN_DIR . 'includes/quarantine.php';

            $infected_files = array();
            foreach ($grouped as $file_key => $finding) {
                $scored = boteraser_calculate_risk($finding);
                $sev = $scored['severity'] ?? 'LOW';
                if ($sev === 'HIGH' || $sev === 'MEDIUM') {
                    $infected_files[$file_key] = $sev;
                }
            }

            foreach ($infected_files as $rel_path => $severity) {
                $abs_path = ABSPATH . ltrim($rel_path, '/');
                if (!file_exists($abs_path)) continue;

                $result = boteraser_quarantine_move($abs_path, $rel_path, $severity, null);
                if (!is_wp_error($result)) {
                    $quarantined[] = array(
                        'rel_path'    => $rel_path,
                        'stored_name' => $result['stored_name'],
                        'severity'    => $severity,
                    );
                }
            }

            if ($type === 'plugin' && !empty($quarantined)) {
                if (!function_exists('get_plugins')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                foreach (array_keys(get_plugins()) as $plugin_file) {
                    if (strpos($plugin_file, $slug . '/') === 0) {
                        $active_plugins = get_option('active_plugins', array());
                        if (in_array($plugin_file, $active_plugins, true)) {
                            deactivate_plugins($plugin_file);
                            $deactivated_plugin_file = $plugin_file;
                        }
                        break;
                    }
                }
            }
        }

        if (!empty($quarantined)) {
            foreach ($filtered as &$f) {
                $f['_quarantined'] = true;
                $f['_quarantined_files'] = $quarantined;
                $f['_deactivated_plugin'] = $deactivated_plugin_file;
            }
            unset($f);
        }

        boteraser_upload_store_alert($type, $slug, $filtered, $overall_severity);
        boteraser_upload_send_alert_email($type, $slug, $filtered, $overall_severity);
        boteraser_upload_notify_server($type, $slug, $filtered, $overall_severity);
    }
}

function boteraser_ajax_dismiss_upload_alert() {
    check_ajax_referer('boteraser_upload_alert_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    $idx    = (int) ($_POST['idx'] ?? -1);
    $alerts = get_option('boteraser_upload_alerts', array());

    if (isset($alerts[$idx])) {
        $removed_time = $alerts[$idx]['time'] ?? 0;
        array_splice($alerts, $idx, 1);
        update_option('boteraser_upload_alerts', array_values($alerts), false);

        $dismissed = get_option('boteraser_upload_popup_dismissed', array());
        if (in_array($removed_time, $dismissed, true)) {
            $dismissed = array_values(array_diff($dismissed, array($removed_time)));
            update_option('boteraser_upload_popup_dismissed', $dismissed, false);
        }
    }

    wp_send_json_success(array('remaining' => count($alerts)));
}
add_action('wp_ajax_boteraser_dismiss_upload_alert', 'boteraser_ajax_dismiss_upload_alert');

function boteraser_ajax_dismiss_all_upload_alerts() {
    check_ajax_referer('boteraser_upload_alert_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    delete_option('boteraser_upload_alerts');
    delete_option('boteraser_upload_popup_dismissed');
    wp_send_json_success();
}
add_action('wp_ajax_boteraser_dismiss_all_upload_alerts', 'boteraser_ajax_dismiss_all_upload_alerts');

function boteraser_ajax_hide_popup_alert() {
    check_ajax_referer('boteraser_upload_alert_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    $alert_time = (int) ($_POST['alert_time'] ?? 0);
    if ($alert_time <= 0) wp_send_json_error('Invalid alert time');

    $dismissed = get_option('boteraser_upload_popup_dismissed', array());
    if (!in_array($alert_time, $dismissed, true)) {
        $dismissed[] = $alert_time;
        update_option('boteraser_upload_popup_dismissed', $dismissed, false);
    }

    wp_send_json_success();
}
add_action('wp_ajax_boteraser_hide_popup_alert', 'boteraser_ajax_hide_popup_alert');

function boteraser_ajax_hide_all_popup_alerts() {
    check_ajax_referer('boteraser_upload_alert_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    $alerts    = get_option('boteraser_upload_alerts', array());
    $dismissed = array();
    foreach ($alerts as $a) {
        $dismissed[] = $a['time'] ?? 0;
    }
    update_option('boteraser_upload_popup_dismissed', $dismissed, false);

    wp_send_json_success();
}
add_action('wp_ajax_boteraser_hide_all_popup_alerts', 'boteraser_ajax_hide_all_popup_alerts');

function boteraser_render_upload_alert_popup() {
    if (!current_user_can('manage_options')) return;
    if (!boteraser_is_premium_active()) return;

    $all_alerts    = get_option('boteraser_upload_alerts', array());
    $popup_dismissed = get_option('boteraser_upload_popup_dismissed', array());

    $alerts = array();
    foreach ($all_alerts as $a) {
        if (!in_array($a['time'] ?? 0, $popup_dismissed, true)) {
            $alerts[] = $a;
        }
    }
    if (empty($alerts)) return;

    $nonce       = wp_create_nonce('boteraser_upload_alert_nonce');
    $scanner_url = esc_url(admin_url('admin.php?page=bot-eraser-scanner'));
    $count       = count($all_alerts);

    $alerts_json = wp_json_encode(array_values($alerts));

    $alert_times = array();
    foreach ($alerts as $a) {
        $alert_times[] = $a['time'] ?? 0;
    }
    ?>
    <div id="boteraser-upload-alert-overlay" style="
        position:fixed;top:0;left:0;width:100%;height:100%;
        background:rgba(0,0,0,0.55);z-index:999999;
        display:flex;align-items:center;justify-content:center;
        font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;">
      <div id="boteraser-upload-alert-modal" style="
          background:#fff;border-radius:16px;max-width:560px;width:calc(100% - 40px);
          box-shadow:0 25px 60px rgba(0,0,0,0.3);overflow:hidden;max-height:90vh;
          display:flex;flex-direction:column;">

        <!-- Modal header -->
        <?php
        $has_quarantined = false;
        foreach ($alerts as $a) {
            $qf = $a['findings'][0]['_quarantined'] ?? false;
            if ($qf) { $has_quarantined = true; break; }
        }
        ?>
        <div style="background:linear-gradient(135deg,#dc2626,#b91c1c);padding:24px 28px;flex-shrink:0;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="width:44px;height:44px;background:rgba(255,255,255,0.2);border-radius:50%;
                        display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:22px;">
              &#9888;
            </div>
            <div>
              <p style="margin:0 0 2px;font-size:11px;font-weight:600;letter-spacing:.12em;
                        text-transform:uppercase;color:rgba(255,255,255,0.75);">
                <?php _e('Security Alert', 'bot-eraser'); ?>
              </p>
              <h2 style="margin:0;font-size:20px;font-weight:700;color:#fff;">
                <?php printf(
                    _n('Malware detected in %d upload', 'Malware detected in %d uploads', $count, 'bot-eraser'),
                    $count
                ); ?>
              </h2>
              <?php if ($has_quarantined): ?>
                <p style="margin:4px 0 0;font-size:12px;color:rgba(255,255,255,0.8);">
                  &#128274; <?php _e('Infected files auto-quarantined', 'bot-eraser'); ?>
                </p>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Scrollable alert list -->
        <div id="boteraser-alert-list" style="overflow-y:auto;flex:1;padding:20px 28px;">
          <?php foreach ($alerts as $idx => $alert) :
            $sev_colors = array(
                'HIGH'   => array('bg' => '#fef2f2', 'border' => '#fecaca', 'text' => '#dc2626', 'badge_bg' => '#dc2626'),
                'MEDIUM' => array('bg' => '#fffbeb', 'border' => '#fde68a', 'text' => '#d97706', 'badge_bg' => '#d97706'),
                'LOW'    => array('bg' => '#f0fdf4', 'border' => '#bbf7d0', 'text' => '#16a34a', 'badge_bg' => '#16a34a'),
            );
            $sc = $sev_colors[$alert['severity']] ?? $sev_colors['HIGH'];
            $type_icon = $alert['type'] === 'plugin' ? '🔌' : ($alert['type'] === 'theme' ? '🎨' : '📄');
          ?>
          <div class="boteraser-alert-item" data-idx="<?php echo (int) $idx; ?>" style="
              background:<?php echo $sc['bg']; ?>;border:1px solid <?php echo $sc['border']; ?>;
              border-radius:10px;padding:14px 16px;margin-bottom:12px;position:relative;">

            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px;">
              <div style="flex:1;min-width:0;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                  <span style="font-size:16px;"><?php echo $type_icon; ?></span>
                  <span style="font-size:13px;font-weight:700;color:#0f172a;word-break:break-all;">
                    <?php echo esc_html($alert['name']); ?>
                  </span>
                  <span style="font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;
                               padding:2px 8px;border-radius:4px;background:<?php echo $sc['badge_bg']; ?>;color:#fff;">
                    <?php echo esc_html($alert['severity']); ?>
                  </span>
                  <?php if ($alert['findings'][0]['_quarantined'] ?? false): ?>
                    <span style="font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;
                                 padding:2px 8px;border-radius:4px;background:#0f766e;color:#fff;">
                      &#128274; <?php _e('Quarantined', 'bot-eraser'); ?>
                    </span>
                  <?php endif; ?>
                </div>
                <ul style="margin:0;padding:0 0 0 16px;font-size:12px;color:#475569;line-height:1.7;">
                  <?php foreach (array_slice($alert['findings'], 0, 5) as $f) : ?>
                    <li><?php echo esc_html($f['label'] ?? $f['type']); ?></li>
                  <?php endforeach; ?>
                  <?php if (count($alert['findings']) > 5) : ?>
                    <li style="color:#94a3b8;">
                      <?php printf(
                          __('+ %d more finding(s)', 'bot-eraser'),
                          count($alert['findings']) - 5
                      ); ?>
                    </li>
                  <?php endif; ?>
                </ul>
              </div>
              <button class="boteraser-dismiss-one" data-idx="<?php echo (int) $idx; ?>"
                  style="background:none;border:none;cursor:pointer;font-size:18px;color:#94a3b8;
                         line-height:1;padding:0;flex-shrink:0;" title="<?php esc_attr_e('Hide from popup', 'bot-eraser'); ?>">
                &times;
              </button>
            </div>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Footer actions -->
        <div style="padding:16px 28px;border-top:1px solid #f1f5f9;background:#fafbfc;
                    display:flex;gap:10px;flex-shrink:0;flex-wrap:wrap;">
          <button id="boteraser-go-scanner"
             style="flex:1;min-width:140px;text-align:center;padding:10px 20px;border-radius:8px;border:none;
                    background:#dc2626;color:#fff;cursor:pointer;font-size:14px;font-weight:600;">
            <?php _e('Open Scanner', 'bot-eraser'); ?>
          </button>
          <?php if ($has_quarantined): ?>
            <button id="boteraser-go-quarantine"
               style="flex:1;min-width:140px;text-align:center;padding:10px 20px;border-radius:8px;border:none;
                      background:#0f766e;color:#fff;cursor:pointer;font-size:14px;font-weight:600;">
              &#128274; <?php _e('View Quarantine', 'bot-eraser'); ?>
            </button>
          <?php endif; ?>
          <button id="boteraser-dismiss-all-alerts"
              style="flex:1;min-width:120px;padding:10px 20px;border-radius:8px;border:1px solid #e2e8f0;
                     background:#fff;color:#475569;font-size:14px;font-weight:500;cursor:pointer;">
            <?php _e('Hide All', 'bot-eraser'); ?>
          </button>
        </div>

      </div>
    </div>

    <script>
    (function($) {
        var nonce         = <?php echo wp_json_encode($nonce); ?>;
        var overlay       = $('#boteraser-upload-alert-overlay');
        var alertTimes    = <?php echo wp_json_encode($alert_times); ?>;
        var scannerUrl    = <?php echo wp_json_encode($scanner_url); ?>;
        var quarantineUrl = <?php echo wp_json_encode(admin_url('admin.php?page=bot-eraser-quarantine')); ?>;

        function navigateAfterDismiss(url) {
            $.post(ajaxurl, {
                action : 'boteraser_hide_all_popup_alerts',
                nonce  : nonce
            }).always(function() {
                overlay.fadeOut(150, function() {
                    overlay.remove();
                    window.location.href = url;
                });
            });
        }

        function refreshList() {
            var items = overlay.find('.boteraser-alert-item');
            if (items.length === 0) {
                overlay.fadeOut(200, function() { overlay.remove(); });
            }
        }

        // Hide single alert from popup (does NOT delete from Upload Alerts tab)
        overlay.on('click', '.boteraser-dismiss-one', function() {
            var btn  = $(this);
            var item = btn.closest('.boteraser-alert-item');
            var idx  = parseInt(btn.data('idx'), 10);
            var time = alertTimes[idx] || 0;

            $.post(ajaxurl, {
                action    : 'boteraser_hide_popup_alert',
                nonce     : nonce,
                idx       : idx,
                alert_time: time
            }).always(function() {
                item.fadeOut(150, function() {
                    $(this).remove();
                    overlay.find('.boteraser-alert-item').each(function(i) {
                        $(this).attr('data-idx', i);
                        $(this).find('[data-idx]').attr('data-idx', i);
                    });
                    refreshList();
                });
            });
        });

        // Open Scanner — dismiss popup then redirect
        $('#boteraser-go-scanner').on('click', function() {
            navigateAfterDismiss(scannerUrl);
        });

        // View Quarantine — dismiss popup then redirect
        $('#boteraser-go-quarantine').on('click', function() {
            navigateAfterDismiss(quarantineUrl);
        });

        // Hide all from popup (does NOT delete from Upload Alerts tab)
        $('#boteraser-dismiss-all-alerts').on('click', function() {
            $.post(ajaxurl, {
                action : 'boteraser_hide_all_popup_alerts',
                nonce  : nonce
            }).always(function() {
                overlay.fadeOut(200, function() { overlay.remove(); });
            });
        });
    })(jQuery);
    </script>
    <?php
}
add_action('admin_footer', 'boteraser_render_upload_alert_popup');
