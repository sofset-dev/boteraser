<?php


if (!defined('ABSPATH')) exit;

function boteraser_scan_database() {
    global $wpdb;
    $findings = array();

    $cap_key = $wpdb->prefix . 'capabilities';
    $admin_users = $wpdb->get_results($wpdb->prepare(
        "SELECT u.ID, u.user_login, u.user_email, u.user_registered
         FROM {$wpdb->users} u
         INNER JOIN {$wpdb->usermeta} m
                 ON m.user_id = u.ID AND m.meta_key = %s
         WHERE m.meta_value LIKE %s
           AND u.user_registered > DATE_SUB(NOW(), INTERVAL 7 DAY)",
        $cap_key,
        '%administrator%'
    ));

    if (is_array($admin_users)) {
        foreach ($admin_users as $u) {
            $sessions = get_user_meta($u->ID, 'session_tokens', true);
            $has_session = !empty($sessions);
            $post_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                 WHERE post_author = %d AND post_status = 'publish'",
                $u->ID
            ));

            $login = $u->user_login;
            $is_short  = (strlen($login) < 4);
            $is_typical_malware_name = (bool) preg_match(
                '/^(adm|wpadm|wp_user|backup|root|test|user[0-9]+|wpsupport|support[0-9]+)$/i',
                $login
            );

            if (!$has_session && $post_count === 0 && ($is_short || $is_typical_malware_name)) {
                $findings[] = array(
                    'file'     => 'wp_users: ' . $login,
                    'findings' => array(array(
                        'type'    => 'db_suspicious_admin',
                        'label'   => 'Recently created administrator with no activity',
                        'score'   => 90,
                        'details' => "Login: {$login}, registered: {$u->user_registered}, no logins, no posts",
                    )),
                    'ext'  => 'db',
                    'size' => 0,
                );
            }
        }
    }

    $server_name = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '';
    if ($server_name && !defined('WP_CLI')) {
        $current_host = strtolower(preg_replace('/^www\./', '', $server_name));

        foreach (array('siteurl', 'home') as $opt) {
            $val = get_option($opt);
            if (!$val) continue;
            $host = parse_url($val, PHP_URL_HOST);
            if (!$host) continue;
            $host = strtolower(preg_replace('/^www\./', '', $host));
            if ($host !== $current_host && $host !== 'localhost') {

                $cur_parts = explode('.', $current_host);
                $opt_parts = explode('.', $host);
                $cur_root  = count($cur_parts) >= 2 ? $cur_parts[count($cur_parts)-2] : $current_host;
                $opt_root  = count($opt_parts) >= 2 ? $opt_parts[count($opt_parts)-2] : $host;

                if ($cur_root !== $opt_root) {
                    $findings[] = array(
                        'file'     => 'wp_options: ' . $opt,
                        'findings' => array(array(
                            'type'    => 'db_url_mismatch',
                            'label'   => 'Site URL points to a different domain than the current request',
                            'score'   => 85,
                            'details' => "{$opt} = {$val}, request host = {$server_name}",
                        )),
                        'ext'  => 'db',
                        'size' => 0,
                    );
                }
            }
        }
    }

    return $findings;
}
