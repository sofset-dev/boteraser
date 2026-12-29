<?php


if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_mail_e($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function bot_eraser_mail_tone(string $tone): array {
    $tones = [
        'danger'  => ['#dc2626', '#fef2f2', '#b91c1c', '&#9888;'],
        'warning' => ['#d97706', '#fffbeb', '#b45309', '&#9888;'],
        'success' => ['#16a34a', '#f0fdf4', '#166534', '&#10003;'],
        'info'    => ['#6366f1', '#eef2ff', '#4338ca', '&#9432;'],
    ];
    return $tones[$tone] ?? $tones['info'];
}

function bot_eraser_mail_render(array $m): string {
    [$accent] = bot_eraser_mail_tone($m['tone'] ?? 'info');
    $p    = 'margin:0 0 14px;font-size:14px;line-height:1.6;color:#475569;';
    $cell = 'padding:0 36px 24px;';
    $out  = '';

    $out .= '<tr><td style="border-top:4px solid ' . $accent . ';padding:32px 36px 24px;text-align:left;">'
        . '<img src="https://boteraser.com/wp-content/plugins/boteraser/assets/images/logo-email.png" alt="Boteraser" style="display:block;width:130px;height:auto;margin-bottom:20px;">'
        . (!empty($m['eyebrow']) ? '<p style="margin:0 0 4px 0;font-size:11px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:#94a3b8;">' . bot_eraser_mail_e($m['eyebrow']) . '</p>' : '')
        . '<h1 style="margin:0 0 6px 0;font-size:22px;font-weight:700;color:#0f172a;">' . bot_eraser_mail_e($m['title']) . '</h1>'
        . '<p style="margin:0;font-size:13px;color:#94a3b8;">' . bot_eraser_mail_e($m['subtitle'] ?? date_i18n('d.m.Y H:i', time())) . '</p>'
        . '</td></tr>';

    if (!empty($m['banner'])) {
        [, $bg, $fg, $icon] = bot_eraser_mail_tone($m['banner']['tone'] ?? ($m['tone'] ?? 'info'));
        $out .= '<tr><td style="' . $cell . '">'
            . '<div style="padding:14px 18px;border-radius:10px;background:' . $bg . ';border:1px solid ' . $fg . '33;">'
            . '<span style="font-size:12px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:' . $fg . ';">' . $icon . '&nbsp;&nbsp;' . bot_eraser_mail_e($m['banner']['label']) . '</span>'
            . (!empty($m['banner']['text']) ? '<p style="margin:4px 0 0 0;font-size:13px;line-height:1.6;color:#475569;">' . bot_eraser_mail_e($m['banner']['text']) . '</p>' : '')
            . '</div></td></tr>';
    }

    $paragraphs = function (array $list) use ($p, $cell): string {
        if (!$list) {
            return '';
        }
        $html = '';
        foreach ($list as $para) {
            $html .= '<p style="' . $p . '">' . $para . '</p>';
        }
        return '<tr><td style="padding:0 36px 10px;">' . $html . '</td></tr>';
    };

    foreach ($m['blocks'] ?? [] as $html) {
        $out .= '<tr><td style="' . $cell . '">' . $html . '</td></tr>';
    }

    $out .= $paragraphs($m['intro'] ?? []);

    if (isset($m['code']) && $m['code'] !== '') {
        $out .= '<tr><td style="' . $cell . '">'
            . '<div style="border:1px solid #e2e8f0;border-radius:12px;padding:18px;background:#fafbfc;text-align:center;">'
            . '<p style="margin:0 0 6px;font-size:11px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:#94a3b8;">' . bot_eraser_mail_e($m['code_label'] ?? 'Your code') . '</p>'
            . '<p style="margin:0;font-size:32px;font-weight:800;letter-spacing:.3em;color:#1e293b;line-height:1.2;font-family:\'SFMono-Regular\',Consolas,\'Liberation Mono\',monospace;">' . bot_eraser_mail_e($m['code']) . '</p>'
            . '</div></td></tr>';
    }

    if (!empty($m['rows'])) {
        $rows = '';
        $last = count($m['rows']) - 1;
        foreach (array_values($m['rows']) as $i => [$label, $value]) {
            $bg     = $i % 2 ? 'background:#fafbfc;' : '';
            $border = $i === $last ? '' : 'border-bottom:1px solid #f1f5f9;';
            $rows  .= '<tr style="' . $bg . '"><td style="padding:10px 16px;font-size:13px;color:#64748b;' . $border . '">' . bot_eraser_mail_e($label) . '</td>'
                . '<td style="padding:10px 16px;font-size:13px;font-weight:700;color:#1e293b;text-align:right;' . $border . '">' . $value . '</td></tr>';
        }
        $out .= '<tr><td style="' . $cell . '">'
            . '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e8edf2;border-radius:10px;overflow:hidden;">'
            . (!empty($m['rows_title']) ? '<tr style="background:#f8fafc;"><td colspan="2" style="padding:10px 16px;font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#64748b;border-bottom:1px solid #e8edf2;">' . bot_eraser_mail_e($m['rows_title']) . '</td></tr>' : '')
            . $rows . '</table></td></tr>';
    }

    if (!empty($m['list'])) {
        $items = '';
        foreach ($m['list'] as $item) {
            $items .= '<li style="margin:0 0 6px;">' . bot_eraser_mail_e($item) . '</li>';
        }
        $out .= '<tr><td style="' . $cell . '">'
            . '<div style="border:1px solid #e2e8f0;border-radius:12px;padding:16px 18px;background:#fafbfc;">'
            . (!empty($m['list_title']) ? '<p style="margin:0 0 8px;font-size:11px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:#94a3b8;">' . bot_eraser_mail_e($m['list_title']) . '</p>' : '')
            . '<ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.6;color:#1e293b;">' . $items . '</ul>'
            . '</div></td></tr>';
    }

    $out .= $paragraphs($m['after'] ?? []);

    if (!empty($m['cta'])) {
        $url  = bot_eraser_mail_e($m['cta']['url']);
        $out .= '<tr><td style="padding:4px 36px 28px;">'
            . '<a href="' . $url . '" style="display:inline-block;padding:12px 28px;border-radius:8px;background:#6366f1;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;">' . bot_eraser_mail_e($m['cta']['label']) . '</a>'
            . (!empty($m['fallback']) ? '<p style="margin:14px 0 0;font-size:12px;line-height:1.6;color:#94a3b8;">If the button does not work, copy this link into your browser:<br><a href="' . $url . '" style="color:#6366f1;word-break:break-all;">' . $url . '</a></p>' : '')
            . '</td></tr>';
    }

    if (!empty($m['note'])) {
        $out .= '<tr><td style="padding:0 36px 28px;"><p style="margin:0;font-size:12px;line-height:1.6;color:#94a3b8;">' . bot_eraser_mail_e($m['note']) . '</p></td></tr>';
    }

    $social = [
        ['https://www.facebook.com/profile.php?id=61582414976501', 'Facebook', 'https://cdn-icons-png.flaticon.com/24/733/733547.png'],
        ['https://www.instagram.com/boteraser.official', 'Instagram', 'https://cdn-icons-png.flaticon.com/24/2111/2111463.png'],
        ['https://www.linkedin.com/company/boteraser', 'LinkedIn', 'https://cdn-icons-png.flaticon.com/24/733/733561.png'],
        ['https://x.com/boteraser', 'X', 'https://cdn-icons-png.flaticon.com/24/5968/5968958.png'],
        ['https://www.youtube.com/@Boteraser', 'YouTube', 'https://cdn-icons-png.flaticon.com/24/1384/1384060.png'],
        ['https://t.me/boteraser_official', 'Telegram', 'https://cdn-icons-png.flaticon.com/24/2111/2111646.png'],
    ];
    $icons = '';
    foreach ($social as [$href, $name, $img]) {
        $icons .= '<a href="' . $href . '" style="display:inline-block;margin:0 4px;text-decoration:none;" title="' . $name . '"><img src="' . $img . '" width="20" height="20" alt="' . $name . '" style="display:block;opacity:.5;"></a>';
    }
    $out .= '<tr><td style="padding:20px 36px;border-top:1px solid #f1f5f9;background:#fafbfc;text-align:center;">'
        . '<p style="margin:0 0 12px;font-size:12px;color:#94a3b8;">Powered by <strong style="color:#64748b;">Boteraser</strong> &nbsp;&middot;&nbsp; <a href="' . esc_url(home_url()) . '" style="color:#94a3b8;text-decoration:none;">' . esc_html(home_url()) . '</a> &nbsp;&middot;&nbsp; <a href="mailto:support@boteraser.com" style="color:#94a3b8;text-decoration:none;">support@boteraser.com</a></p>'
        . '<p style="margin:0;line-height:1;">' . $icons . '</p>'
        . '</td></tr>';

    return '<!doctype html>'
        . '<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . bot_eraser_mail_e($m['title']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f5f7fa;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,\'Helvetica Neue\',Arial,sans-serif;color:#1e293b;">'
        . '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f5f7fa;padding:36px 16px;"><tr><td align="center">'
        . '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:620px;margin:0 auto;background:#ffffff;border-radius:16px;border:1px solid #e8edf2;overflow:hidden;">'
        . $out
        . '</table></td></tr></table></body></html>';
}
