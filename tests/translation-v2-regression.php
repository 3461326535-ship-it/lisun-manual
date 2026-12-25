<?php
// Standalone CLI regression: php tests/translation-v2-regression.php
// Uses an in-memory $wpdb double and stubbed Google auth; no real DB/API calls.
if (PHP_SAPI !== 'cli') exit;

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['options'] = [];
$GLOBALS['wpdb'] = null;
$GLOBALS['v2t_failures'] = 0;
$GLOBALS['v2t_passed'] = 0;

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data($code = '') { return $this->data; }
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_strip_all_tags($text, $remove_breaks = false) {
    $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text);
    $text = strip_tags((string) $text);
    if ($remove_breaks) $text = preg_replace('/[\r\n\t ]+/', ' ', $text);
    return trim((string) $text);
}
function wp_json_encode($data, $flags = 0, $depth = 512) { return json_encode($data, $flags, $depth); }
function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['options']) ? $GLOBALS['options'][$key] : $default;
}
function update_option($key, $value, $autoload = null) {
    $GLOBALS['options'][$key] = $value;
    return true;
}
function current_time($type = 'mysql') { return '2026-12-18 00:00:00'; }

if (!function_exists('mb_strlen')) {
    function mb_strlen($text, $encoding = null) {
        $text = (string) $text;
        if ($text === '') return 0;
        $length = iconv_strlen($text, 'UTF-8');
        return $length === false ? strlen($text) : $length;
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr($text, $start, $length = null, $encoding = null) {
        $text = (string) $text;
        $total = iconv_strlen($text, 'UTF-8');
        if ($total === false) $total = strlen($text);
        $result = $length === null
            ? iconv_substr($text, (int) $start, $total, 'UTF-8')
            : iconv_substr($text, (int) $start, (int) $length, 'UTF-8');
        return $result === false ? '' : $result;
    }
}

class FakeWpdb {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $insert_id = 0;
    public $last_error = '';
    public $tables = [];
    public $auto = [];
    public $lock_acquire_count = 0;
    public $lock_release_count = 0;
    private $snapshot = null;

    public function get_charset_collate() { return ''; }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $i = 0;
        return preg_replace_callback('/%([ds])/', function ($m) use ($args, &$i) {
            $value = $args[$i++] ?? '';
            return $m[1] === 'd' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, (string) $query);
    }

    public function get_var($sql) {
        $sql = (string) $sql;
        if (stripos($sql, 'GET_LOCK') !== false) { $this->lock_acquire_count++; return '1'; }
        if (stripos($sql, 'RELEASE_LOCK') !== false) { $this->lock_release_count++; return '1'; }
        return null;
    }

    public function get_row($sql, $output = ARRAY_A) {
        if (!preg_match('/FROM\s+([A-Za-z0-9_]+)\s+WHERE\s+([A-Za-z0-9_]+)\s*=\s*(\d+)/i', (string) $sql, $m)) {
            return null;
        }
        foreach ($this->rows($m[1]) as $row) {
            if ((string) ($row[$m[2]] ?? '') === (string) $m[3]) return $row;
        }
        return null;
    }

    private function rows($table) {
        return isset($this->tables[$table]) ? $this->tables[$table] : [];
    }

    public function insert($table, $data, $format = null) {
        if (!isset($this->tables[$table])) $this->tables[$table] = [];
        $row = $data;
        if (!isset($row['id'])) {
            $this->auto[$table] = ($this->auto[$table] ?? 0) + 1;
            $row['id'] = $this->auto[$table];
        }
        $this->insert_id = (int) $row['id'];
        $this->tables[$table][] = $row;
        return 1;
    }

    public function update($table, $data, $where) {
        $count = 0;
        if (!isset($this->tables[$table])) return 0;
        foreach ($this->tables[$table] as &$row) {
            $match = true;
            foreach ($where as $field => $value) {
                if ((string) ($row[$field] ?? '') !== (string) $value) { $match = false; break; }
            }
            if (!$match) continue;
            foreach ($data as $field => $value) $row[$field] = $value;
            $count++;
        }
        unset($row);
        return $count;
    }

    public function query($sql) {
        $sql = strtoupper(trim((string) $sql));
        if ($sql === 'START TRANSACTION') { $this->snapshot = $this->tables; return 0; }
        if ($sql === 'COMMIT') { $this->snapshot = null; return 0; }
        if ($sql === 'ROLLBACK') {
            if ($this->snapshot !== null) $this->tables = $this->snapshot;
            $this->snapshot = null;
            return 0;
        }
        return 0;
    }

    public function set_post($id, $content, $title) {
        $this->tables['wp_posts'] = [[
            'ID' => $id,
            'post_content' => $content,
            'post_title' => $title,
        ]];
    }

    public function count_rows($table) {
        return count($this->rows($table));
    }
}

class Lisun_Manual_Google_Auth {
    public static $calls = 0;
    public static $failMode = '';
    public static $pendingResource = '';
    public static function project() { return 'proj'; }
    public static function location() { return 'global'; }
    public static function bucket() { return 'bucket'; }
    public static function object_prefix() { return 'obj'; }
    public static function v3_base() { return 'https://translation.googleapis.com/v3'; }
    public static function upload($url, $data, $mime) {
        self::$calls++;
        if (self::$failMode === 'upload' || self::$failMode === 'all') {
            return new WP_Error('stub_upload', 'upload failed');
        }
        return ['data' => []];
    }
    public static function api($url, $method = 'GET', $body = null, $timeout = 30) {
        self::$calls++;
        if (self::$failMode === 'all') return new WP_Error('stub_api', 'api failed');
        if (strpos($url, 'glossaryEntries') !== false) {
            if (self::$failMode === 'entries') return new WP_Error('stub_entries', 'entries failed');
            if ($method === 'GET') return ['data' => ['glossaryEntries' => []]];
            return ['data' => []];
        }
        if (strpos($url, '/glossaries') !== false && $method === 'POST') {
            self::$pendingResource = (string) ($body['name'] ?? '');
            return ['data' => ['name' => 'operations/op-' . substr(md5(self::$pendingResource), 0, 8)]];
        }
        if (strpos($url, 'operations/') !== false) {
            return ['data' => ['done' => true, 'response' => ['name' => self::$pendingResource]]];
        }
        return ['data' => []];
    }
}

$v2 = dirname(__DIR__) . '/includes/translation-v2/';
require $v2 . 'class-schema.php';
require $v2 . 'class-html-tokenizer.php';
require $v2 . 'class-unit-extractor.php';
require $v2 . 'class-term-matcher.php';
require $v2 . 'class-unit-transport.php';
require $v2 . 'class-term-boundary.php';
require $v2 . 'class-materializer.php';
require $v2 . 'class-repository.php';
require $v2 . 'class-planner.php';
require $v2 . 'class-google-glossary.php';
require $v2 . 'class-runner.php';

function v2t_check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function v2t_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' | expected=' . var_export($expected, true)
            . ' actual=' . var_export($actual, true));
    }
}
function v2t_test($name, $callback) {
    try {
        $callback();
        $GLOBALS['v2t_passed']++;
        echo "ok - {$name}\n";
    } catch (Throwable $error) {
        $GLOBALS['v2t_failures']++;
        echo "FAIL - {$name}: " . $error->getMessage() . "\n";
    }
}

/** Rebuild a source document from a skeleton + units (validates skeleton roundtrip). */
function v2t_rebuild($document) {
    $html = (string) $document['skeleton'];
    foreach ((array) $document['units'] as $unit) {
        $html = str_replace(
            '<!--lisun-v2-unit:' . $unit['unit_key'] . '-->',
            (string) $unit['source_html'],
            $html
        );
    }
    return $html;
}

/** Build an in-memory V2 "active snapshot" shaped like the repository rows. */
function v2t_active($content, $title) {
    $document = Lisun_Manual_V2_Unit_Extractor::extract($content, 'content');
    if (is_wp_error($document)) throw new RuntimeException('extract failed');
    $units = [];
    foreach ($document['units'] as $unit) {
        $units[] = [
            'unit_key' => $unit['unit_key'],
            'field_name' => 'content',
            'unit_type' => $unit['unit_type'],
            'unit_order' => $unit['unit_order'],
            'source_text' => $unit['source_text'],
            'source_html' => $unit['source_html'],
            'source_hash' => $unit['source_hash'],
            'occurrence_signature' => hash('sha256', ''),
            'target_template' => $unit['source_html'],
            'status' => 'translated',
            'lock_state' => 'auto',
        ];
    }
    $title_unit = Lisun_Manual_V2_Unit_Extractor::extract_plain($title, 'title', 'title');
    $title_unit['field_name'] = 'title';
    $title_unit['occurrence_signature'] = hash('sha256', '');
    $title_unit['target_template'] = $title_unit['source_html'];
    $title_unit['status'] = 'translated';
    $title_unit['lock_state'] = 'auto';
    $units[] = $title_unit;
    return [
        'document' => ['id' => 1, 'source_post_id' => 1, 'active_revision_id' => 1],
        'revision' => [
            'id' => 1,
            'source_hash' => Lisun_Manual_V2_Repository::source_hash($content, $title),
            'source_skeleton' => $document['skeleton'],
            'transport_version' => Lisun_Manual_V2_Schema::TRANSPORT_VERSION,
        ],
        'units' => $units,
        'occurrences' => [],
    ];
}

// ---------------------------------------------------------------------------
// 1) Tokenizer / Unit_Extractor: opaque top-level pre/code/script/style
// ---------------------------------------------------------------------------
v2t_test('tokenizer keeps raw-text content as data', function () {
    $html = "<script>var x='<b>';</script><p>hi</p>";
    $tokens = Lisun_Manual_V2_Html_Tokenizer::tokenize($html);
    $types = array_column($tokens, 'type');
    v2t_same(['start', 'raw', 'end', 'start', 'text', 'end'], $types, 'script body must be one raw token');
    foreach ($tokens as $token) {
        v2t_check(!($token['type'] === 'start' && $token['tag'] === 'b'), 'no <b> tag may be parsed inside script');
    }
    v2t_same($html, Lisun_Manual_V2_Html_Tokenizer::untokenize($tokens), 'tokenizer roundtrip');
});

v2t_test('extractor: <pre>if (a < b) {}</pre> is not translated', function () {
    $html = '<pre>if (a < b) {}</pre>';
    $document = Lisun_Manual_V2_Unit_Extractor::extract($html, 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    v2t_same(0, count($document['units']), 'pre must not create units');
    v2t_same($html, $document['skeleton'], 'pre skeleton is byte-identical');
    v2t_same(hash('sha256', $html), $document['source_hash'], 'source_hash');
    v2t_same($html, v2t_rebuild($document), 'skeleton roundtrip');
});

v2t_test('extractor: <script>var x=\'<b>\';</script> is not translated', function () {
    $html = "<script>var x='<b>';</script>";
    $document = Lisun_Manual_V2_Unit_Extractor::extract($html, 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    v2t_same(0, count($document['units']), 'script must not create units');
    v2t_same($html, $document['skeleton'], 'script skeleton is byte-identical');
    v2t_same(hash('sha256', $html), $document['source_hash'], 'source_hash');
    v2t_same($html, v2t_rebuild($document), 'skeleton roundtrip');
});

v2t_test('extractor: nested code/style stay opaque, following text still units', function () {
    $html = '<p>前文</p><pre><code>if (a < b) { echo "<x>"; }</code></pre>'
        . '<style>a > b { content: "<p>"; }</style><code>raw &lt;tag&gt;</code>'
        . '<script>if (a<b) { x = "</p>"; }</script><p>后文</p>';
    $document = Lisun_Manual_V2_Unit_Extractor::extract($html, 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    v2t_same(2, count($document['units']), 'only the two real paragraphs become units');
    $texts = array_column($document['units'], 'source_text');
    v2t_same(['前文', '后文'], $texts, 'unit texts');
    v2t_same($html, v2t_rebuild($document), 'skeleton roundtrip');
    v2t_same(hash('sha256', $html), $document['source_hash'], 'source_hash');
    foreach ($document['units'] as $unit) {
        v2t_check(strpos($unit['source_html'], 'if (a') === false, 'code must not leak into units');
        v2t_check(strpos($unit['source_html'], 'content:') === false, 'style must not leak into units');
    }
    v2t_check(strpos($document['skeleton'], '<pre><code>if (a < b) { echo "<x>"; }</code></pre>') !== false,
        'nested pre/code block must be preserved verbatim');
    v2t_check(strpos($document['skeleton'], '<script>if (a<b) { x = "</p>"; }</script>') !== false,
        'script bytes must be preserved verbatim');
});

v2t_test('tokenizer: literal "<" in paragraph text does not swallow the closing tag', function () {
    $html = '<p>if a < b then c</p>';
    $document = Lisun_Manual_V2_Unit_Extractor::extract($html, 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    v2t_same(1, count($document['units']), 'one paragraph unit');
    v2t_same($html, v2t_rebuild($document), 'skeleton roundtrip');
    v2t_check(strpos($document['units'][0]['inner_html'], 'a < b') !== false, 'literal < kept in unit');
});

// ---------------------------------------------------------------------------
// 2) restore_degraded must not silently drop pair/raw placeholders
// ---------------------------------------------------------------------------
v2t_test('restore: lost <f> for <strong>world</strong> returns WP_Error', function () {
    $document = Lisun_Manual_V2_Unit_Extractor::extract('<p>Hello <strong>world</strong> again</p>', 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    $prepared = Lisun_Manual_V2_Unit_Transport::prepare($document['units'][0], []);
    v2t_check(strpos($prepared['xml'], '<f id=') !== false, 'fixture must contain a paired format');

    $intact = Lisun_Manual_V2_Unit_Transport::restore($prepared, $prepared['xml']);
    v2t_check(!is_wp_error($intact), 'intact XML must restore: '
        . (is_wp_error($intact) ? $intact->get_error_message() : ''));
    v2t_same('<p>Hello <strong>world</strong> again</p>', $intact['target_template'], 'intact restore');

    $dropped = preg_replace('/<f id="[^"]+">.*?<\/f>/s', '', $prepared['xml'], 1);
    v2t_check($dropped !== $prepared['xml'], 'fixture must drop the <f> element');
    $restored = Lisun_Manual_V2_Unit_Transport::restore($prepared, $dropped);
    v2t_check(is_wp_error($restored), 'a dropped <f> must fail, not silently lose "world"');
    v2t_same('v2_format_mismatch', $restored->get_error_code(), 'strict format error is returned');
});

v2t_test('restore: lost raw placeholder (e.g. <br>) returns WP_Error', function () {
    $document = Lisun_Manual_V2_Unit_Extractor::extract('<p>Line one<br>line two</p>', 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    $prepared = Lisun_Manual_V2_Unit_Transport::prepare($document['units'][0], []);
    $dropped = preg_replace('/<ph id="[^"]+" \/>/', '', $prepared['xml'], 1);
    v2t_check($dropped !== $prepared['xml'], 'fixture must drop the raw placeholder');
    $restored = Lisun_Manual_V2_Unit_Transport::restore($prepared, $dropped);
    v2t_check(is_wp_error($restored), 'a dropped raw placeholder must fail');
});

v2t_test('restore: anchor-only loss still degrades to a plain translated snapshot', function () {
    $terms = [['term_id' => 't1', 'zh' => '电压', 'en' => 'voltage']];
    $document = Lisun_Manual_V2_Unit_Extractor::extract('<p>电压稳定</p>', 'content');
    v2t_check(!is_wp_error($document), 'extract failed');
    $prepared = Lisun_Manual_V2_Unit_Transport::prepare($document['units'][0], $terms);
    v2t_same(1, count($prepared['occurrences']), 'one term occurrence');
    $translated = preg_replace('/<t id="[^"]+">[^<]*<\/t>/u', 'potential', $prepared['xml']);
    $restored = Lisun_Manual_V2_Unit_Transport::restore($prepared, $translated);
    v2t_check(is_array($restored), 'anchor-only failure must still degrade to an array');
    v2t_same('degraded', $restored['anchor_status'] ?? '', 'anchor status');
    v2t_check(strpos($restored['target_template'], 'potential') !== false, 'translated text kept');
});

// ---------------------------------------------------------------------------
// 5) Materializer must not invent a space between a term slot and a suffix
// ---------------------------------------------------------------------------
v2t_test('materializer: {{LISUN_TERM:...}}s expands to Spheres, not Sphere s', function () {
    $id = 'occ_' . str_repeat('a', 32);
    $template = '<p>Integrating {{LISUN_TERM:' . $id . '}}s are used.</p>';
    $occurrences = [[
        'occurrence_id' => $id,
        'term_id' => 't1',
        'translated_text' => 'Sphere',
        'case_context' => 'body',
    ]];
    $glossary = ['t1' => ['term_id' => 't1', 'zh' => '积分球', 'en' => 'Sphere']];
    $output = Lisun_Manual_V2_Materializer::materialize_unit(
        $template, $occurrences, $glossary, 'content',
        Lisun_Manual_V2_Materializer::MODE_CURRENT_GLOSSARY
    );
    v2t_check(!is_wp_error($output), 'materialize failed');
    v2t_same('<p>Integrating Spheres are used.</p>', $output, 'plural suffix must stay attached');

    // A space that the provider itself returned is kept as-is.
    $spaced = Lisun_Manual_V2_Materializer::materialize_unit(
        '<p>Integrating {{LISUN_TERM:' . $id . '}} s are used.</p>', $occurrences, $glossary,
        'content', Lisun_Manual_V2_Materializer::MODE_CURRENT_GLOSSARY
    );
    v2t_check(!is_wp_error($spaced), 'materialize failed');
    v2t_same('<p>Integrating Sphere s are used.</p>', $spaced, 'explicit provider space is preserved');
});

// ---------------------------------------------------------------------------
// 6) Semantic source comparison must see href/src/alt/title/data-* changes
// ---------------------------------------------------------------------------
v2t_test('compare: href / alt / title / data-* changes are not format_only', function () {
    $base = '<p>Visit <a href="https://a.example/x" title="old tip">site</a> and '
        . '<img src="https://img.example/1.png" alt="old alt"> now.</p><p>Second paragraph.</p>';
    $title = 'Guide';
    $active = v2t_active($base, $title);
    $rebuilt = $active['revision']['source_skeleton'];
    foreach ($active['units'] as $unit) {
        if ($unit['field_name'] !== 'content') continue;
        $rebuilt = str_replace('<!--lisun-v2-unit:' . $unit['unit_key'] . '-->', $unit['source_html'], $rebuilt);
    }
    v2t_same($base, $rebuilt, 'active snapshot rebuilds the original source');

    $exact = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $base, $title, $active);
    v2t_check(!empty($exact['matches']) && $exact['reason'] === 'exact', 'exact source matches');

    $class_only = str_replace('<p>Visit', '<p class="lead" style="color:red">Visit', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $class_only, $title, $active);
    v2t_check(!empty($result['matches']) && $result['reason'] === 'format_only', 'class/style-only change stays format_only');

    $id_only = str_replace('<img ', '<img id="hero" width="100" height="50" ', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $id_only, $title, $active);
    v2t_check(!empty($result['matches']) && $result['reason'] === 'format_only', 'id/width/height-only change stays format_only');

    $reordered = str_replace('<a href="https://a.example/x" title="old tip">', '<a title="old tip" href="https://a.example/x">', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $reordered, $title, $active);
    v2t_check(!empty($result['matches']) && $result['reason'] === 'format_only', 'attribute reorder is format_only');

    $href_changed = str_replace('https://a.example/x', 'https://b.example/y', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $href_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'attributes_changed', 'href-only change is detected');

    $alt_changed = str_replace('alt="old alt"', 'alt="new alt"', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $alt_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'attributes_changed', 'alt-only change is detected');

    $title_changed = str_replace('title="old tip"', 'title="new tip"', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $title_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'attributes_changed', 'title-only change is detected');

    $data_changed = str_replace('<p>Second', '<p data-section="intro">Second', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $data_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'attributes_changed', 'data-* change is detected');

    $src_changed = str_replace('https://img.example/1.png', 'https://img.example/2.png', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $src_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'images_changed', 'img src change keeps images_changed');

    $image_and_href = str_replace(
        ['https://a.example/x', 'https://img.example/1.png'],
        ['https://b.example/y', 'https://img.example/2.png'],
        $base
    );
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $image_and_href, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'attributes_changed',
        'img src plus link href change must not take the images-only auto-sync path');

    $text_changed = str_replace('Second paragraph.', 'Second paragraph changed.', $base);
    $result = Lisun_Manual_V2_Runner::compare_source_to_active_revision(1, $text_changed, $title, $active);
    v2t_check(empty($result['matches']) && $result['reason'] === 'body_changed', 'text change still body_changed');
});

v2t_test('planner: href change forces only that unit to retranslate; style change reuses', function () {
    $base = '<p>Visit <a href="https://a.example/x">site</a> now.</p><p>Second paragraph.</p>';
    $title = 'Guide';
    $active = v2t_active($base, $title);

    $href_changed = str_replace('https://a.example/x', 'https://b.example/y', $base);
    $document = Lisun_Manual_V2_Unit_Extractor::extract($href_changed, 'content');
    $units = $document['units'];
    $units[] = Lisun_Manual_V2_Unit_Extractor::extract_plain($title, 'title', 'title');
    $plan = Lisun_Manual_V2_Planner::plan($units, $active, [], false);
    v2t_same(1, count($plan['pending']), 'exactly the changed href unit must be pending');
    v2t_same(2, $plan['reuse_count'], 'title + unchanged paragraph are reused');
    v2t_check(strpos($plan['pending'][0]['unit']['source_html'], 'b.example/y') !== false, 'pending unit has the new href');

    $class_changed = str_replace('<p>Visit', '<p class="lead">Visit', $base);
    $document = Lisun_Manual_V2_Unit_Extractor::extract($class_changed, 'content');
    $units = $document['units'];
    $units[] = Lisun_Manual_V2_Unit_Extractor::extract_plain($title, 'title', 'title');
    $plan = Lisun_Manual_V2_Planner::plan($units, $active, [], false);
    v2t_same(0, count($plan['pending']), 'class-only change must be fully reusable');
    v2t_same(3, $plan['reuse_count'], 'all units reused for class-only change');
});

v2t_test('planner: img src change in a text unit stays local (no retranslation)', function () {
    $base = '<p>See <img src="https://img.example/1.png" alt="one"> here.</p>';
    $title = 'Guide';
    $active = v2t_active($base, $title);
    $changed = str_replace('https://img.example/1.png', 'https://img.example/2.png', $base);
    $document = Lisun_Manual_V2_Unit_Extractor::extract($changed, 'content');
    $units = $document['units'];
    $units[] = Lisun_Manual_V2_Unit_Extractor::extract_plain($title, 'title', 'title');
    $plan = Lisun_Manual_V2_Planner::plan($units, $active, [], false);
    v2t_same(0, count($plan['pending']), 'img src change must not call the translator');
    foreach ($plan['reused'] as $unit) {
        if (($unit['field'] ?? '') !== 'content') continue;
        v2t_check(strpos($unit['target_template'], '2.png') !== false, 'target template gets the new img src');
    }
});

// ---------------------------------------------------------------------------
// 4) Google glossary cache is per terms fingerprint; failures are not cached
// ---------------------------------------------------------------------------
v2t_test('google glossary: different terms do not share cache; failures retried', function () {
    $GLOBALS['wpdb'] = null;
    $GLOBALS['options'] = [];
    $GLOBALS['options']['lisun_google_mode'] = 'v3_glossary';
    Lisun_Manual_V2_Google_Glossary::reset_cache();
    Lisun_Manual_Google_Auth::$failMode = '';
    Lisun_Manual_Google_Auth::$calls = 0;

    $termsA = [
        ['term_id' => 'a1', 'zh' => '电压', 'en' => 'voltage'],
        ['term_id' => 'a2', 'zh' => '电流', 'en' => 'current'],
    ];
    $termsB = [
        ['term_id' => 'b1', 'zh' => '功率', 'en' => 'power'],
        ['term_id' => 'b2', 'zh' => '电阻', 'en' => 'resistance'],
    ];
    $termsC = [['term_id' => 'c1', 'zh' => '频率', 'en' => 'frequency']];

    $nameA = Lisun_Manual_V2_Google_Glossary::ensure($termsA);
    v2t_check(is_string($nameA) && $nameA !== '', 'ensure(A) must return a glossary name');
    $calls = Lisun_Manual_Google_Auth::$calls;
    v2t_same($nameA, Lisun_Manual_V2_Google_Glossary::ensure($termsA), 'same terms reuse the cached name');
    v2t_same($calls, Lisun_Manual_Google_Auth::$calls, 'cache hit must not call the API');
    v2t_same($nameA, Lisun_Manual_V2_Google_Glossary::ensure(array_reverse($termsA)),
        'normalised (order-insensitive) terms hit the same cache');

    // A different per-document term set must not reuse A's cached glossary.
    Lisun_Manual_Google_Auth::$failMode = 'entries';
    $nameB = Lisun_Manual_V2_Google_Glossary::ensure($termsB);
    v2t_check(is_string($nameB) && $nameB !== '', 'ensure(B) must rebuild a glossary for B terms');
    v2t_check($nameB !== $nameA, 'a different terms set must not reuse A\'s cached glossary name');
    v2t_check(Lisun_Manual_Google_Auth::$calls > $calls, 'ensure(B) must not be served from A\'s cache');
    $calls = Lisun_Manual_Google_Auth::$calls;
    v2t_same($nameB, Lisun_Manual_V2_Google_Glossary::ensure($termsB), 'B terms are cached separately');
    v2t_same($calls, Lisun_Manual_Google_Auth::$calls, 'B cache hit must not call the API');

    // A failed ensure() must not be cached.
    Lisun_Manual_Google_Auth::$failMode = 'all';
    $failed = Lisun_Manual_V2_Google_Glossary::ensure($termsC);
    v2t_check(is_wp_error($failed), 'ensure(C) should surface the simulated API failure');
    Lisun_Manual_Google_Auth::$failMode = '';
    $retried = Lisun_Manual_V2_Google_Glossary::ensure($termsC);
    v2t_check(is_string($retried) && $retried !== '', 'a previous failure must not be reused');
});

v2t_test('google glossary: GET_LOCK mutex is released even when ensure fails', function () {
    $wpdb = new FakeWpdb();
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['options'] = ['lisun_google_mode' => 'v3_glossary'];
    Lisun_Manual_V2_Google_Glossary::reset_cache();
    Lisun_Manual_Google_Auth::$failMode = 'all';
    $terms = [['term_id' => 'z1', 'zh' => '电压', 'en' => 'voltage']];
    $result = Lisun_Manual_V2_Google_Glossary::ensure($terms);
    v2t_check(is_wp_error($result), 'ensure must fail when the stub API fails');
    v2t_same(1, $wpdb->lock_acquire_count, 'GET_LOCK must be requested');
    v2t_same(1, $wpdb->lock_release_count, 'RELEASE_LOCK must run in finally');
    Lisun_Manual_Google_Auth::$failMode = '';
    $GLOBALS['wpdb'] = null;
});

// ---------------------------------------------------------------------------
// 3) save_committed_revision concurrency guard (in-memory $wpdb)
// ---------------------------------------------------------------------------
v2t_test('repository: stale worker cannot overwrite a newer committed revision', function () {
    $GLOBALS['options'] = ['lisun_translation_v2_schema_version' => Lisun_Manual_V2_Schema::VERSION];
    $wpdb = new FakeWpdb();
    $GLOBALS['wpdb'] = $wpdb;
    $title = '标题';
    $content1 = '<p>你好</p>';
    $wpdb->set_post(7, $content1, $title);
    $h1 = Lisun_Manual_V2_Repository::source_hash($content1, $title);
    $unit1 = [
        'unit_key' => 'k1', 'field' => 'content', 'unit_type' => 'p', 'unit_order' => 0,
        'source_text' => '你好', 'source_html' => '<p>你好</p>',
        'source_hash' => hash('sha256', '<p>你好</p>'),
        'target_template' => '<p>Hello</p>', 'occurrence_signature' => '', 'status' => 'translated',
    ];
    $documents = 'wp_lisun_translation_documents';
    $revisions = 'wp_lisun_translation_revisions';

    $rev1 = Lisun_Manual_V2_Repository::save_committed_revision(7, $h1, $content1, [$unit1], 0, null, 0, $h1);
    v2t_check(is_int($rev1) && $rev1 > 0, 'first commit must succeed: '
        . (is_wp_error($rev1) ? $rev1->get_error_message() : ''));
    v2t_same($rev1, (int) $wpdb->tables[$documents][0]['active_revision_id'], 'active revision after first commit');
    v2t_same(1, $wpdb->count_rows($revisions), 'one revision row');

    // Source is edited and a new worker commits a revision for the new source.
    $content2 = '<p>你好，新内容</p>';
    $wpdb->set_post(7, $content2, $title);
    $h2 = Lisun_Manual_V2_Repository::source_hash($content2, $title);
    $unit2 = $unit1;
    $unit2['source_text'] = '你好，新内容';
    $unit2['source_html'] = $content2;
    $unit2['source_hash'] = hash('sha256', $content2);
    $rev2 = Lisun_Manual_V2_Repository::save_committed_revision(7, $h2, $content2, [$unit2], 0, null, $rev1, $h2);
    v2t_check(is_int($rev2) && $rev2 > $rev1, 'legit re-translation of the new source must succeed: '
        . (is_wp_error($rev2) ? $rev2->get_error_message() : ''));
    v2t_same($rev2, (int) $wpdb->tables[$documents][0]['active_revision_id'], 'active revision is rev2');
    v2t_same($h2, $wpdb->tables[$documents][0]['source_hash'], 'document hash is the new source hash');
    v2t_same(2, $wpdb->count_rows($revisions), 'two revision rows');

    // The old worker (source h1 / revision rev1) now finishes late.
    $stale = Lisun_Manual_V2_Repository::save_committed_revision(7, $h1, $content1, [$unit1], 0, null, $rev1, $h1);
    v2t_check(is_wp_error($stale), 'old worker commit must be refused');
    v2t_same('v2_source_changed', $stale->get_error_code(), 'stale source error code');
    v2t_same($rev2, (int) $wpdb->tables[$documents][0]['active_revision_id'], 'active revision untouched');
    v2t_same($h2, $wpdb->tables[$documents][0]['source_hash'], 'document hash untouched');
    v2t_same(2, $wpdb->count_rows($revisions), 'no partial revision row written');

    // Even for the same live source, a worker that based on rev1 is refused
    // after rev2 became active (concurrent glossary-apply protection).
    $conflict = Lisun_Manual_V2_Repository::save_committed_revision(7, $h2, $content2, [$unit2], 0, null, $rev1, $h2);
    v2t_check(is_wp_error($conflict), 'expected_revision_id mismatch must be refused');
    v2t_same('v2_revision_conflict', $conflict->get_error_code(), 'revision conflict error code');
    v2t_same($rev2, (int) $wpdb->tables[$documents][0]['active_revision_id'], 'active revision still rev2');
    v2t_same(2, $wpdb->count_rows($revisions), 'revision conflict writes nothing');

    // A re-translation of the same (new) source based on the current rev2 is legal.
    $rev3 = Lisun_Manual_V2_Repository::save_committed_revision(7, $h2, $content2, [$unit2], 0, null, $rev2, $h2);
    v2t_check(is_int($rev3) && $rev3 > $rev2, 'same-source retranslation from the current revision is allowed');
    v2t_same($rev3, (int) $wpdb->tables[$documents][0]['active_revision_id'], 'active revision is rev3');

    // Legacy caller (no expected args) is still stopped by the live-source check.
    $legacy = Lisun_Manual_V2_Repository::save_committed_revision(7, $h1, $content1, [$unit1], 0);
    v2t_check(is_wp_error($legacy) && $legacy->get_error_code() === 'v2_source_changed',
        'legacy stale caller must be refused by live source hash comparison');
    v2t_same(3, $wpdb->count_rows($revisions), 'legacy refusal writes nothing');

    // Inconsistent expected_source_hash argument is refused.
    $inconsistent = Lisun_Manual_V2_Repository::save_committed_revision(7, $h2, $content2, [$unit2], 0, null, null, $h1);
    v2t_check(is_wp_error($inconsistent) && $inconsistent->get_error_code() === 'v2_source_conflict',
        'expected_source_hash different from submitted source_hash is a conflict');

    // Fallback when no live source can be read: refuse overwriting an active
    // revision whose source_hash differs; same-source is still allowed.
    $wpdb->posts = '';
    $fallback = Lisun_Manual_V2_Repository::save_committed_revision(7, $h1, $content1, [$unit1], 0);
    v2t_check(is_wp_error($fallback) && $fallback->get_error_code() === 'v2_source_conflict',
        'without a live source read, a different hash must not overwrite the active revision');
    $same = Lisun_Manual_V2_Repository::save_committed_revision(7, $h2, $content2, [$unit2], 0);
    v2t_check(is_int($same) && $same > $rev3, 'same-source legacy retranslation is still allowed');
    $wpdb->posts = 'wp_posts';
    $GLOBALS['wpdb'] = null;
});

if (!class_exists('Lisun_Manual_Glossary')) {
    class Lisun_Manual_Glossary {
        public static $terms = [];
        public static $default_terms = [];
        public static $clear_calls = 0;
        public static function is_enabled() { return true; }
        public static function get_all() { return self::$terms; }
        public static function terms_for_post($post_id) { return self::$default_terms; }
        public static function clear_post_term_override($post_id) { self::$clear_calls++; }
    }
}

v2t_test('glossary selection snapshot survives conflict retry and distinguishes empty from unspecified', function () {
    Lisun_Manual_Glossary::$terms = [
        ['term_id' => 't1', 'zh' => '电压', 'en' => 'Voltage'],
        ['term_id' => 't2', 'zh' => '电流', 'en' => 'Current'],
    ];
    Lisun_Manual_Glossary::$default_terms = [Lisun_Manual_Glossary::$terms[0]];
    Lisun_Manual_Glossary::$clear_calls = 0;

    $from_default = Lisun_Manual_V2_Runner::resolve_document_terms(55, null);
    v2t_same(['t1'], array_column($from_default, 'term_id'), 'null snapshot uses terms_for_post');
    v2t_same(1, Lisun_Manual_Glossary::$clear_calls, 'normal attempt consumes the one-shot override');

    // A retried job passes its persisted selection. An explicit empty snapshot
    // must not fall back to the post's defaults (which could re-enable a term
    // the user excluded for that run).
    $explicit_empty = Lisun_Manual_V2_Runner::resolve_document_terms(55, []);
    v2t_same([], $explicit_empty, 'explicit empty glossary snapshot stays empty');
    $explicit = Lisun_Manual_V2_Runner::resolve_document_terms(55, ['t2', 'missing']);
    v2t_same(['t2'], array_column($explicit, 'term_id'), 'persisted IDs filter to currently valid terms');
});

v2t_test('numeric lists keep comma and dunhao separators during transport and publication cleanup', function () {
    $source = '<p>Set the clock to 0，24，48，100，500 or 101、201、401 for the test.</p>';
    $document = Lisun_Manual_V2_Unit_Extractor::extract($source, 'content');
    v2t_check(!is_wp_error($document), 'number-list fixture extracts');
    $prepared = Lisun_Manual_V2_Unit_Transport::prepare($document['units'][0], []);
    v2t_check(strpos($prepared['xml'], '0, 24, 48, 100, 500') !== false, 'Chinese comma list is separated before translation');
    v2t_check(strpos($prepared['xml'], '101, 201, 401') !== false, 'dunhao list is separated before translation');
    v2t_check(strpos($prepared['xml'], '48100') === false, 'adjacent list values are never glued');

    $published = Lisun_Manual_Content_Structure::normalize_numeric_separators(
        '<p>Set the clock to 0, 24, 48, 100, 500 and 101、201、401.</p>'
    );
    v2t_same(
        '<p>Set the clock to 0, 24, 48, 100, 500 and 101, 201, 401.</p>',
        $published,
        'publication cleanup preserves ASCII commas and normalizes Chinese separators'
    );
});

v2t_test('table cell rowspan and colspan sync without replacing translated text', function () {
    $source = '<table><tbody>'
        . '<tr><th align="center">Symptom</th><th>Cause</th></tr>'
        . '<tr><td rowspan="2" colspan="1" align="center">No flame</td><td>Gas valve closed</td></tr>'
        . '<tr><td>Flow too low</td></tr>'
        . '</tbody></table>';
    $translated = '<table><tbody>'
        . '<tr><th align="center">Symptom</th><th>Cause</th></tr>'
        . '<tr><td align="center">No flame when pressed</td><td>Gas valve closed</td></tr>'
        . '<tr><td>Flow too low</td></tr>'
        . '</tbody></table>';
    $synced = Lisun_Manual_Content_Structure::sync_table_cells($source, $translated);
    v2t_check(strpos($synced, '<td rowspan="2" colspan="1" align="center">No flame when pressed</td>') !== false,
        'current source cell attributes are projected while translation text remains intact');
    v2t_check(strpos($synced, '<td align="center">No flame when pressed') === false,
        'old cell wrapper without merged rows is replaced');

    $mismatch = '<table><tr><td>only one cell</td></tr></table>';
    v2t_same($mismatch, Lisun_Manual_Content_Structure::sync_table_cells($source, $mismatch),
        'mismatched table structure is left unchanged rather than guessed');
});

v2t_test('planner incremental reuse refreshes table cell wrapper from current source', function () {
    $source = '<table><tbody>'
        . '<tr><td rowspan="4" align="center">Ignition button held down</td><td>Cause</td></tr>'
        . '<tr><td>Second cause</td></tr></tbody></table>';
    $active = v2t_active($source, 'Burner manual');
    foreach ($active['units'] as &$unit) {
        if (($unit['unit_type'] ?? '') === 'td'
            && strpos((string) ($unit['source_text'] ?? ''), 'Ignition button') !== false) {
            $unit['target_template'] = '<td align="center">No flame when the ignition button is held down</td>';
        }
    }
    unset($unit);

    $document = Lisun_Manual_V2_Unit_Extractor::extract($source, 'content');
    $units = $document['units'];
    $units[] = Lisun_Manual_V2_Unit_Extractor::extract_plain('Burner manual', 'title', 'title');
    $plan = Lisun_Manual_V2_Planner::plan($units, $active, [], false);
    $found = false;
    foreach ($plan['reused'] as $unit) {
        if (($unit['unit_type'] ?? '') === 'td'
            && strpos((string) ($unit['target_template'] ?? ''), 'No flame when') !== false) {
            $found = true;
            v2t_check(strpos((string) $unit['target_template'], '<td rowspan="4" align="center">') === 0,
                'reused translation receives current source rowspan wrapper');
            v2t_check(strpos((string) $unit['target_template'], 'No flame when the ignition button is held down') !== false,
                'reused English translation is retained');
        }
    }
    v2t_check($found, 'translated table cell is reused instead of calling the provider again');
});

echo "\n";
echo sprintf("%d passed, %d failed\n", $GLOBALS['v2t_passed'], $GLOBALS['v2t_failures']);
if ($GLOBALS['v2t_failures'] > 0) exit(1);
echo "translation-v2 regression OK\n";
