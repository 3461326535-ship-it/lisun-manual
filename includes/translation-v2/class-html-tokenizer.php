<?php
/** Byte-preserving, non-DOM HTML tokenizer used by Translation V2. */

if (!defined('ABSPATH')) {
    exit;
}

class Lisun_Manual_V2_Html_Tokenizer {

    private static $void_tags = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    // HTML raw-text elements: everything until the matching end tag is
    // character data, never markup.  Without this, a script containing
    // `var x='<b>';` or a style containing `a > b` is parsed as nested tags
    // and "text" between them can be turned into a translation unit.
    private static $raw_text_tags = [
        'script', 'style', 'xmp', 'iframe', 'noembed', 'noframes',
        'textarea', 'title',
    ];

    public static function tokenize($html) {
        $html = (string) $html;
        $length = strlen($html);
        $tokens = [];
        $offset = 0;

        while ($offset < $length) {
            if ($html[$offset] !== '<') {
                $next = strpos($html, '<', $offset);
                if ($next === false) $next = $length;
                $tokens[] = self::token('text', substr($html, $offset, $next - $offset), '', false, $offset);
                $offset = $next;
                continue;
            }

            if (substr($html, $offset, 4) === '<!--') {
                $end = strpos($html, '-->', $offset + 4);
                $end = $end === false ? $length : $end + 3;
                $tokens[] = self::token('comment', substr($html, $offset, $end - $offset), '', false, $offset);
                $offset = $end;
                continue;
            }

            $end = self::find_tag_end($html, $offset + 1);
            if ($end === false) {
                // A literal/incomplete '<' is text; never invent a closing tag.
                $tokens[] = self::token('text', substr($html, $offset), '', false, $offset);
                break;
            }

            $raw = substr($html, $offset, $end - $offset + 1);
            $parsed = self::parse_tag($raw, $offset);
            if (!$parsed) {
                // Not a tag after all (for example "a < b" or "<3").  Consume
                // only the literal '<' and keep scanning so a later real end
                // tag (such as </pre>) is not swallowed by this fragment.
                $tokens[] = self::token('text', '<', '', false, $offset);
                $offset++;
                continue;
            }
            $tokens[] = $parsed;
            $offset = $end + 1;

            if ($parsed['type'] === 'start' && in_array($parsed['tag'], self::$raw_text_tags, true)) {
                // In HTML the self-closing flag is ignored for raw-text
                // elements, so always look for the matching end tag.
                $close_start = self::find_raw_text_close($html, $offset, $parsed['tag']);
                if ($close_start === false) {
                    if ($offset < $length) {
                        $tokens[] = self::token('raw', substr($html, $offset), '', false, $offset);
                    }
                    break;
                }
                if ($close_start > $offset) {
                    $tokens[] = self::token('raw', substr($html, $offset, $close_start - $offset), '', false, $offset);
                }
                $close_end = self::find_tag_end($html, $close_start + 1);
                if ($close_end === false) $close_end = $length - 1;
                $tokens[] = self::token(
                    'end',
                    substr($html, $close_start, $close_end - $close_start + 1),
                    $parsed['tag'],
                    false,
                    $close_start
                );
                $offset = $close_end + 1;
            }
        }

        return $tokens;
    }

    public static function untokenize($tokens) {
        $html = '';
        foreach ((array) $tokens as $token) {
            $html .= (string) ($token['raw'] ?? '');
        }
        return $html;
    }

    private static function token($type, $raw, $tag, $void, $offset) {
        return [
            'type' => $type,
            'raw' => $raw,
            'tag' => $tag,
            'void' => (bool) $void,
            'offset' => (int) $offset,
        ];
    }

    private static function find_tag_end($html, $offset) {
        $quote = '';
        $length = strlen($html);
        for ($i = $offset; $i < $length; $i++) {
            $char = $html[$i];
            if ($quote !== '') {
                if ($char === $quote) $quote = '';
                continue;
            }
            if ($char === '"' || $char === "'") {
                // Quotes only delimit an attribute value right after '='.
                // An apostrophe inside an unquoted value (it's) must not make
                // the rest of the document look like a quoted attribute.
                $previous = $i - 1;
                while ($previous >= $offset && ctype_space($html[$previous])) $previous--;
                if ($previous >= $offset && $html[$previous] === '=') {
                    $quote = $char;
                    continue;
                }
            }
            if ($char === '>') return $i;
        }
        return false;
    }

    private static function find_raw_text_close($html, $offset, $tag) {
        $pattern = '/<\/' . preg_quote($tag, '/') . '(?=[\s\/>])/i';
        if (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
            return (int) $match[0][1];
        }
        return false;
    }

    private static function parse_tag($raw, $offset) {
        // find_tag_end() already located the real end of the tag (quotes may
        // contain '>').  Here we only need the tag name at the start and the
        // guarantee that the token ends with '>'; do not re-scan for '>' with
        // a negated class, or <img alt="a > b"> would not be recognised.
        if ($raw === '' || substr($raw, -1) !== '>') return null;
        if (preg_match('/^<\/([a-z][a-z0-9:-]*)/i', $raw, $match)) {
            return self::token('end', $raw, strtolower($match[1]), false, $offset);
        }
        // A tag name must start immediately after '<'.  '< b)' is text, not
        // a <b> start tag.
        if (preg_match('/^<([a-z][a-z0-9:-]*)(?=[\s\/>])/i', $raw, $match)) {
            $tag = strtolower($match[1]);
            $void = in_array($tag, self::$void_tags, true) || preg_match('/\/\s*>$/', $raw);
            return self::token('start', $raw, $tag, (bool) $void, $offset);
        }
        if (preg_match('/^<[!?]/', $raw)) {
            return self::token('declaration', $raw, '', false, $offset);
        }
        return null;
    }
}
