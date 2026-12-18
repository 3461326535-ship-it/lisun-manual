<?php
/** Build a stable document skeleton and semantic translation units. */

if (!defined('ABSPATH')) {
    exit;
}

class Lisun_Manual_V2_Unit_Extractor {

    private static $unit_tags = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'p', 'li', 'td', 'th', 'figcaption', 'caption', 'blockquote',
    ];

    // Opaque blocks outside a translation unit are written to the skeleton
    // byte-for-byte.  Code, script and style bytes are not prose and must
    // never be sent to a translator or parsed as translatable markup.
    private static $opaque_tags = ['pre', 'code', 'script', 'style'];

    public static function extract($html, $field = 'content', $on_progress = null) {
        $tokens = Lisun_Manual_V2_Html_Tokenizer::tokenize((string) $html);
        if (Lisun_Manual_V2_Html_Tokenizer::untokenize($tokens) !== (string) $html) {
            return new WP_Error('v2_token_roundtrip', 'V2 HTML tokenizer 无法逐字节还原中文源文');
        }

        $skeleton = '';
        $units = [];
        $active = null;
        $stack = [];
        // WordPress content occasionally contains a table inside a paragraph
        // or figcaption wrapper.  If we keep collecting that outer semantic
        // unit, the whole table and all following blocks become one DeepL
        // request and the provider can move text across cell boundaries.
        // When a table begins inside one of these wrappers, close the wrapper
        // around the prefix and consume its original closing tag later.
        $detached_closures = [];
        $tag_counts = [];
        $duplicates = [];
        $opaque_stack = [];

        $token_total = count($tokens);
        $report_every = max(1, (int) ceil($token_total / 20));
        foreach ($tokens as $token_index => $token) {
            if (is_callable($on_progress)
                && ($token_index === 0 || $token_index === $token_total - 1 || $token_index % $report_every === 0)) {
                call_user_func($on_progress, $token_index + 1, $token_total);
            }
            if ($active !== null) {
                if ($token['type'] === 'start'
                    && $token['tag'] === 'table'
                    && self::can_split_before_table($active)) {
                    $outer_tag = (string) ($active['outer_tag'] ?? '');
                    $unit = self::finalize_unit(
                        $active['tokens'],
                        $field,
                        $active['path'],
                        count($units),
                        $duplicates,
                        '</' . $outer_tag . '>'
                    );
                    if (trim(html_entity_decode(
                        wp_strip_all_tags((string) ($unit['inner_html'] ?? '')),
                        ENT_QUOTES,
                        'UTF-8'
                    )) !== '') {
                        $units[] = $unit;
                        $skeleton .= '<!--lisun-v2-unit:' . $unit['unit_key'] . '-->';
                    } else {
                        // Preserve an empty wrapper without creating an empty
                        // translation request.
                        $skeleton .= (string) ($unit['wrapper_open'] ?? '')
                            . (string) ($unit['wrapper_close'] ?? '');
                    }
                    $detached_closures[] = $outer_tag;
                    $active = null;
                    // Re-process the table start token below as ordinary
                    // document structure instead of adding it to the prefix.
                } else {
                    $active['tokens'][] = $token;
                }

                if ($active === null) {
                    // Continue into the ordinary token handling below.
                } else {
                if ($token['type'] === 'start' && !$token['void']) {
                    $active['open_tags'][] = $token['tag'];
                } elseif ($token['type'] === 'end') {
                    $top = end($active['open_tags']);
                    if ($top === $token['tag']) {
                        array_pop($active['open_tags']);
                    } elseif ($token['tag'] === $active['outer_tag']) {
                        // HTML error recovery closes still-open inline tags at
                        // the semantic block boundary. Preserve their raw bytes
                        // but do not let them swallow following paragraphs.
                        $active['open_tags'] = [];
                    }
                }
                if (empty($active['open_tags'])) {
                    $unit = self::finalize_unit($active['tokens'], $field, $active['path'], count($units), $duplicates);
                    $units[] = $unit;
                    $skeleton .= '<!--lisun-v2-unit:' . $unit['unit_key'] . '-->';
                    $active = null;
                }
                continue;
                }
            }

            if ($token['type'] === 'start') {
                $parent = empty($stack) ? 'root' : implode('/', array_column($stack, 'path'));
                $count_key = $parent . '>' . $token['tag'];
                $tag_counts[$count_key] = ($tag_counts[$count_key] ?? 0) + 1;
                $path_part = $token['tag'] . '[' . $tag_counts[$count_key] . ']';
                $path = $parent . '/' . $path_part;

                if (in_array($token['tag'], self::$opaque_tags, true) && !$token['void']) {
                    $opaque_stack[] = $token['tag'];
                }
                if (!empty($opaque_stack)) {
                    // Top-level pre/code/script/style (including anything
                    // nested inside them) is copied verbatim to the skeleton.
                    // No translation unit is created from opaque bytes.
                    $skeleton .= $token['raw'];
                    if (!$token['void']) $stack[] = ['tag' => $token['tag'], 'path' => $path_part];
                    continue;
                }

                if (in_array($token['tag'], self::$unit_tags, true) && !$token['void']) {
                    $active = [
                        'tokens' => [$token],
                        'open_tags' => [$token['tag']],
                        'outer_tag' => $token['tag'],
                        'path' => $path,
                    ];
                    continue;
                }

                $skeleton .= $token['raw'];
                if (!$token['void']) $stack[] = ['tag' => $token['tag'], 'path' => $path_part];
                continue;
            }

            if ($token['type'] === 'end') {
                $detached_index = array_search($token['tag'], $detached_closures, true);
                if ($detached_index !== false) {
                    unset($detached_closures[$detached_index]);
                    $detached_closures = array_values($detached_closures);
                    // The split prefix already owns a synthetic close tag.
                    // Do not emit the malformed source close a second time.
                    continue;
                }
                $skeleton .= $token['raw'];
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i]['tag'] === $token['tag']) {
                        array_splice($stack, $i, 1);
                        break;
                    }
                }
                for ($i = count($opaque_stack) - 1; $i >= 0; $i--) {
                    if ($opaque_stack[$i] === $token['tag']) {
                        // Close the opaque block (and any unclosed opaque
                        // descendants) so translation resumes after it.
                        array_splice($opaque_stack, $i);
                        break;
                    }
                }
                continue;
            }

            if ($token['type'] === 'text' && empty($opaque_stack)
                && trim(html_entity_decode($token['raw'], ENT_QUOTES, 'UTF-8')) !== '') {
                $unit = self::finalize_unit([$token], $field, 'root/text[' . (count($units) + 1) . ']', count($units), $duplicates);
                $units[] = $unit;
                $skeleton .= '<!--lisun-v2-unit:' . $unit['unit_key'] . '-->';
                continue;
            }

            $skeleton .= $token['raw'];
        }

        // An unclosed semantic element is retained as one unit. Its malformed
        // outer HTML stays local and will never be sent to DeepL as raw HTML.
        if ($active !== null) {
            $unit = self::finalize_unit($active['tokens'], $field, $active['path'], count($units), $duplicates);
            $units[] = $unit;
            $skeleton .= '<!--lisun-v2-unit:' . $unit['unit_key'] . '-->';
        }

        $boundary_check = self::validate_table_unit_boundaries($units);
        if (is_wp_error($boundary_check)) return $boundary_check;

        return [
            'skeleton' => $skeleton,
            'units' => $units,
            'source_hash' => hash('sha256', (string) $html),
        ];
    }

    public static function extract_plain($text, $field, $unit_type = 'text') {
        $source_text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8');
        $hash = hash('sha256', $source_text);
        return [
            'unit_key' => sha1($field . '|' . $unit_type . '|' . $hash),
            'field' => $field,
            'unit_type' => $unit_type,
            'unit_order' => 0,
            'source_path' => $field,
            'source_text' => $source_text,
            'source_html' => (string) $text,
            'source_hash' => $hash,
            'wrapper_open' => '',
            'wrapper_close' => '',
            'inner_html' => (string) $text,
        ];
    }

    /**
     * Attributes that change what the reader sees (link target, media source,
     * alternative/tooltip text) as opposed to purely presentational markup
     * (class/style/id/width/height...).  This is an allow-list on purpose so
     * editor-generated styling noise can never invalidate a committed
     * translation and force a spurious retranslation.
     */
    private static $semantic_attributes = [
        'href', 'src', 'alt', 'title', 'cite', 'poster', 'longdesc', 'aria-label',
    ];

    /**
     * Order-sensitive fingerprint of semantic attributes in a document (or a
     * unit's source HTML).  Attribute order inside one tag is normalised;
     * purely presentational attributes are ignored.
     *
     * @param string $html
     * @param array  $exclude_tags Tags whose attributes are compared elsewhere
     *                             (the planner syncs <img> tags locally).
     * @return string
     */
    public static function semantic_attribute_signature($html, $exclude_tags = []) {
        $exclude = [];
        foreach ((array) $exclude_tags as $tag) $exclude[strtolower((string) $tag)] = true;
        $tokens = Lisun_Manual_V2_Html_Tokenizer::tokenize((string) $html);
        $parts = [];
        foreach ($tokens as $token) {
            if (($token['type'] ?? '') !== 'start') continue;
            $tag = strtolower((string) ($token['tag'] ?? ''));
            if ($tag === '' || isset($exclude[$tag])) continue;
            $attrs = self::semantic_attributes_in_tag((string) ($token['raw'] ?? ''));
            if (empty($attrs)) continue;
            ksort($attrs, SORT_STRING);
            $pairs = [];
            foreach ($attrs as $name => $value) $pairs[] = $name . '=' . $value;
            $parts[] = $tag . '|' . implode('|', $pairs);
        }
        return hash('sha256', implode("\n", $parts));
    }

    /** @return array<string,string> semantic attributes found on one start tag. */
    private static function semantic_attributes_in_tag($raw) {
        $raw = (string) $raw;
        if (!preg_match('/^<([a-z][a-z0-9:-]*)/i', $raw, $match)) return [];
        $attributes = substr($raw, strlen($match[0]));
        $attributes = preg_replace('/\s*\/?>\s*$/', '', $attributes);
        $found = [];
        if (preg_match_all(
            '/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/s',
            (string) $attributes,
            $matches,
            PREG_SET_ORDER
        )) {
            foreach ($matches as $attr_match) {
                $attr_match = array_pad($attr_match, 5, '');
                $name = strtolower((string) $attr_match[1]);
                if ($name === '') continue;
                $semantic = in_array($name, self::$semantic_attributes, true)
                    || strpos($name, 'data-') === 0;
                if (!$semantic || array_key_exists($name, $found)) continue;
                $value = (string) $attr_match[2];
                if ($value === '' && (string) $attr_match[3] !== '') $value = (string) $attr_match[3];
                if ($value === '' && (string) $attr_match[4] !== '') $value = (string) $attr_match[4];
                $found[$name] = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        return $found;
    }

    private static function can_split_before_table($active) {
        return in_array((string) ($active['outer_tag'] ?? ''), [
            'p', 'figcaption', 'blockquote', 'li',
        ], true);
    }

    /**
     * A table must never be hidden inside a paragraph/figcaption translation
     * unit.  A nested table inside a table cell remains part of that cell and
     * is intentionally allowed.
     */
    private static function validate_table_unit_boundaries($units) {
        foreach ((array) $units as $unit) {
            $unit_type = strtolower((string) ($unit['unit_type'] ?? ''));
            if (in_array($unit_type, ['td', 'th'], true)) continue;
            if (preg_match('/<table\b/i', (string) ($unit['source_html'] ?? ''))) {
                return new WP_Error(
                    'v2_table_unit_boundary',
                    'V2 表格未被拆成独立单元，已停止翻译以避免跨单元格重排',
                    ['source_path' => (string) ($unit['source_path'] ?? '')]
                );
            }
        }
        return true;
    }

    private static function finalize_unit($tokens, $field, $path, $order, &$duplicates, $wrapper_close_override = null) {
        $source_html = Lisun_Manual_V2_Html_Tokenizer::untokenize($tokens);
        $first = reset($tokens);
        $last = end($tokens);
        $unit_type = ($first && $first['type'] === 'start') ? $first['tag'] : 'text';
        $wrapper_open = '';
        $wrapper_close = '';
        $inner_tokens = $tokens;

        if ($unit_type !== 'text') {
            $wrapper_open = (string) $first['raw'];
            array_shift($inner_tokens);
            if ($wrapper_close_override !== null) {
                $wrapper_close = (string) $wrapper_close_override;
            } elseif ($last && $last['type'] === 'end' && $last['tag'] === $unit_type) {
                $wrapper_close = (string) $last['raw'];
                array_pop($inner_tokens);
            }
        }

        $inner_html = Lisun_Manual_V2_Html_Tokenizer::untokenize($inner_tokens);
        $source_text = trim(html_entity_decode(wp_strip_all_tags($inner_html), ENT_QUOTES, 'UTF-8'));
        $source_hash = hash('sha256', $source_html);
        $identity = $field . '|' . $unit_type . '|' . preg_replace('/\s+/u', ' ', $source_text);
        $duplicate_index = $duplicates[$identity] ?? 0;
        $duplicates[$identity] = $duplicate_index + 1;

        return [
            'unit_key' => sha1($identity . '|' . $duplicate_index),
            'field' => $field,
            'unit_type' => $unit_type,
            'unit_order' => (int) $order,
            'source_path' => $path,
            'source_text' => $source_text,
            'source_html' => $source_html,
            'source_hash' => $source_hash,
            'wrapper_open' => $wrapper_open,
            'wrapper_close' => $wrapper_close,
            'inner_html' => $inner_html,
        ];
    }
}
