<?php


if (!defined('ABSPATH')) {
    exit;
}

define('BOT_ERASER_SPAM_URL', 'https://user.boteraser.com/srv/spam-score.php');

const BOT_ERASER_SPAM_FIELD_HP     = 'be_sx';
const BOT_ERASER_SPAM_FIELD_CLIENT = 'be_sg';
const BOT_ERASER_SPAM_RATE_WINDOW  = 120;
const BOT_ERASER_SPAM_LEVELS       = ['low', 'medium', 'high'];

function bot_eraser_spam_sensitivity(): string {
    $v = (string) get_option('boteraser_spam_sensitivity', 'medium');
    return in_array($v, BOT_ERASER_SPAM_LEVELS, true) ? $v : 'medium';
}

function bot_eraser_spam_render_fields() {
    if (!bot_eraser_cg_is_enabled()) return;

    echo '<div style="position:absolute!important;left:-9999px!important;top:-9999px!important;height:1px;width:1px;overflow:hidden;" aria-hidden="true">';
    echo '<input type="text" name="' . esc_attr(BOT_ERASER_SPAM_FIELD_HP) . '" value="" autocomplete="off" tabindex="-1" aria-hidden="true">';
    echo '</div>';
    echo '<input type="hidden" name="' . esc_attr(BOT_ERASER_SPAM_FIELD_CLIENT) . '" value="">';

    wp_enqueue_script(
        'bot-eraser-spam-guard',
        BOT_ERASER_PLUGIN_URL . 'assets/js/spam-guard.js',
        [],
        BOT_ERASER_VERSION,
        true
    );
}
add_action('comment_form', 'bot_eraser_spam_render_fields', 20);

function bot_eraser_spam_rate_hit(string $ip, int $window): int {
    $window = max(1, $window);
    $key    = 'be_sp_r_' . md5($ip) . '_' . intdiv(time(), $window);
    if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
        wp_cache_add($key, 0, 'boteraser_sp', $window);
        $count = wp_cache_incr($key, 1, 'boteraser_sp');
        if ($count !== false) {
            return (int) $count;
        }
    }
    $count = (int) get_transient($key) + 1;
    set_transient($key, $count, $window);
    return $count;
}

function bot_eraser_spam_blacklist_hit(string $ip, string $ua): bool {
    if (!function_exists('bot_eraser_list_load')) {
        return false;
    }
    $wl = bot_eraser_list_load('whitelist');
    if ($wl && (bot_eraser_list_ip_match($wl, $ip) || bot_eraser_list_bot_match($wl, $ua))) {
        return false;
    }
    foreach (['blacklist_ips', 'blacklist'] as $name) {
        $c = bot_eraser_list_load($name);
        if ($c && bot_eraser_list_ip_match($c, $ip)) {
            return true;
        }
    }
    $c = bot_eraser_list_load('blacklist_bots');
    return (bool) ($c && bot_eraser_list_bot_match($c, $ua));
}

function bot_eraser_spam_token_state(string $stamp, int $post_id): array {
    $r = bot_eraser_cg_check_stamp($stamp, $post_id);
    if ($r === 'missing' || $r === 'expired') {
        return [$r, null];
    }
    if ($r !== '') {
        return ['invalid', null];
    }
    if (get_transient('be_sp_u_' . md5($stamp)) !== false) {
        return ['replay', null];
    }
    $ts = (int) explode('.', $stamp)[0];
    return ['ok', max(0, (time() - $ts) * 1000)];
}

function bot_eraser_spam_token_consume(string $stamp): void {
    set_transient('be_sp_u_' . md5($stamp), 1, BOT_ERASER_CG_MAX_SECONDS);
}

function bot_eraser_spam_form_status(int $post_id): string {
    $post = get_post($post_id);
    if (!$post || $post->post_status === 'trash') {
        return 'archived';
    }
    $days = (int) get_option('close_comments_for_old_posts') ? (int) get_option('close_comments_days_old') : 0;
    if ($days > 0 && $post->comment_status === 'open'
        && strtotime($post->post_date_gmt . ' UTC') < time() - $days * DAY_IN_SECONDS) {
        return 'archived';
    }
    if (!comments_open($post_id)) {
        return 'closed';
    }
    if (post_password_required($post) || !in_array($post->post_status, ['publish', 'private'], true)) {
        return 'locked';
    }
    if (get_option('comment_registration') && !is_user_logged_in()) {
        return 'guests_denied';
    }
    return 'open';
}

function bot_eraser_spam_dns_status(string $domain): string {
    if ($domain === '' || !function_exists('checkdnsrr')) {
        return 'unknown';
    }
    if (in_array($domain, ['gmail.com', 'outlook.com', 'hotmail.com', 'yahoo.com', 'icloud.com', 'proton.me', 'protonmail.com'], true)) {
        return 'ok';
    }
    $key    = 'be_sp_dns_' . md5($domain);
    $cached = get_transient($key);
    if ($cached === 'ok' || $cached === 'fail') {
        return $cached;
    }
    $d  = $domain . '.';
    $ok = checkdnsrr($d, 'MX') || checkdnsrr($d, 'A') || checkdnsrr($d, 'AAAA');
    set_transient($key, $ok ? 'ok' : 'fail', $ok ? 12 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS);
    return $ok ? 'ok' : 'fail';
}

function bot_eraser_spam_request_decision(array $signals, string $sensitivity): string {
    unset($GLOBALS['bot_eraser_spam_last_pct']);
    $api_key = (string) get_option('bot_eraser_api_key', '');
    if ($api_key === '') {
        return 'moderate';
    }
    $response = wp_remote_post(BOT_ERASER_SPAM_URL, [
        'body'    => [
            'site_key'    => $api_key,
            'sensitivity' => $sensitivity,
            'ts'          => time(),
            'nonce'       => bin2hex(random_bytes(8)),
            'signals'     => $signals,
        ],
        'timeout' => 2,
        'headers' => ['X-Api-Key' => $api_key],
    ]);
    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        return 'moderate';
    }
    $body     = json_decode((string) wp_remote_retrieve_body($response), true);
    $decision = is_array($body) ? (string) ($body['decision'] ?? '') : '';
    if (is_array($body) && isset($body['score']) && is_numeric($body['score'])) {
        $GLOBALS['bot_eraser_spam_last_pct'] = max(0, min(100, (int) $body['score']));
    }
    return in_array($decision, ['allow', 'moderate', 'block'], true) ? $decision : 'moderate';
}

function bot_eraser_spam_daily_record(string $decision): void {
    $idx = ['allow' => 0, 'moderate' => 1, 'block' => 2][$decision] ?? null;
    if ($idx === null) {
        return;
    }
    $daily = get_option('boteraser_spam_daily', []);
    if (!is_array($daily)) {
        $daily = [];
    }
    $today = wp_date('Y-m-d');
    $row   = isset($daily[$today]) && is_array($daily[$today]) ? array_map('intval', $daily[$today]) + [0, 0, 0] : [0, 0, 0];
    $row[$idx]++;
    $daily[$today] = array_slice($row, 0, 3);
    ksort($daily);
    update_option('boteraser_spam_daily', array_slice($daily, -30, 30, true), false);
}

function bot_eraser_spam_stats(int $days): array {
    $daily = get_option('boteraser_spam_daily', []);
    $daily = is_array($daily) ? $daily : [];
    $out   = ['allow' => 0, 'moderate' => 0, 'block' => 0, 'series' => []];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d   = wp_date('Y-m-d', time() - $i * DAY_IN_SECONDS);
        $row = isset($daily[$d]) && is_array($daily[$d]) ? array_map('intval', $daily[$d]) + [0, 0, 0] : [0, 0, 0];
        $out['allow']    += $row[0];
        $out['moderate'] += $row[1];
        $out['block']    += $row[2];
        $out['series'][]  = [$d, $row[0], $row[1], $row[2]];
    }
    $out['total'] = $out['allow'] + $out['moderate'] + $out['block'];
    $out['ratio'] = $out['total'] > 0 ? round($out['block'] * 100 / $out['total'], 1) : 0;
    return $out;
}

function bot_eraser_spam_apply($approved, $commentdata) {
    if (is_wp_error($approved) || $approved === 'spam' || $approved === 'trash') return $approved;
    if (!bot_eraser_cg_is_enabled()) return $approved;

    if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'wp-comments-post.php') return $approved;
    if (!in_array($commentdata['comment_type'] ?? '', ['', 'comment', 'review'], true)) return $approved;
    if (current_user_can('moderate_comments')) return $approved;

    static $decisions = [];
    $dkey = md5(($commentdata['comment_post_ID'] ?? '') . '|' . ($commentdata['comment_author_email'] ?? '') . '|' . ($commentdata['comment_content'] ?? ''));
    if (isset($decisions[$dkey])) {
        return $decisions[$dkey] === 'block' ? 'spam' : ($decisions[$dkey] === 'moderate' ? 0 : $approved);
    }

    $post_id = (int) ($commentdata['comment_post_ID'] ?? 0);
    $ip      = bot_eraser_get_visitor_ip();
    $ua      = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $stamp   = isset($_POST[BOT_ERASER_CG_FIELD]) ? sanitize_text_field(wp_unslash($_POST[BOT_ERASER_CG_FIELD])) : '';
    $client  = isset($_POST[BOT_ERASER_SPAM_FIELD_CLIENT]) ? wp_unslash($_POST[BOT_ERASER_SPAM_FIELD_CLIENT]) : '';

    list($token, $age_ms) = bot_eraser_spam_token_state($stamp, $post_id);
    if ($token === 'ok') {
        bot_eraser_spam_token_consume($stamp);
    }

    $email = (string) ($commentdata['comment_author_email'] ?? '');
    $parts = $email !== '' ? bot_eraser_ss_email_parts($email) : null;

    $signals = bot_eraser_ss_build_signals([
        'content'       => (string) ($commentdata['comment_content'] ?? ''),
        'author'        => (string) ($commentdata['comment_author'] ?? ''),
        'email'         => $email,
        'url'           => (string) ($commentdata['comment_author_url'] ?? ''),
        'honeypot'      => !empty($_POST[BOT_ERASER_SPAM_FIELD_HP]),
        'client'        => is_string($client) ? $client : '',
        'token'         => $token,
        'token_age_ms'  => $age_ms,
        'rate_count'    => bot_eraser_spam_rate_hit($ip, BOT_ERASER_SPAM_RATE_WINDOW),
        'rate_window'   => BOT_ERASER_SPAM_RATE_WINDOW,
        'blacklist_hit' => bot_eraser_spam_blacklist_hit($ip, $ua),
        'form_status'   => bot_eraser_spam_form_status($post_id),
        'site_locale'   => get_locale(),
        'email_dns'     => $parts !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? bot_eraser_spam_dns_status($parts[1]) : 'unknown',
        'phrases'       => bot_eraser_spam_list_load('phrases'),
        'disposable'    => bot_eraser_spam_list_load('disposable'),
    ]);

    $decision = bot_eraser_spam_request_decision($signals, bot_eraser_spam_sensitivity());
    bot_eraser_spam_daily_record($decision);
    bot_eraser_spam_decision_remember($decision);
    $GLOBALS['bot_eraser_spam_pending_pct'] = $GLOBALS['bot_eraser_spam_last_pct'] ?? null;
    $decisions[$dkey] = $decision;

    if ($decision === 'block') {
        update_option('boteraser_cg_spam_count', (int) get_option('boteraser_cg_spam_count', 0) + 1, false);
        return 'spam';
    }
    return $decision === 'moderate' ? 0 : $approved;
}
add_filter('pre_comment_approved', 'bot_eraser_spam_apply', 99, 2);
