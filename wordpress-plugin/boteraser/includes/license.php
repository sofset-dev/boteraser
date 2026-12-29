<?php


if (!defined('ABSPATH')) {
    exit;
}

define('BOT_ERASER_LICENSE_HOST', 'user.boteraser.com');

function bot_eraser_license_messages(): array {
    return [
        'missing_key'            => __('Boteraser API key is missing. Enter your API key in the plugin settings.', 'bot-eraser'),
        'invalid_key'            => __('Boteraser API key is not valid. Check the API key in the plugin settings.', 'bot-eraser'),
        'key_suspended'          => __('Boteraser API key is suspended. Contact Boteraser support.', 'bot-eraser'),
        'key_cancelled'          => __('Boteraser API key has been cancelled. Create a new API key at https://user.boteraser.com.', 'bot-eraser'),
        'subscription_expired'   => __('Your Boteraser subscription has expired. Renew it at https://user.boteraser.com to restore protection.', 'bot-eraser'),
        'subscription_suspended' => __('Your Boteraser subscription is suspended. Check your billing at https://user.boteraser.com.', 'bot-eraser'),
    ];
}

function bot_eraser_license_set(string $reason, string $message): void {
    $current = bot_eraser_license_block();
    if ($current && $current['reason'] === $reason && $current['message'] === $message) {
        return;
    }

    $file = bot_eraser_license_block_path();
    wp_mkdir_p(dirname($file));
    $data = [
        'reason'  => $reason,
        'message' => $message,
        'since'   => $current['since'] ?? time(),
    ];
    if (@file_put_contents($file, '<?php return ' . var_export($data, true) . ';', LOCK_EX) === false) {
        error_log('Boteraser: failed to write ' . $file);
        return;
    }
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    error_log('Boteraser: protection disabled (' . $reason . ')');

    if (!$current || $current['reason'] !== $reason) {
        bot_eraser_license_email($reason, $message);
    }
}

function bot_eraser_license_email(string $reason, string $message, string $to = ''): bool {
    if ($to === '') {
        $to = (string) get_option('boteraser_notify_email', get_option('admin_email'));
    }
    if (!is_email($to)) {
        return false;
    }

    $site         = get_bloginfo('name') ?: get_bloginfo('url');
    $settings_url = admin_url('admin.php?page=bot-eraser');
    $account_url  = 'https://user.boteraser.com';

    $details = [
        'missing_key'            => [__('API key missing', 'bot-eraser'), __('Add API key', 'bot-eraser'), $settings_url, __('Open the Boteraser plugin settings and enter your API key.', 'bot-eraser')],
        'invalid_key'            => [__('API key not valid', 'bot-eraser'), __('Check API key', 'bot-eraser'), $settings_url, __('Copy your API key from your Boteraser account and enter it again in the plugin settings.', 'bot-eraser')],
        'key_suspended'          => [__('API key suspended', 'bot-eraser'), __('Contact support', 'bot-eraser'), 'https://user.boteraser.com/contact-us.php', __('Contact Boteraser support to have your API key reactivated.', 'bot-eraser')],
        'key_cancelled'          => [__('API key cancelled', 'bot-eraser'), __('Create new API key', 'bot-eraser'), $account_url, __('Create a new API key in your Boteraser account and enter it in the plugin settings.', 'bot-eraser')],
        'subscription_expired'   => [__('Subscription expired', 'bot-eraser'), __('Renew subscription', 'bot-eraser'), $account_url, __('Renew your subscription in your Boteraser account. No change is needed in WordPress.', 'bot-eraser')],
        'subscription_suspended' => [__('Subscription suspended', 'bot-eraser'), __('Check billing', 'bot-eraser'), $account_url, __('Check the billing details in your Boteraser account. No change is needed in WordPress.', 'bot-eraser')],
    ];
    [$label, $cta_label, $cta_url, $fix] = $details[$reason] ?? [$reason, __('Open settings', 'bot-eraser'), $settings_url, $message];

    $off  = '<span style="color:#dc2626;">' . esc_html__('Off', 'bot-eraser') . '</span>';
    $body = bot_eraser_mail_render([
        'tone'       => 'danger',
        'eyebrow'    => 'Protection Disabled',
        'title'      => $site,
        'banner'     => ['label' => $label, 'text' => $message],
        'intro'      => [esc_html__('The Boteraser server rejected this site\'s API key, so the plugin has switched itself off. Until this is fixed your site is not protected:', 'bot-eraser')],
        'rows_title' => __('Protection Status', 'bot-eraser'),
        'rows'       => [
            [__('Bot and IP blocking', 'bot-eraser'), $off],
            [__('WAF rules (SQL injection, XSS and other attacks)', 'bot-eraser'), $off],
            [__('Brute-force login protection', 'bot-eraser'), $off],
            [__('Malware and vulnerability scans', 'bot-eraser'), $off],
            [__('Threat list and WAF rule updates', 'bot-eraser'), $off],
        ],
        'after'      => ['<strong>' . esc_html__('How to restore protection:', 'bot-eraser') . '</strong> ' . esc_html($fix) . ' '
            . esc_html__('Protection switches back on automatically within an hour of the key being accepted again.', 'bot-eraser')],
        'cta'        => ['label' => $cta_label, 'url' => $cta_url],
    ]);

    $subject = sprintf('[%s] Boteraser protection is disabled — %s', $site, $label);
    return (bool) wp_mail($to, $subject, $body, ['Content-Type: text/html; charset=' . get_bloginfo('charset')]);
}

function bot_eraser_license_clear(): void {
    $file = bot_eraser_license_block_path();
    if (!is_file($file)) {
        return;
    }
    @unlink($file);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    wp_clear_scheduled_hook('bot_eraser_license_recheck');

    wp_schedule_single_event(time(), 'bot_eraser_list_sync_once');
    wp_schedule_single_event(time(), 'bot_eraser_waf_sync_once');
    error_log('Boteraser: API key accepted again, protection restored');
}

function bot_eraser_license_request_key($args): string {
    $body = is_array($args) ? ($args['body'] ?? null) : null;
    if (is_array($body)) {
        foreach (['api_key', 'site_key'] as $field) {
            if (isset($body[$field]) && is_string($body[$field]) && $body[$field] !== '') {
                return $body[$field];
            }
        }
    }
    $headers = is_array($args) ? ($args['headers'] ?? null) : null;
    if (is_array($headers)) {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'x-api-key' && is_string($value)) {
                return $value;
            }
        }
    }
    return '';
}

function bot_eraser_license_watch($response, $args, $url) {
    if (is_wp_error($response)
        || wp_parse_url($url, PHP_URL_HOST) !== BOT_ERASER_LICENSE_HOST
        || strpos((string) wp_parse_url($url, PHP_URL_PATH), '/srv/') !== 0) {
        return $response;
    }

    $api_key = (string) get_option('bot_eraser_api_key', '');
    if (wp_parse_url($url, PHP_URL_PATH) !== '/srv/api-verify.php'
        && ($api_key === '' || !hash_equals($api_key, bot_eraser_license_request_key($args)))) {
        return $response;
    }

    $reason   = (string) wp_remote_retrieve_header($response, 'x-boteraser-auth');
    $messages = bot_eraser_license_messages();

    if (isset($messages[$reason])) {
        $body    = json_decode((string) wp_remote_retrieve_body($response), true);
        $message = (is_array($body) && !empty($body['message']))
            ? substr(sanitize_text_field((string) $body['message']), 0, 300)
            : $messages[$reason];
        bot_eraser_license_set($reason, $message);
    } elseif (in_array((int) wp_remote_retrieve_response_code($response), [200, 304], true)) {
        bot_eraser_license_clear();
    }

    return $response;
}
add_filter('http_response', 'bot_eraser_license_watch', 10, 3);

function bot_eraser_license_notice(): void {
    $block = bot_eraser_license_block();
    if (!$block || !current_user_can('manage_options')) {
        return;
    }
    echo '<div class="notice notice-error"><p><strong>'
        . esc_html__('Boteraser protection is disabled.', 'bot-eraser')
        . '</strong> ' . esc_html((string) $block['message']) . '</p></div>';
}
add_action('admin_notices', 'bot_eraser_license_notice');

function bot_eraser_license_recheck(): void {
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key !== '') {
        bot_eraser_validate_api_key_with_server($api_key);
    }
}
add_action('bot_eraser_license_recheck', 'bot_eraser_license_recheck');

function bot_eraser_license_callback_file($callback): ?string {
    try {
        if ($callback instanceof Closure || (is_string($callback) && strpos($callback, '::') === false && function_exists($callback))) {
            return (new ReflectionFunction($callback))->getFileName() ?: null;
        }
        if (is_string($callback) && strpos($callback, '::') !== false) {
            return (new ReflectionMethod($callback))->getFileName() ?: null;
        }
        if (is_array($callback) && count($callback) === 2) {
            return (new ReflectionMethod($callback[0], $callback[1]))->getFileName() ?: null;
        }
    } catch (ReflectionException $e) {
        return null;
    }
    return null;
}

function bot_eraser_license_strip_hooks(): void {
    global $wp_filter;

    $plugin_dir = wp_normalize_path(BOT_ERASER_PLUGIN_DIR);
    $keep_hooks = ['http_response', 'cron_schedules', 'bot_eraser_license_recheck'];
    $keep_ajax  = ['admin-settings.php', 'log-handler.php', 'prepend-installer.php'];

    foreach ($wp_filter as $hook => $wp_hook) {
        if (in_array($hook, $keep_hooks, true)
            || strpos($hook, 'admin_') === 0
            || strpos($hook, 'network_admin_') === 0
            || strpos($hook, 'activate_') === 0
            || strpos($hook, 'deactivate_') === 0
            || strpos($hook, 'plugin_action_links') === 0) {
            continue;
        }
        $is_admin_ajax = strpos($hook, 'wp_ajax_') === 0 && strpos($hook, 'wp_ajax_nopriv_') !== 0;

        foreach ($wp_hook->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $cb) {
                $file = bot_eraser_license_callback_file($cb['function']);
                if ($file === null || strpos(wp_normalize_path($file), $plugin_dir) !== 0) {
                    continue;
                }
                if ($is_admin_ajax && in_array(basename($file), $keep_ajax, true)) {
                    continue;
                }
                remove_filter($hook, $cb['function'], $priority);
            }
        }
    }

    if (!wp_next_scheduled('bot_eraser_license_recheck')) {
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, 'bot_eraser_license_recheck');
    }
}
