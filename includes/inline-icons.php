<?php
defined('ABSPATH') || exit;

final class Lisun_Manual_Icons {
    const META = '_lisun_image_modes';

    // DOCX extents describe on-page size (9525 EMU per CSS pixel), not bitmap resolution.
    public static function sizes($path) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) return [];
        $docs = [];
        foreach (['word/_rels/document.xml.rels','word/document.xml'] as $file) {
            $xml = $zip->getFromName($file);
            if (!$xml || stripos($xml, '<!DOCTYPE') !== false) { $zip->close(); return []; }
            $doc = new DOMDocument();
            if (!@$doc->loadXML($xml, LIBXML_NONET)) { $zip->close(); return []; }
            $docs[] = new DOMXPath($doc);
        }
        $zip->close();
        $names = $sizes = [];
        foreach ($docs[0]->query('//*[local-name()="Relationship"]') as $r) {
            $names[$r->getAttribute('Id')] = basename(rawurldecode($r->getAttribute('Target')));
        }
        $xp = $docs[1];
        foreach ($xp->query('//*[local-name()="drawing"]') as $drawing) {
            $id = $xp->evaluate('string(.//*[local-name()="blip"]/@*[local-name()="embed"])', $drawing);
            if (!isset($names[$id])) continue;
            $extent = $xp->query('./*/*[local-name()="extent"]', $drawing)->item(0);
            $w = $extent ? round((float)$extent->getAttribute('cx') / 9525) : 0;
            $h = $extent ? round((float)$extent->getAttribute('cy') / 9525) : 0;
            $sizes[$names[$id]][] = ($w > 0 && $h > 0 && $w <= 160 && $h <= 52)
                ? ' data-lisun-icon-size="' . (int)$w . 'x' . (int)$h . '"' : ($w && $h ? ' data-lisun-word-large="1"' : '');
        }
        return $sizes;
    }

    private static function key($src, &$seen) {
        $path = rawurldecode((string)wp_parse_url($src, PHP_URL_PATH));
        $seen[$path] = ($seen[$path] ?? 0) + 1;
        return md5($path . '#' . $seen[$path]);
    }

    public static function affects_pdf($id) {
        if (get_post_meta($id, self::META, true)) return true;
        $html = (string)get_post_field('post_content', $id, 'raw');
        if (strpos($html,'lisun-force-') !== false || strpos($html,'data-lisun-icon-size') !== false || strpos($html,'data-lisun-mode') !== false) return true;
        foreach (preg_split('~</?(?:p|li|figure|table|h[1-6])\\b[^>]*>~i', $html) as $part) {
            if (stripos($part,'<img') !== false && trim(wp_strip_all_tags($part)) !== '') return true;
        }
        return false;
    }

    // Mark only the rendered copy. Stored Gutenberg block markup stays intact.
    public static function mark($html, $id) {
        $modes = get_post_meta($id, self::META, true);
        if (!is_array($modes)) $modes = [];
        if (!$modes && strpos($html, 'lisun-force-') === false) return $html;
        $tags = new WP_HTML_Tag_Processor($html);
        $seen = [];
        while ($tags->next_tag('IMG')) {
            $key = self::key((string)$tags->get_attribute('src'), $seen);
            $mode = $modes[$key] ?? '';
            // Optional override via the WordPress image CSS class field.
            if ($tags->has_class('lisun-force-inline')) $mode = 'inline';
            elseif ($tags->has_class('lisun-force-large')) $mode = 'large';
            if (in_array($mode, ['inline','large'], true)) $tags->set_attribute('data-lisun-mode', $mode);
        }
        return $tags->get_updated_html();
    }
}

// Classic editor image details only. Keep the normal post editor free of extra panels.
add_action('admin_enqueue_scripts', static function ($hook) {
    if (!in_array($hook, ['post.php', 'post-new.php'], true)) return;
    $screen = get_current_screen();
    if (!$screen || $screen->post_type !== 'manual') return;
    $asset = 'assets/js/manual-icon-checkbox.js';
    wp_enqueue_script('lisun-manual-icon-checkbox', LISUN_MANUAL_URL . $asset,
        ['jquery', 'media-views'], filemtime(LISUN_MANUAL_PATH . $asset), true);
});

/* Match the manual preview without changing the saved attachment dimensions. */
add_filter('tiny_mce_before_init', static function ($init, $editor_id) {
    if ($editor_id !== 'content' || !function_exists('get_current_screen')) return $init;
    $screen = get_current_screen();
    if (!$screen || $screen->post_type !== 'manual') return $init;
    $init['content_style'] = ($init['content_style'] ?? '') .
        ' body#tinymce img.lisun-force-inline{display:inline-block!important;float:none!important;vertical-align:middle!important;width:auto!important;height:auto!important;max-width:min(160px,100%)!important;max-height:52px!important;margin:0 .25em!important;padding:0!important;border:0!important;box-shadow:none!important;}';
    return $init;
}, 99, 2);
