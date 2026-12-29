<?php


if (!defined('ABSPATH')) exit;

function boteraser_scan_cron_jobs() {
    $findings = array();

    if (!function_exists('_get_cron_array')) return $findings;
    $cron = _get_cron_array();
    if (!is_array($cron)) return $findings;

    $malicious_tokens = array(
        'eval', 'base64', 'shell_exec', 'shellexec',
        'passthru', 'proc_open', 'system_exec',
    );

    foreach ($cron as $timestamp => $hooks) {
        if (!is_array($hooks)) continue;

        foreach ($hooks as $hook => $events) {
            $hook_lc = strtolower($hook);
            $is_malicious_name = false;

            foreach ($malicious_tokens as $tok) {
                if (strpos($hook_lc, $tok) !== false) {
                    $is_malicious_name = true;
                    break;
                }
            }

            if (!$is_malicious_name && preg_match('/^[a-f0-9]{16,}$/i', $hook)) {
                $is_malicious_name = true;
            }

            if ($is_malicious_name) {
                $findings[] = array(
                    'file'     => 'WP-Cron',
                    'findings' => array(array(
                        'type'    => 'cron_suspicious_hook',
                        'label'   => 'Suspicious WP-Cron hook',
                        'score'   => 90,
                        'details' => "Hook: {$hook}, next run: " . date('Y-m-d H:i', (int) $timestamp),
                    )),
                    'ext'  => 'cron',
                    'size' => 0,
                );
            }
        }
    }

    return $findings;
}
