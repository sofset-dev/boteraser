<?php


if (!defined('ABSPATH')) {
    exit;
}

const BOT_ERASER_CG_FIELD       = 'be_cg';
const BOT_ERASER_CG_MAX_SECONDS = DAY_IN_SECONDS;

function bot_eraser_cg_is_enabled() {
    return (bool) get_option('boteraser_comment_guard', 1);
}

function bot_eraser_cg_sign($ts, $post_id) {
    return substr(hash_hmac('sha256', $ts . '|' . $post_id, wp_salt('nonce') . 'be_cg'), 0, 32);
}

function bot_eraser_cg_make_stamp($post_id) {
    $ts = time();
    return $ts . '.' . (int) $post_id . '.' . bot_eraser_cg_sign($ts, (int) $post_id);
}

function bot_eraser_cg_check_stamp($stamp, $post_id) {
    if (!is_string($stamp) || $stamp === '') return 'missing';
    $parts = explode('.', $stamp);
    if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) return 'malformed';
    list($ts, $pid, $sig) = $parts;
    if (!hash_equals(bot_eraser_cg_sign((int) $ts, (int) $pid), $sig)) return 'bad_signature';
    if ((int) $pid !== (int) $post_id) return 'wrong_post';
    if (time() - (int) $ts > BOT_ERASER_CG_MAX_SECONDS) return 'expired';
    return '';
}

function bot_eraser_cg_render_field($post_id = null) {
    if (!bot_eraser_cg_is_enabled()) return;
    $post_id = $post_id ? (int) $post_id : (int) get_the_ID();
    if (!$post_id) return;

    echo '<input type="hidden" name="' . esc_attr(BOT_ERASER_CG_FIELD) . '" value="' . esc_attr(bot_eraser_cg_make_stamp($post_id)) . '">';
    ?>
<script>
(function(){
    var f = document.currentScript && document.currentScript.closest('form');
    if (!f) return;
    var done = false;
    f.addEventListener('focusin', function(){
        if (done) return;
        done = true;
        var b = new FormData();
        b.append('action', 'boteraser_cg_stamp');
        b.append('post_id', '<?php echo (int) $post_id; ?>');
        fetch('<?php echo esc_js(admin_url('admin-ajax.php')); ?>', {method: 'POST', body: b, credentials: 'same-origin'})
            .then(function(r){ return r.json(); })
            .then(function(j){
                if (j && j.success && j.data && j.data.stamp) {
                    f.querySelector('input[name="<?php echo esc_js(BOT_ERASER_CG_FIELD); ?>"]').value = j.data.stamp;
                }
            })
            .catch(function(){});
    });
})();
</script>
    <?php
}
add_action('comment_form', 'bot_eraser_cg_render_field');

function bot_eraser_cg_ajax_stamp() {
    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
    if (!$post_id || !comments_open($post_id)) {
        wp_send_json_error('closed', 400);
    }
    nocache_headers();
    wp_send_json_success(array('stamp' => bot_eraser_cg_make_stamp($post_id)));
}
add_action('wp_ajax_boteraser_cg_stamp', 'bot_eraser_cg_ajax_stamp');
add_action('wp_ajax_nopriv_boteraser_cg_stamp', 'bot_eraser_cg_ajax_stamp');
