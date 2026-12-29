<?php
if (!defined('ABSPATH')) {
    exit;
}

function bot_eraser_ss_strip_urls(string $text): string {
    $out = preg_replace('~(?:https?://|www\.)[^\s<>"\']+~iu', ' ', $text);
    return is_string($out) ? $out : $text;
}

function bot_eraser_ss_link_metrics(array $texts): array {
    $links = 0;
    $hosts = [];
    foreach ($texts as $text) {
        if (!is_string($text) || $text === '') {
            continue;
        }
        if (!preg_match_all('~(?:https?://|www\.)[^\s<>"\']+~iu', $text, $m)) {
            continue;
        }
        foreach ($m[0] as $url) {
            $links++;
            $parse = preg_match('~^https?://~i', $url) ? $url : 'http://' . $url;
            $host  = parse_url($parse, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                continue;
            }
            $host = strtolower($host);
            if (strpos($host, 'www.') === 0) {
                $host = substr($host, 4);
            }
            $hosts[$host] = 1;
        }
    }
    return ['links' => $links, 'domains' => count($hosts)];
}

function bot_eraser_ss_text_metrics(string $text, array $phrases = []): array {
    $plain = trim(bot_eraser_ss_strip_urls($text));

    $max_run = 0;
    if ($plain !== '' && preg_match_all('/\S+/u', $plain, $m)) {
        foreach ($m[0] as $tok) {
            $len = mb_strlen($tok, 'UTF-8');
            if ($len > $max_run) {
                $max_run = $len;
            }
        }
    }

    $caps_ratio = 0.0;
    $letters    = (int) preg_match_all('/\p{L}/u', $plain);
    if ($letters >= 10) {
        $upper      = (int) preg_match_all('/\p{Lu}/u', $plain);
        $caps_ratio = round($upper / $letters, 2);
    }

    $repeat_chars = 0;
    if (preg_match_all('/(.)\1{3,}/su', $plain, $rm)) {
        foreach ($rm[0] as $run) {
            $len = mb_strlen($run, 'UTF-8');
            if ($len > $repeat_chars) {
                $repeat_chars = $len;
            }
        }
    }

    $repeat_words = 0;
    $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($plain, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
    if (is_array($words) && count($words) > 1) {
        $run  = 1;
        $prev = null;
        foreach ($words as $w) {
            if ($w === $prev) {
                $run++;
                if ($run > $repeat_words) {
                    $repeat_words = $run;
                }
            } else {
                $run = 1;
            }
            $prev = $w;
        }
    }

    return [
        'max_run'      => $max_run,
        'caps_ratio'   => (float) $caps_ratio,
        'repeat_chars' => $repeat_chars,
        'repeat_words' => $repeat_words,
        'phrase_hits'  => bot_eraser_ss_phrase_hits($text, $phrases),
    ];
}

function bot_eraser_ss_phrase_hits(string $text, array $phrases): int {
    if ($text === '' || empty($phrases)) {
        return 0;
    }
    $hay  = mb_strtolower($text, 'UTF-8');
    $hits = 0;
    foreach ($phrases as $p) {
        if (is_string($p) && $p !== '' && strpos($hay, $p) !== false) {
            $hits++;
        }
    }
    return $hits;
}

function bot_eraser_ss_email_parts(string $email) {
    $email = trim($email);
    $at    = strrpos($email, '@');
    if ($at === false || $at === 0 || $at === strlen($email) - 1) {
        return null;
    }
    return [substr($email, 0, $at), strtolower(substr($email, $at + 1))];
}

function bot_eraser_ss_email_entropy(string $local): float {
    $local = strtolower($local);
    $len   = strlen($local);
    if ($len === 0) {
        return 0.0;
    }
    $h = 0.0;
    foreach (count_chars($local, 1) as $count) {
        $p  = $count / $len;
        $h -= $p * log($p, 2);
    }
    return round($h, 2);
}

function bot_eraser_ss_domain_listed(string $domain, array $set): bool {
    if ($domain === '' || empty($set)) {
        return false;
    }
    $labels = explode('.', $domain);
    while (count($labels) >= 2) {
        if (isset($set[implode('.', $labels)])) {
            return true;
        }
        array_shift($labels);
    }
    return false;
}

function bot_eraser_ss_name_odd(string $name): bool {
    $n = trim($name);
    if ($n === '') {
        return false;
    }
    if (preg_match('~https?://|www\.|@~i', $n)) {
        return true;
    }
    $len = mb_strlen($n, 'UTF-8');
    if ($len > 60) {
        return true;
    }
    $letters = (int) preg_match_all('/\p{L}/u', $n);
    if ($letters === 0) {
        return true;
    }
    $digits = (int) preg_match_all('/\p{N}/u', $n);
    if ($digits / $len > 0.3) {
        return true;
    }
    if (preg_match('/(.)\1{3,}/su', $n)) {
        return true;
    }
    if ($letters >= 7
        && preg_match('/^[\p{Latin}\p{Cyrillic}\s.\'-]+$/u', $n)
        && !preg_match('/[aeiouyаеиоуыэюяіїєАЕИОУЫЭЮЯІЇЄ]/u', $n)) {
        return true;
    }
    return false;
}

function bot_eraser_ss_site_odd(string $url): bool {
    $u = trim($url);
    if ($u === '') {
        return false;
    }
    $parse = preg_match('~^https?://~i', $u) ? $u : 'http://' . $u;
    $p     = parse_url($parse);
    if (!is_array($p) || empty($p['host'])) {
        return true;
    }
    $host = strtolower($p['host']);
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return true;
    }
    if (strlen($host) > 50) {
        return true;
    }
    $digits = preg_match_all('/\d/', $host);
    if ($digits / strlen($host) > 0.4) {
        return true;
    }
    $tail = ($p['path'] ?? '') . ($p['query'] ?? '');
    return strlen($tail) > 100 || stripos($tail, 'http') !== false;
}

function bot_eraser_ss_detect_script(string $text): string {
    $plain = bot_eraser_ss_strip_urls($text);
    $total = (int) preg_match_all('/\p{L}/u', $plain);
    if ($total < 10) {
        return 'unknown';
    }
    $counts = [
        'cyrillic' => (int) preg_match_all('/\p{Cyrillic}/u', $plain),
        'latin'    => (int) preg_match_all('/\p{Latin}/u', $plain),
        'cjk'      => (int) preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $plain),
        'arabic'   => (int) preg_match_all('/\p{Arabic}/u', $plain),
    ];
    arsort($counts);
    $top = key($counts);
    return ($counts[$top] / $total) >= 0.6 ? $top : 'other';
}

function bot_eraser_ss_parse_client(string $raw): array {
    $out = ['present' => false, 'elapsed_ms' => null, 'focus' => 0, 'keys' => 0, 'paste' => 0, 'pointer' => 0];
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 300) {
        return $out;
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        return $out;
    }
    $out['present'] = true;
    if (isset($d['t']) && is_numeric($d['t'])) {
        $out['elapsed_ms'] = max(0, min(86400000, (int) $d['t']));
    }
    $out['focus']   = !empty($d['f']) ? 1 : 0;
    $out['keys']    = isset($d['k']) && is_numeric($d['k']) ? max(0, min(100000, (int) $d['k'])) : 0;
    $out['paste']   = !empty($d['p']) ? 1 : 0;
    $out['pointer'] = !empty($d['m']) ? 1 : 0;
    return $out;
}

function bot_eraser_ss_build_signals(array $in): array {
    $content = (string) ($in['content'] ?? '');
    $author  = (string) ($in['author'] ?? '');
    $email   = (string) ($in['email'] ?? '');
    $url     = (string) ($in['url'] ?? '');

    $client = bot_eraser_ss_parse_client((string) ($in['client'] ?? ''));
    $links  = bot_eraser_ss_link_metrics([$content, $author]);
    $text   = bot_eraser_ss_text_metrics($content, (array) ($in['phrases'] ?? []));

    $elapsed = $client['elapsed_ms'];
    if ($elapsed === null && isset($in['token_age_ms']) && $in['token_age_ms'] !== null) {
        $elapsed = (int) $in['token_age_ms'];
    }

    $parts = $email !== '' ? bot_eraser_ss_email_parts($email) : null;
    if ($email === '') {
        $email_valid = '';
    } else {
        $email_valid = ($parts !== null && filter_var($email, FILTER_VALIDATE_EMAIL)) ? 1 : 0;
    }

    return [
        'honeypot'          => !empty($in['honeypot']) ? 1 : 0,
        'elapsed_ms'        => $elapsed === null ? '' : $elapsed,
        'token'             => (string) ($in['token'] ?? 'missing'),
        'rate_count'        => (int) ($in['rate_count'] ?? 0),
        'rate_window'       => (int) ($in['rate_window'] ?? 0),
        'blacklist_hit'     => !empty($in['blacklist_hit']) ? 1 : 0,
        'links'             => $links['links'],
        'domains'           => $links['domains'],
        'email_valid'       => $email_valid,
        'email_entropy'     => $parts !== null ? bot_eraser_ss_email_entropy($parts[0]) : 0.0,
        'email_disposable'  => $parts !== null && bot_eraser_ss_domain_listed($parts[1], (array) ($in['disposable'] ?? [])) ? 1 : 0,
        'email_dns'         => (string) ($in['email_dns'] ?? 'unknown'),
        'author_name_odd'   => bot_eraser_ss_name_odd($author) ? 1 : 0,
        'author_site_odd'   => bot_eraser_ss_site_odd($url) ? 1 : 0,
        'max_run'           => $text['max_run'],
        'caps_ratio'        => $text['caps_ratio'],
        'repeat_chars'      => $text['repeat_chars'],
        'repeat_words'      => $text['repeat_words'],
        'phrase_hits'       => $text['phrase_hits'],
        'lang_site'         => (string) ($in['site_locale'] ?? ''),
        'lang_detected'     => bot_eraser_ss_detect_script($content),
        'form_status'       => (string) ($in['form_status'] ?? 'open'),
        'in_focus'          => $client['present'] ? $client['focus'] : null,
        'in_keys'           => $client['present'] ? $client['keys'] : null,
        'in_paste'          => $client['present'] ? $client['paste'] : null,
        'in_pointer'        => $client['present'] ? $client['pointer'] : null,
    ];
}
