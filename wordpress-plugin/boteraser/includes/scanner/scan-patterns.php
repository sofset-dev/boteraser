<?php


if (!defined('ABSPATH')) exit;

function boteraser_should_ignore_pattern_match($content, $offset, $file) {
    $line_start = strrpos(substr($content, 0, $offset), "\n");
    $line_start = ($line_start === false) ? 0 : $line_start + 1;
    $line_end = strpos($content, "\n", $offset);
    $line_end = ($line_end === false) ? strlen($content) : $line_end;
    $line = substr($content, $line_start, $line_end - $line_start);

    $normalized = str_replace('\\', '/', $file);
    if (strpos($normalized, '/plugins/boteraser/includes/scanner/') !== false
        || strpos($normalized, 'wp-content/plugins/boteraser/includes/scanner/') !== false) {
        return true;
    }

    if (preg_match('/example\s+\d+:/i', $line)) {
        return true;
    }

    return false;
}

function boteraser_get_php_patterns() {
    return (array) boteraser_scan_rule('php_patterns');
}

function boteraser_get_js_patterns() {
    return (array) boteraser_scan_rule('js_patterns');
}

function boteraser_get_patterns() {
    return boteraser_get_php_patterns();
}

function boteraser_iframe_is_known_tracker($iframe_tag) {
    $known_hosts = (array) boteraser_scan_rule('trackers');

    $tag = strtolower($iframe_tag);
    foreach ($known_hosts as $host) {
        if (strpos($tag, $host) !== false) {
            return true;
        }
    }
    return false;
}

function boteraser_check_patterns($content, $file, $ext = 'php') {
    $findings = array();
    $heur     = boteraser_scan_rule('heuristics');

    $rel_file = str_replace(ABSPATH, '', $file);
    $is_js    = ($ext === 'js');
    $is_minified_js = $is_js
        && function_exists('boteraser_is_minified_js')
        && boteraser_is_minified_js($rel_file, $content);
    $is_known_vendor_js = $is_js
        && function_exists('boteraser_is_known_vendor_js')
        && boteraser_is_known_vendor_js($rel_file);

    if (!$heur) {
        return array();
    }
    $patterns = $is_js
        ? boteraser_get_js_patterns()
        : boteraser_get_php_patterns();

    foreach ($patterns as $pattern) {
        if (preg_match($pattern['regex'], $content, $matches, PREG_OFFSET_CAPTURE)) {
            $offset = $matches[0][1];

            if (boteraser_should_ignore_pattern_match($content, $offset, $file)) {
                continue;
            }

            if ($pattern['id'] === 'iframe_inject') {
                $tag_end = strpos($content, '>', $offset);
                $tag = $tag_end !== false ? substr($content, $offset, $tag_end - $offset) : substr($content, $offset, 400);
                if (boteraser_iframe_is_known_tracker($tag)) {
                    continue;
                }
            }

            $finding = array(
                'type'    => $pattern['id'],
                'label'   => $pattern['label'],
                'score'   => $pattern['score'],
                'details' => '',
            );

            if ($pattern['context']) {
                $snippet = substr($content, max(0, $offset - 30), 120);
                $snippet = preg_replace('/\s+/', ' ', trim($snippet));
                $finding['details'] = $snippet;
            }

            $findings[] = $finding;
        }
    }

    if ($is_minified_js || $is_known_vendor_js || preg_match($heur['skip_re'], $rel_file)) {
        return $findings;
    }

    if (boteraser_non_ascii_ratio($content) > $heur['non_ascii_max']) {
        return $findings;
    }

    if (preg_match($heur['long_base64']['regex'], $content)) {
        $findings[] = array(
            'type'    => 'long_base64',
            'label'   => 'Long base64 string (possible payload)',
            'score'   => $heur['long_base64']['score'],
            'details' => 'Base64 string > 200 characters',
        );
    }

    $entropy = boteraser_entropy($content);
    if ($entropy > $heur['entropy']['min'] && strlen($content) > $heur['entropy']['min_bytes']) {
        $findings[] = array(
            'type'    => 'high_entropy',
            'label'   => 'High entropy content (' . round($entropy, 2) . ') — possible obfuscation',
            'score'   => $heur['entropy']['score'],
            'details' => 'Entropy: ' . round($entropy, 2) . '/8.0',
        );
    }

    $lines = explode("\n", $content);
    foreach ($lines as $line) {
        if (strlen($line) > $heur['packed']['line'] && preg_match($heur['packed']['regex'], $line)) {
            $findings[] = array(
                'type'    => 'packed_code',
                'label'   => 'Minified/packed code with eval()',
                'score'   => $heur['packed']['score'],
                'details' => 'Line ' . strlen($line) . ' characters with eval()',
            );
            break;
        }
    }

    return $findings;
}

function boteraser_entropy($string) {
    $len = strlen($string);
    if ($len === 0) return 0;

    $freq = count_chars($string, 1);
    $entropy = 0.0;

    foreach ($freq as $count) {
        $p = $count / $len;
        $entropy -= $p * log($p, 2);
    }

    return $entropy;
}

function boteraser_non_ascii_ratio($string) {
    $len = strlen($string);
    if ($len === 0) return 0.0;
    $non_ascii = 0;
    foreach (count_chars($string, 1) as $byte => $count) {
        if ($byte >= 0x80) $non_ascii += $count;
    }
    return $non_ascii / $len;
}

function boteraser_entropy_state_init() {
    return array(
        'freq'  => array_fill(0, 256, 0),
        'total' => 0,
    );
}

function boteraser_entropy_state_update(&$state, $chunk) {
    $len = strlen($chunk);
    if ($len === 0) return;

    $chunk_freq = count_chars($chunk, 1);
    foreach ($chunk_freq as $byte => $count) {
        $state['freq'][$byte] += $count;
    }
    $state['total'] += $len;
}

function boteraser_entropy_state_finalize($state) {
    if ($state['total'] === 0) return 0.0;

    $entropy = 0.0;
    $total = $state['total'];
    foreach ($state['freq'] as $count) {
        if ($count === 0) continue;
        $p = $count / $total;
        $entropy -= $p * log($p, 2);
    }
    return $entropy;
}

function boteraser_check_file_patterns($file, $ext) {
    $size = @filesize($file);
    if ($size === false) {
        return array();
    }

    if ($size <= BOTERASER_LARGE_FILE_THRESHOLD) {
        $content = @file_get_contents($file);
        if ($content === false) return array();
        $findings = boteraser_check_patterns($content, $file, $ext);
        unset($content);
        return $findings;
    }

    return boteraser_check_patterns_chunked($file, $ext);
}

function boteraser_check_patterns_chunked($file, $ext) {
    $findings = array();
    $heur     = boteraser_scan_rule('heuristics');
    $rel_file = str_replace(ABSPATH, '', $file);

    $is_js              = ($ext === 'js');
    $is_known_vendor_js = $is_js
        && function_exists('boteraser_is_known_vendor_js')
        && boteraser_is_known_vendor_js($rel_file);

    $is_minified_js     = $is_js
        && function_exists('boteraser_is_minified_js')
        && boteraser_is_minified_js($rel_file);

    if ($heur && preg_match($heur['skip_re'], $rel_file)) {
        return array();
    }

    if (!$heur) {
        return array();
    }
    $patterns = $is_js
        ? boteraser_get_js_patterns()
        : boteraser_get_php_patterns();

    $seen_pattern_types  = array();
    $found_long_base64   = false;
    $longest_line_with_eval = 0;
    $current_line_len    = 0;
    $entropy_state       = boteraser_entropy_state_init();
    $total_bytes_seen    = 0;

    $chunks = boteraser_read_file_chunks($file);
    if ($chunks === null) {
        return array();
    }

    if ($is_js && !$is_minified_js && !empty($chunks)
        && function_exists('boteraser_is_minified_js')
        && boteraser_is_minified_js($rel_file, $chunks[0])) {
        $is_minified_js = true;
    }

    foreach ($chunks as $chunk) {
        boteraser_entropy_state_update($entropy_state, $chunk);
        $total_bytes_seen += strlen($chunk);

        foreach ($patterns as $pattern) {
            if (isset($seen_pattern_types[$pattern['id']])) continue;

            if (preg_match($pattern['regex'], $chunk, $matches, PREG_OFFSET_CAPTURE)) {
                $offset = $matches[0][1];
                if (boteraser_should_ignore_pattern_match($chunk, $offset, $file)) {
                    continue;
                }

                if ($pattern['id'] === 'iframe_inject') {
                    $tag_end = strpos($chunk, '>', $offset);
                    $tag = $tag_end !== false ? substr($chunk, $offset, $tag_end - $offset) : substr($chunk, $offset, 400);
                    if (boteraser_iframe_is_known_tracker($tag)) {
                        continue;
                    }
                }

                $finding = array(
                    'type'    => $pattern['id'],
                    'label'   => $pattern['label'],
                    'score'   => $pattern['score'],
                    'details' => '',
                );

                if ($pattern['context']) {
                    $snippet = substr($chunk, max(0, $offset - 30), 120);
                    $snippet = preg_replace('/\s+/', ' ', trim($snippet));
                    $finding['details'] = $snippet;
                }

                $findings[] = $finding;
                $seen_pattern_types[$pattern['id']] = true;
            }
        }

        if ($is_minified_js || $is_known_vendor_js) {
            continue;
        }

        if (!$found_long_base64
            && preg_match($heur['long_base64']['regex'], $chunk)) {
            $findings[] = array(
                'type'    => 'long_base64',
                'label'   => 'Long base64 string (possible payload)',
                'score'   => $heur['long_base64']['score'],
                'details' => 'Base64 string > 200 characters',
            );
            $found_long_base64 = true;
        }

        $offset = 0;
        $len    = strlen($chunk);
        while ($offset < $len) {
            $nl = strpos($chunk, "\n", $offset);
            if ($nl === false) {
                $current_line_len += ($len - $offset);
                break;
            }
            $current_line_len += ($nl - $offset);

            if ($current_line_len > $heur['packed']['line']) {
                $line_segment = substr($chunk, $offset, $nl - $offset);
                if (strpos($line_segment, $heur['packed']['token']) !== false
                    && $current_line_len > $longest_line_with_eval) {
                    $longest_line_with_eval = $current_line_len;
                }
            }
            $current_line_len = 0;
            $offset = $nl + 1;
        }
    }

    unset($chunks);

    if (!$is_minified_js && !$is_known_vendor_js) {

        $non_ascii = 0;
        for ($b = 0x80; $b < 256; $b++) {
            $non_ascii += $entropy_state['freq'][$b];
        }
        $mostly_multibyte = $total_bytes_seen > 0
            && ($non_ascii / $total_bytes_seen) > $heur['non_ascii_max'];

        $entropy = boteraser_entropy_state_finalize($entropy_state);
        if (!$mostly_multibyte && $entropy > $heur['entropy']['min'] && $total_bytes_seen > $heur['entropy']['min_bytes']) {
            $findings[] = array(
                'type'    => 'high_entropy',
                'label'   => 'High entropy content (' . round($entropy, 2) . ') — possible obfuscation',
                'score'   => $heur['entropy']['score'],
                'details' => 'Entropy: ' . round($entropy, 2) . '/8.0',
            );
        }

        if ($longest_line_with_eval > $heur['packed']['line']) {
            $findings[] = array(
                'type'    => 'packed_code',
                'label'   => 'Minified/packed code with eval()',
                'score'   => $heur['packed']['score'],
                'details' => 'Line ' . $longest_line_with_eval . ' characters with eval()',
            );
        }
    }

    return $findings;
}
