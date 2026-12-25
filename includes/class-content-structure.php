<?php
/**
 * Synchronise source-owned table structure without replacing translated text.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Lisun_Manual_Content_Structure {

    /**
     * Keep the separators in number lists. ASCII commas are already valid in
     * the published HTML, while Chinese commas/dunhao become ", ".
     */
    public static function normalize_numeric_separators($text) {
        $text = (string) $text;
        $normalized = preg_replace(
            '/(?<=\d)[\s\x{00A0}\x{202F}]*[，、][\s\x{00A0}\x{202F}]*(?=\d)/u',
            ', ',
            $text
        );
        return $normalized === null ? $text : $normalized;
    }

    /**
     * Copy current td/th opening tags from the Chinese source to the English
     * document when the corresponding table has the same cell layout.
     */
    public static function sync_table_cells($source_html, $target_html) {
        $source_tables = self::table_cells((string) $source_html);
        $target_tables = self::table_cells((string) $target_html);
        if (empty($source_tables) || count($source_tables) !== count($target_tables)) {
            return (string) $target_html;
        }

        $replacements = [];
        foreach ($target_tables as $table_index => $target_cells) {
            $source_cells = $source_tables[$table_index] ?? [];
            if (count($source_cells) !== count($target_cells)) continue;
            $same_layout = true;
            foreach ($target_cells as $cell_index => $target_cell) {
                if ($source_cells[$cell_index]['tag'] !== $target_cell['tag']) {
                    $same_layout = false;
                    break;
                }
            }
            if (!$same_layout) continue;
            foreach ($target_cells as $cell_index => $target_cell) {
                if ($source_cells[$cell_index]['raw'] === $target_cell['raw']) continue;
                $replacements[] = [
                    'offset' => $target_cell['offset'],
                    'length' => strlen($target_cell['raw']),
                    'raw' => $source_cells[$cell_index]['raw'],
                ];
            }
        }
        if (empty($replacements)) return (string) $target_html;

        usort($replacements, static function ($a, $b) {
            return $b['offset'] <=> $a['offset'];
        });
        $result = (string) $target_html;
        foreach ($replacements as $replacement) {
            $result = substr_replace(
                $result,
                $replacement['raw'],
                $replacement['offset'],
                $replacement['length']
            );
        }
        return $result;
    }

    /**
     * Keep the translated cell inner HTML but refresh its td/th wrapper from
     * the current source unit. This preserves rowspan/colspan on incremental
     * reuse without calling the translation provider again.
     */
    public static function sync_unit_wrapper($unit_type, $source_html, $target_template) {
        $unit_type = strtolower((string) $unit_type);
        if (!in_array($unit_type, ['td', 'th'], true)) return (string) $target_template;
        $source_open = self::first_start_tag($source_html, $unit_type);
        $target_open = self::first_start_tag($target_template, $unit_type);
        if ($source_open === null || $target_open === null || $source_open['raw'] === $target_open['raw']) {
            return (string) $target_template;
        }
        return substr_replace(
            (string) $target_template,
            $source_open['raw'],
            $target_open['offset'],
            strlen($target_open['raw'])
        );
    }

    private static function first_start_tag($html, $tag) {
        if (!class_exists('Lisun_Manual_V2_Html_Tokenizer')) return null;
        foreach (Lisun_Manual_V2_Html_Tokenizer::tokenize((string) $html) as $token) {
            if (($token['type'] ?? '') === 'start' && ($token['tag'] ?? '') === $tag) {
                return [
                    'raw' => (string) ($token['raw'] ?? ''),
                    'offset' => (int) ($token['offset'] ?? 0),
                ];
            }
        }
        return null;
    }

    private static function table_cells($html) {
        if (!class_exists('Lisun_Manual_V2_Html_Tokenizer')) return [];
        $tables = [];
        $depth = 0;
        $table_index = -1;
        foreach (Lisun_Manual_V2_Html_Tokenizer::tokenize((string) $html) as $token) {
            $type = (string) ($token['type'] ?? '');
            $tag = (string) ($token['tag'] ?? '');
            if ($type === 'start' && $tag === 'table') {
                $depth++;
                if ($depth === 1) {
                    $table_index++;
                    $tables[$table_index] = [];
                }
                continue;
            }
            if ($type === 'start' && $depth > 0 && in_array($tag, ['td', 'th'], true)) {
                $tables[$table_index][] = [
                    'tag' => $tag,
                    'raw' => (string) ($token['raw'] ?? ''),
                    'offset' => (int) ($token['offset'] ?? 0),
                ];
                continue;
            }
            if ($type === 'end' && $tag === 'table' && $depth > 0) {
                $depth--;
            }
        }
        return $tables;
    }
}
