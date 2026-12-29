<?php


if (!defined('ABSPATH')) {
    exit;
}

const BOT_ERASER_SPAM_FORM_CPT = 'be_spam_form';

function bot_eraser_spam_forms_register_type() {
    register_post_type(BOT_ERASER_SPAM_FORM_CPT, [
        'public'              => false,
        'show_ui'             => false,
        'exclude_from_search' => true,
        'supports'            => ['title', 'editor'],
        'rewrite'             => false,
        'query_var'           => false,
    ]);
}
add_action('init', 'bot_eraser_spam_forms_register_type');

function bot_eraser_spam_form_delete_handler() {
    $id = isset($_GET['form_id']) ? (int) $_GET['form_id'] : 0;
    if (!current_user_can('manage_options') || $id <= 0 || get_post_type($id) !== BOT_ERASER_SPAM_FORM_CPT) {
        wp_die(esc_html__('Not allowed.', 'bot-eraser'), '', ['response' => 403]);
    }
    $do = isset($_GET['do']) ? sanitize_key($_GET['do']) : 'delete';
    if (!in_array($do, ['delete', 'restore'], true)) {
        wp_die(esc_html__('Not allowed.', 'bot-eraser'), '', ['response' => 400]);
    }
    check_admin_referer('be_spam_form_' . $do . '_' . $id);
    if ($do === 'restore') {
        $p     = get_post($id);
        $email = (string) get_post_meta($id, 'be_form_email', true);
        $name  = (string) get_post_meta($id, 'be_form_author', true);
        $head  = ['Content-Type: text/plain; charset=UTF-8'];
        if ($email !== '' && is_email($email)) {
            $head[] = 'Reply-To: ' . ($name !== '' ? str_replace(["\r", "\n", '"'], '', $name) . ' ' : '') . '<' . $email . '>';
        }
        $body = sprintf("Restored by you from Boteraser Filtered Messages.\n\nForm: %s\nFrom: %s <%s>\n\n%s", $p->post_title, $name, $email, $p->post_content);
        wp_mail(get_option('admin_email'), '[Restored] ' . $p->post_title, $body, $head);
    }
    wp_delete_post($id, true);
    wp_safe_redirect(add_query_arg(['page' => 'bot-eraser-filtered-messages', 'be_done' => $do === 'restore' ? 'restore' : 'delete'], admin_url('admin.php')));
    exit;
}
add_action('admin_post_be_spam_form', 'bot_eraser_spam_form_delete_handler');

function bot_eraser_spam_forms_hidden_fields($fields) {
    if (!bot_eraser_cg_is_enabled()) return $fields;
    $post_id = (int) get_the_ID();
    $fields[BOT_ERASER_SPAM_FIELD_CLIENT] = '';
    if ($post_id) {
        $fields[BOT_ERASER_CG_FIELD] = bot_eraser_cg_make_stamp($post_id);
    }
    return $fields;
}
add_filter('wpcf7_form_hidden_fields', 'bot_eraser_spam_forms_hidden_fields');

function bot_eraser_spam_forms_honeypot($html) {
    if (!bot_eraser_cg_is_enabled()) return $html;
    wp_enqueue_script('bot-eraser-spam-guard', BOT_ERASER_PLUGIN_URL . 'assets/js/spam-guard.js', [], BOT_ERASER_VERSION, true);
    wp_localize_script('bot-eraser-spam-guard', 'beSpamGuard', [
        'ajax'    => admin_url('admin-ajax.php'),
        'post_id' => (int) get_the_ID(),
    ]);
    return $html . '<div style="position:absolute!important;left:-9999px!important;top:-9999px!important;height:1px;width:1px;overflow:hidden;" aria-hidden="true"><input type="text" name="' . esc_attr(BOT_ERASER_SPAM_FIELD_HP) . '" value="" autocomplete="off" tabindex="-1" aria-hidden="true"></div>';
}
add_filter('wpcf7_form_elements', 'bot_eraser_spam_forms_honeypot');

function bot_eraser_spam_forms_check($spam, $submission = null) {
    if ($spam || !$submission || !bot_eraser_cg_is_enabled()) return $spam;
    if (current_user_can('moderate_comments')) return $spam;

    $posted = (array) $submission->get_posted_data();
    $form   = $submission->get_contact_form();
    $tags   = $form ? $form->scan_form_tags() : [];

    $content = $author = $email = $url = '';
    foreach ($tags as $tag) {
        $name = (string) $tag->name;
        $val  = isset($posted[$name]) ? $posted[$name] : '';
        $val  = is_array($val) ? implode(' ', array_map('strval', $val)) : (string) $val;
        $base = $tag->basetype;
        if ($base === 'textarea') {
            $content .= ($content === '' ? '' : "\n") . $val;
        } elseif ($base === 'email' && $email === '') {
            $email = $val;
        } elseif ($base === 'url' && $url === '') {
            $url = $val;
        } elseif ($base === 'text' && $author === '' && preg_match('/name/i', $name)) {
            $author = $val;
        } elseif ($base === 'text') {
            $content .= ($content === '' ? '' : "\n") . $val;
        }
    }

    $post_id = (int) ($_POST['_wpcf7_container_post'] ?? 0);
    $ip      = bot_eraser_get_visitor_ip();
    $ua      = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $stamp   = isset($_POST[BOT_ERASER_CG_FIELD]) ? sanitize_text_field(wp_unslash($_POST[BOT_ERASER_CG_FIELD])) : '';
    $client  = isset($_POST[BOT_ERASER_SPAM_FIELD_CLIENT]) ? wp_unslash($_POST[BOT_ERASER_SPAM_FIELD_CLIENT]) : '';

    list($token, $age_ms) = bot_eraser_spam_token_state($stamp, $post_id);
    if ($token === 'ok') {
        bot_eraser_spam_token_consume($stamp);
    }

    $parts = $email !== '' ? bot_eraser_ss_email_parts($email) : null;

    $signals = bot_eraser_ss_build_signals([
        'content'       => $content,
        'author'        => $author,
        'email'         => $email,
        'url'           => $url,
        'honeypot'      => !empty($_POST[BOT_ERASER_SPAM_FIELD_HP]),
        'client'        => is_string($client) ? $client : '',
        'token'         => $token,
        'token_age_ms'  => $age_ms,
        'rate_count'    => bot_eraser_spam_rate_hit($ip, BOT_ERASER_SPAM_RATE_WINDOW),
        'rate_window'   => BOT_ERASER_SPAM_RATE_WINDOW,
        'blacklist_hit' => bot_eraser_spam_blacklist_hit($ip, $ua),
        'form_status'   => 'open',
        'site_locale'   => get_locale(),
        'email_dns'     => $parts !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? bot_eraser_spam_dns_status($parts[1]) : 'unknown',
        'phrases'       => bot_eraser_spam_list_load('phrases'),
        'disposable'    => bot_eraser_spam_list_load('disposable'),
    ]);

    $decision = bot_eraser_spam_request_decision($signals, bot_eraser_spam_sensitivity());
    bot_eraser_spam_daily_record($decision);

    if ($decision === 'block' || $decision === 'moderate') {
        if ($decision === 'block') {
            update_option('boteraser_cg_spam_count', (int) get_option('boteraser_cg_spam_count', 0) + 1, false);
        }
        if ($decision === 'block' && bot_eraser_spam_autodelete_days() === -1) {
            return true;
        }
        $post_id = wp_insert_post([
            'post_type'    => BOT_ERASER_SPAM_FORM_CPT,
            'post_status'  => 'private',
            'post_title'   => wp_strip_all_tags($form ? $form->title() : 'Form'),
            'post_content' => wp_strip_all_tags($content),
        ]);
        if ($post_id && !is_wp_error($post_id)) {
            update_post_meta($post_id, 'be_form_decision', $decision);
            if (isset($GLOBALS['bot_eraser_spam_last_pct'])) {
                update_post_meta($post_id, 'be_form_score', (int) $GLOBALS['bot_eraser_spam_last_pct']);
            }
            update_post_meta($post_id, 'be_form_author', sanitize_text_field($author));
            update_post_meta($post_id, 'be_form_email', sanitize_email($email));
        }
        return true;
    }
    return $spam;
}
add_filter('wpcf7_spam', 'bot_eraser_spam_forms_check', 99, 2);

function bot_eraser_spam_forms_ajax_stamp() {
    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
    $post    = $post_id ? get_post($post_id) : null;
    if (!$post || $post->post_status !== 'publish') {
        wp_send_json_error('closed', 400);
    }
    nocache_headers();
    wp_send_json_success(['stamp' => bot_eraser_cg_make_stamp($post_id)]);
}
add_action('wp_ajax_boteraser_form_stamp', 'bot_eraser_spam_forms_ajax_stamp');
add_action('wp_ajax_nopriv_boteraser_form_stamp', 'bot_eraser_spam_forms_ajax_stamp');
