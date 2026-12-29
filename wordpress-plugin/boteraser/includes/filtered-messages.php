<?php


if (!defined('ABSPATH')) {
    exit;
}

const BOT_ERASER_SPAM_META = 'be_spam_decision';

function bot_eraser_spam_decision_remember(string $decision): void {
    $GLOBALS['bot_eraser_spam_pending_decision'] = $decision;
}

function bot_eraser_spam_decision_store($comment_id) {
    $decision = $GLOBALS['bot_eraser_spam_pending_decision'] ?? '';
    $pct = $GLOBALS['bot_eraser_spam_pending_pct'] ?? null;
    unset($GLOBALS['bot_eraser_spam_pending_decision'], $GLOBALS['bot_eraser_spam_pending_pct']);
    if (in_array($decision, ['block', 'moderate'], true)) {
        add_comment_meta((int) $comment_id, BOT_ERASER_SPAM_META, $decision, true);
        if ($pct !== null) {
            add_comment_meta((int) $comment_id, 'be_spam_score', (int) $pct, true);
        }
        if ($decision === 'block' && bot_eraser_spam_autodelete_days() === -1) {
            $GLOBALS['bot_eraser_spam_delete_now'][] = (int) $comment_id;
        }
    }
}
add_action('comment_post', 'bot_eraser_spam_decision_store', 10, 1);

function bot_eraser_spam_comment_action_handler() {
    $id = isset($_GET['comment_id']) ? (int) $_GET['comment_id'] : 0;
    $do = isset($_GET['do']) ? sanitize_key($_GET['do']) : '';
    if (!current_user_can('manage_options') || !in_array($do, ['approve', 'delete'], true) || $id <= 0) {
        wp_die(esc_html__('Not allowed.', 'bot-eraser'), '', ['response' => 403]);
    }
    check_admin_referer('be_spam_comment_' . $do . '_' . $id);

    if (get_comment_meta($id, BOT_ERASER_SPAM_META, true) === '') {
        wp_die(esc_html__('Not a Boteraser comment.', 'bot-eraser'), '', ['response' => 400]);
    }
    if ($do === 'approve') {
        wp_set_comment_status($id, 'approve');
    } else {
        wp_delete_comment($id, true);
    }
    wp_safe_redirect(add_query_arg(['page' => 'bot-eraser-filtered-messages', 'be_done' => $do], admin_url('admin.php')));
    exit;
}
add_action('admin_post_be_spam_comment', 'bot_eraser_spam_comment_action_handler');

function bot_eraser_render_spam_comments() {
    try {
        $view = isset($_GET['view']) ? sanitize_key($_GET['view']) : 'all';
        if (!in_array($view, ['all', 'spam', 'held'], true)) {
            $view = 'all';
        }
        $per_page     = isset($_GET['per_page']) && in_array((int) $_GET['per_page'], [10, 20, 50, 100], true) ? (int) $_GET['per_page'] : 10;
        $current_page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $done         = isset($_GET['be_done']) ? sanitize_key($_GET['be_done']) : '';

        $base = ['meta_key' => BOT_ERASER_SPAM_META];
        $statuses = ['all' => ['spam', 'hold'], 'spam' => ['spam'], 'held' => ['hold']][$view];
        $count = function (array $status) use ($base) {
            return (int) get_comments($base + ['status' => $status, 'count' => true]);
        };
        $count_forms = function (string $decision) {
            return count(get_posts([
                'post_type'   => BOT_ERASER_SPAM_FORM_CPT,
                'post_status' => 'private',
                'numberposts' => -1,
                'fields'      => 'ids',
                'meta_key'    => 'be_form_decision',
                'meta_value'  => $decision,
            ]));
        };
        $c_spam = $count(['spam']);
        $c_held = $count(['hold']);
        $n_spam = $c_spam + $count_forms('block');
        $n_held = $c_held + $count_forms('moderate');
        $total  = $view === 'spam' ? $c_spam : ($view === 'held' ? $c_held : $c_spam + $c_held);
        $total_pages = max(1, (int) ceil($total / $per_page));
        $current_page = min($current_page, $total_pages);

        $comments = get_comments($base + [
            'status'  => $statuses,
            'number'  => $per_page,
            'offset'  => ($current_page - 1) * $per_page,
            'orderby' => 'comment_date_gmt',
            'order'   => 'DESC',
        ]);

        $tab = function (string $key, string $label, int $n) use ($view) {
            $url = add_query_arg(['page' => 'bot-eraser-filtered-messages', 'view' => $key], admin_url('admin.php'));
            return sprintf(
                '<a href="%s" class="boteraser-btn %s boteraser-btn-sm">%s (%s)</a> ',
                esc_url($url),
                $view === $key ? 'boteraser-btn-primary' : 'boteraser-btn-secondary',
                esc_html($label),
                esc_html(number_format_i18n($n))
            );
        };

        $n_comments = $c_spam + $c_held;
        $n_forms    = ($n_spam + $n_held) - $n_comments;
        $latest_ts  = 0;
        $last_comment = get_comments($base + ['status' => ['spam', 'hold'], 'number' => 1, 'orderby' => 'comment_date_gmt', 'order' => 'DESC']);
        if ($last_comment) {
            $latest_ts = (int) strtotime($last_comment[0]->comment_date_gmt . ' UTC');
        }
        $last_form = get_posts(['post_type' => BOT_ERASER_SPAM_FORM_CPT, 'post_status' => 'private', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC']);
        if ($last_form) {
            $latest_ts = max($latest_ts, (int) strtotime($last_form[0]->post_date_gmt . ' UTC'));
        }
        $aside_rows = '';
        foreach (array(
            __('Sent to Spam', 'bot-eraser')       => $n_spam,
            __('Held for approval', 'bot-eraser')  => $n_held,
            __('Comments', 'bot-eraser')           => $n_comments,
            __('Form messages', 'bot-eraser')      => $n_forms,
        ) as $label => $value) {
            $aside_rows .= sprintf(
                '<li class="boteraser-hero-aside-item"><span class="boteraser-hero-aside-item-key">%s</span><span class="boteraser-hero-aside-item-val">%s</span></li>',
                esc_html($label),
                esc_html(number_format_i18n($value))
            );
        }
        $total_filtered = $n_spam + $n_held;
        $filtered_aside = sprintf(
            '<div class="boteraser-hero-aside boteraser-hero-aside-list"><p class="boteraser-hero-aside-eyebrow">%s</p><h3 class="boteraser-hero-aside-title">%s</h3><ul class="boteraser-hero-aside-items">%s</ul><p class="boteraser-hero-aside-foot %s">%s</p></div>',
            esc_html__('Caught by the server', 'bot-eraser'),
            esc_html(sprintf(_n('%s filtered message total', '%s filtered messages total', $total_filtered, 'bot-eraser'), number_format_i18n($total_filtered))),
            $aside_rows,
            $latest_ts ? '' : 'is-placeholder',
            $latest_ts
                ? esc_html(sprintf(__('Latest: %s ago', 'bot-eraser'), human_time_diff($latest_ts)))
                : '·'
        );
        ?>
        <div class="wrap boteraser-wrap">
            <?php bot_eraser_render_page_header(array(
                'variant'  => 'standard',
                'title'    => __('Filtered Messages', 'bot-eraser'),
                'subtitle' => __('Comments and form messages the Boteraser server sent to Spam or held for approval. Restore anything that was caught by mistake.', 'bot-eraser'),
                'aside'    => $filtered_aside,
            )); ?>

            <?php if ($done === 'approve' || $done === 'delete' || $done === 'restore'): ?>
                <div class="boteraser-notice success">
                    <?php echo bot_eraser_icon('check-circle'); ?>
                    <div class="boteraser-notice-content">
                        <p class="boteraser-notice-message"><?php echo $done === 'approve' ? esc_html__('Comment approved.', 'bot-eraser') : ($done === 'restore' ? esc_html__('Message sent to your admin email.', 'bot-eraser') : esc_html__('Deleted.', 'bot-eraser')); ?></p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="boteraser-card">
                <p class="boteraser-card-intro" style="margin:0;padding:16px 20px 14px;font-size:13px;color:#6b7280;">
                    <?php esc_html_e('Genuine comment or message caught by mistake? Click Not spam (comments) or Send to me (form messages) to restore it. Held items need your decision: Approve or Delete.', 'bot-eraser'); ?>
                </p>
                <div class="boteraser-filter-bar">
                    <div class="boteraser-filter-group">
                        <?php echo $tab('all', __('All', 'bot-eraser'), $n_spam + $n_held) . $tab('spam', __('Sent to Spam', 'bot-eraser'), $n_spam) . $tab('held', __('Held for approval', 'bot-eraser'), $n_held); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                    </div>
                    <form method="get" style="margin:0 0 0 auto;display:flex;align-items:center;gap:8px;">
                        <input type="hidden" name="page" value="bot-eraser-filtered-messages">
                        <input type="hidden" name="view" value="<?php echo esc_attr($view); ?>">
                        <label for="per_page" class="boteraser-filter-label"><?php esc_html_e('Show:', 'bot-eraser'); ?></label>
                        <select name="per_page" id="per_page" class="boteraser-filter-select" onchange="this.form.submit()">
                            <?php foreach ([10, 20, 50, 100] as $opt): ?>
                                <option value="<?php echo (int) $opt; ?>" <?php selected($per_page, $opt); ?>><?php echo (int) $opt; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <?php if (!$comments): ?>
                    <p style="padding:16px 20px;color:var(--be-gray-500);"><?php esc_html_e('No comments here yet. Comments caught after this page was added will appear here.', 'bot-eraser'); ?></p>
                <?php else: ?>
                    <div class="boteraser-table-wrapper">
                        <table class="boteraser-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Date', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Author', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Comment', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Post', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Spam score', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Result', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Actions', 'bot-eraser'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($comments as $c):
                                $cid     = (int) $c->comment_ID;
                                $is_spam = $c->comment_approved === 'spam';
                                $approve = wp_nonce_url(add_query_arg(['action' => 'be_spam_comment', 'do' => 'approve', 'comment_id' => $cid], admin_url('admin-post.php')), 'be_spam_comment_approve_' . $cid);
                                $delete  = wp_nonce_url(add_query_arg(['action' => 'be_spam_comment', 'do' => 'delete', 'comment_id' => $cid], admin_url('admin-post.php')), 'be_spam_comment_delete_' . $cid);
                                ?>
                                <tr>
                                    <td><?php echo esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), get_date_from_gmt($c->comment_date_gmt), true)); ?></td>
                                    <td>
                                        <strong><?php echo esc_html($c->comment_author); ?></strong><br>
                                        <span style="font-size:12px;color:var(--be-gray-500);"><?php echo esc_html($c->comment_author_email); ?></span>
                                    </td>
                                    <td style="max-width:420px;"><?php echo esc_html(wp_trim_words(wp_strip_all_tags($c->comment_content), 30, '…')); ?></td>
                                    <td><a href="<?php echo esc_url(get_permalink((int) $c->comment_post_ID)); ?>" target="_blank" rel="noopener"><?php echo esc_html(wp_trim_words(get_the_title((int) $c->comment_post_ID), 6, '…')); ?></a></td>
                                    <?php $sc = get_comment_meta($cid, 'be_spam_score', true); ?>
                                    <td><?php echo $sc === '' ? '&mdash;' : esc_html((int) $sc . '%'); ?></td>
                                    <td>
                                        <span class="boteraser-status-badge <?php echo $is_spam ? 'error' : 'warning'; ?>"><?php echo $is_spam ? esc_html__('Spam', 'bot-eraser') : esc_html__('Held', 'bot-eraser'); ?></span>
                                    </td>
                                    <td>
                                        <a href="<?php echo esc_url($approve); ?>" class="boteraser-btn boteraser-btn-secondary boteraser-btn-sm"><?php echo $is_spam ? esc_html__('Not spam', 'bot-eraser') : esc_html__('Approve', 'bot-eraser'); ?></a>
                                        <a href="<?php echo esc_url($delete); ?>" class="boteraser-btn boteraser-btn-secondary boteraser-btn-sm" onclick="return confirm('<?php echo esc_js(__('Delete this comment permanently?', 'bot-eraser')); ?>');"><?php esc_html_e('Delete', 'bot-eraser'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages > 1): ?>
                        <div class="boteraser-pagination">
                            <div class="boteraser-pagination-info">
                                <?php printf(
                                    esc_html__('Showing %s - %s of %s entries', 'bot-eraser'),
                                    esc_html(number_format_i18n(($current_page - 1) * $per_page + 1)),
                                    esc_html(number_format_i18n(min($current_page * $per_page, $total))),
                                    esc_html(number_format_i18n($total))
                                ); ?>
                            </div>
                            <div class="boteraser-pagination-links">
                                <?php echo paginate_links(array( // phpcs:ignore WordPress.Security.EscapeOutput
                                    'base'      => add_query_arg(array('paged' => '%#%', 'view' => $view, 'per_page' => $per_page)),
                                    'format'    => '',
                                    'prev_text' => '&laquo;',
                                    'next_text' => '&raquo;',
                                    'total'     => $total_pages,
                                    'current'   => $current_page,
                                )); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php
            $form_args = ['post_type' => BOT_ERASER_SPAM_FORM_CPT, 'post_status' => 'private', 'posts_per_page' => $per_page, 'orderby' => 'date', 'order' => 'DESC'];
            if ($view === 'spam') {
                $form_args += ['meta_key' => 'be_form_decision', 'meta_value' => 'block'];
            } elseif ($view === 'held') {
                $form_args += ['meta_key' => 'be_form_decision', 'meta_value' => 'moderate'];
            }
            $form_page = isset($_GET['fpaged']) ? max(1, (int) $_GET['fpaged']) : 1;
            $form_query = new WP_Query($form_args + ['paged' => $form_page]);
            $form_total = (int) $form_query->found_posts;
            $form_pages = max(1, (int) $form_query->max_num_pages);
            if ($form_page > $form_pages) {
                $form_page  = $form_pages;
                $form_query = new WP_Query($form_args + ['paged' => $form_page]);
            }
            $forms = $form_query->posts;
            ?>
            <div class="boteraser-card" style="margin-top:20px;">
                <div class="boteraser-filter-bar"><strong><?php esc_html_e('Form submissions', 'bot-eraser'); ?></strong></div>
                <?php if (!$forms): ?>
                    <p style="padding:16px 20px;color:var(--be-gray-500);"><?php esc_html_e('No form submissions caught yet. Messages from your contact forms that are stopped as spam appear here; no email is sent for them.', 'bot-eraser'); ?></p>
                <?php else: ?>
                    <div class="boteraser-table-wrapper">
                        <table class="boteraser-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Date', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Sender', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Message', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Form', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Spam score', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Result', 'bot-eraser'); ?></th>
                                    <th><?php esc_html_e('Actions', 'bot-eraser'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($forms as $fp):
                                $fid  = (int) $fp->ID;
                                $dec  = (string) get_post_meta($fid, 'be_form_decision', true);
                                $mail = (string) get_post_meta($fid, 'be_form_email', true);
                                $del  = wp_nonce_url(add_query_arg(['action' => 'be_spam_form', 'do' => 'delete', 'form_id' => $fid], admin_url('admin-post.php')), 'be_spam_form_delete_' . $fid);
                                $rest = wp_nonce_url(add_query_arg(['action' => 'be_spam_form', 'do' => 'restore', 'form_id' => $fid], admin_url('admin-post.php')), 'be_spam_form_restore_' . $fid);
                                ?>
                                <tr>
                                    <td><?php echo esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $fp->post_date, true)); ?></td>
                                    <td>
                                        <strong><?php echo esc_html((string) get_post_meta($fid, 'be_form_author', true)); ?></strong><br>
                                        <span style="font-size:12px;color:var(--be-gray-500);"><?php echo esc_html($mail); ?></span>
                                    </td>
                                    <td style="max-width:420px;"><?php echo esc_html(wp_trim_words($fp->post_content, 30, '…')); ?></td>
                                    <td><?php echo esc_html($fp->post_title); ?></td>
                                    <?php $fsc = get_post_meta($fid, 'be_form_score', true); ?>
                                    <td><?php echo $fsc === '' ? '&mdash;' : esc_html((int) $fsc . '%'); ?></td>
                                    <td><span class="boteraser-status-badge <?php echo $dec === 'block' ? 'error' : 'warning'; ?>"><?php echo $dec === 'block' ? esc_html__('Spam', 'bot-eraser') : esc_html__('Held', 'bot-eraser'); ?></span></td>
                                    <td>
                                        <a href="<?php echo esc_url($rest); ?>" class="boteraser-btn boteraser-btn-secondary boteraser-btn-sm"><?php esc_html_e('Send to me', 'bot-eraser'); ?></a>
                                        <?php if ($mail !== ''): ?><a href="<?php echo esc_url('mailto:' . $mail); ?>" class="boteraser-btn boteraser-btn-secondary boteraser-btn-sm"><?php esc_html_e('Reply', 'bot-eraser'); ?></a><?php endif; ?>
                                        <a href="<?php echo esc_url($del); ?>" class="boteraser-btn boteraser-btn-secondary boteraser-btn-sm" onclick="return confirm('<?php echo esc_js(__('Delete this message permanently?', 'bot-eraser')); ?>');"><?php esc_html_e('Delete', 'bot-eraser'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($form_pages > 1): ?>
                        <div class="boteraser-pagination">
                            <div class="boteraser-pagination-info">
                                <?php printf(
                                    esc_html__('Showing %s - %s of %s entries', 'bot-eraser'),
                                    esc_html(number_format_i18n(($form_page - 1) * $per_page + 1)),
                                    esc_html(number_format_i18n(min($form_page * $per_page, $form_total))),
                                    esc_html(number_format_i18n($form_total))
                                ); ?>
                            </div>
                            <div class="boteraser-pagination-links">
                                <?php echo paginate_links(array( // phpcs:ignore WordPress.Security.EscapeOutput
                                    'base'      => add_query_arg(array('fpaged' => '%#%', 'view' => $view, 'per_page' => $per_page, 'paged' => $current_page)),
                                    'format'    => '',
                                    'prev_text' => '&laquo;',
                                    'next_text' => '&raquo;',
                                    'total'     => $form_pages,
                                    'current'   => $form_page,
                                )); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    } catch (Throwable $e) {
        error_log('[BOTERASER_RENDER_CRASH] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        echo '<div class="wrap boteraser-wrap"><p>A temporary error occurred.</p></div>';
    }
}

function bot_eraser_spam_autodelete_days(): int {
    $d = (int) get_option('boteraser_spam_autodelete_days', 0);
    return in_array($d, [-1, 1, 7, 30, 90], true) ? $d : 0;
}

function bot_eraser_spam_purge() {
    $days = bot_eraser_spam_autodelete_days();
    if ($days === 0) {
        return;
    }
    $before = gmdate('Y-m-d H:i:s', $days === -1 ? time() : time() - $days * DAY_IN_SECONDS);
    $ids = get_comments([
        'status'     => 'spam',
        'meta_key'   => BOT_ERASER_SPAM_META,
        'date_query' => [['column' => 'comment_date_gmt', 'before' => $before]],
        'fields'     => 'ids',
        'number'     => 500,
    ]);
    foreach ($ids as $id) {
        wp_delete_comment((int) $id, true);
    }
    $forms = get_posts([
        'post_type'   => 'be_spam_form',
        'post_status' => 'private',
        'numberposts' => 500,
        'fields'      => 'ids',
        'date_query'  => [['column' => 'post_date_gmt', 'before' => $before]],
        'meta_key'    => 'be_form_decision',
        'meta_value'  => 'block',
    ]);
    foreach ($forms as $id) {
        wp_delete_post((int) $id, true);
    }
}
add_action('boteraser_spam_purge', 'bot_eraser_spam_purge');
add_action('init', function () {
    if (wp_get_schedule('boteraser_spam_purge') !== 'hourly') {
        wp_clear_scheduled_hook('boteraser_spam_purge');
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'boteraser_spam_purge');
    }
});

add_action('shutdown', function () {
    foreach ($GLOBALS['bot_eraser_spam_delete_now'] ?? [] as $id) {
        wp_delete_comment((int) $id, true);
    }
});
