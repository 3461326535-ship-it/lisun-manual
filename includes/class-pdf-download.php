<?php
/**
 * 说明书 PDF 下载（2026-11-09 新增）
 * 详情页「下载 PDF」按钮 -> 服务端用 chrome-headless-shell 按 @page 打印版式生成 -> 缓存 -> 附件流下载
 *
 * 流程（利用 template_redirect 优先级，天然复用密码门的授权判定）：
 *   1. 浏览器点击按钮     POST /manual/slug/?lisun_pdf=1
 *      优先级 1 的 Lisun_Manual_Access_Control::access_check 先跑，未授权者只会看到登录页；
 *   2. 授权后同一请求直接下载，避免多语言站跳转到主站丢失登录状态。
 *   3. 仅在缓存未命中时签发本机渲染令牌，生成后清理。
 *   4. chrome 渲染时带 lisun_pdf_render=1&令牌，优先级 0 校验通过后摘掉密码门，
 *      让无 cookie 的 chrome 能拿到完整页面（仅允许 127.0.0.1 本机发起）。
 *
 * 缓存：默认放在站点根目录（ABSPATH）之外的同级目录
 *   dirname(ABSPATH)/lisun-manual-pdf-cache-<站点目录名>/
 *   可用 wp-config.php 常量 LISUN_MANUAL_PDF_CACHE_DIR 或过滤器
 *   lisun_manual_pdf_cache_dir 覆盖为其它 webroot 外目录。
 *   文件名 {post_id}-{md5}-{hmac}.pdf，hmac 用站点密钥派生，无法仅凭公开信息推导。
 *   旧版 wp-content/uploads/lisun-pdf/ 里的缓存不再被使用（不自动删除）。
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lisun_Manual_Pdf_Download {

    /* 渲染令牌有效期（秒）。必须明显大于 GEN_WAIT + GEN_TIMEOUT：
       maybe_download 在拿到全局锁后、Chrome 渲染前还会续签一次，避免排队后过期。 */
    const TOKEN_TTL  = 600;
    /* Chrome 单次渲染的最长执行时间（秒），与 generate() 的 set_time_limit 一致。 */
    const GEN_TIMEOUT = 180;
    const Q_DOWNLOAD = 'lisun_pdf';
    const Q_TOKEN    = 'lisun_pdf_token';
    const Q_RENDER   = 'lisun_pdf_render';
    /* 2026-11-09 多站部署：默认路径仅作兜底，可用 wp-config.php 的
       LISUN_MANUAL_CHROME_BIN 常量覆盖，或 filter lisun_manual_chrome_bin。
       取用请走 self::chrome_bin()，不要再直接引用本常量。 */
    const CHROME_DEFAULT = '/opt/lisun-pdf-poc/chrome-headless-shell-linux64/chrome-headless-shell';
    /* 2026-11-10 渲染提速：主题全局加载的第三方统计/营销脚本（百度统计、360、
       百度爱番番等）对 PDF 内容无用，却会让 chrome 干等 load 事件（首生成约 9s→6s）。
       渲染时把这些域解析到 0.0.0.0 使其快速失败；站点可经 filter lisun_manual_chrome_block_hosts 覆盖。 */
    const BLOCK_HOSTS = [
        'hm.baidu.com',                // 百度统计
        'banti-static.cdn.bcebos.com', // 百度爱番番/商桥
        'jspassport.ssl.qhimg.com',    // 360 安全卫士
        's.ssl.qhres2.com',            // 360 静态资源
    ];
    /* 2026-11-09 缓存版本：生成逻辑变化时 +1，旧缓存自动失效。
       v2 = 加入 PDF 书签（--generate-pdf-document-outline） */
    const CACHE_VER  = 5;   // Shared captions and updated print layout, including manuals without icons.
    /* 2026-11-09 全局排队：同时只允许 1 份生成（单份峰值约 1GB），
       排队等待上限（秒），超时直接失败并让前端提示重试 */
    const GEN_WAIT   = 90;

    private static $last_error = '';

    /**
     * 2026-11-09 全局生成锁：串行化所有文章的 chrome 生成，避免并发吃光内存。
     * 拿不到锁文件时降级为不排队（宁可变慢，不可整体不可用）。
     *
     * @return resource|null 锁句柄，null 表示未取得（超时或无法创建）
     */
    private static function acquire_global_lock($dir) {
        $fp = @fopen($dir . '/.generation.lock', 'c');
        if (!$fp) {
            return null;
        }
        $deadline = microtime(true) + self::GEN_WAIT;
        while (!flock($fp, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($fp);
                return null;
            }
            usleep(300000); // 0.3s 轮询
        }
        return $fp;
    }

    private static function release_global_lock($fp) {
        if (!$fp) {
            return;
        }
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** 实际使用的 chrome 可执行文件路径（多站部署时可覆盖） */
    private static function chrome_bin() {
        if (defined('LISUN_MANUAL_CHROME_BIN') && LISUN_MANUAL_CHROME_BIN) {
            return (string) LISUN_MANUAL_CHROME_BIN;
        }
        return (string) apply_filters('lisun_manual_chrome_bin', self::CHROME_DEFAULT);
    }

    /** 渲染时屏蔽的第三方域名（统计/营销脚本，对 PDF 无用），可经 filter 覆盖 */
    private static function blocked_hosts() {
        return (array) apply_filters('lisun_manual_chrome_block_hosts', self::BLOCK_HOSTS);
    }

    public const TRANSLATION_LANGS = 'af am ar az be bg bn bs ca ceb co cs cy da de el eo es et eu fa fi fil fr fy ga gd gl gu ha haw hi hmn hr ht hu hy id ig is it iw he ja jv ka kk km kn ko ku ky la lb lo lt lv mg mi mk ml mn mr ms mt my ne nl no pa pl ps pt ro ru sd si sk sl sm sn so sq sr st su sv sw ta te tg th tl tr uk ur uz vi xh yi yo zh-cn zh-tw zu';

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'authorize_print_preview'], 0);
        add_action('template_redirect', [__CLASS__, 'maybe_render_page'], 0);
        add_action('template_redirect', [__CLASS__, 'maybe_download'], 2);

        /* 2026-11-10 后台预热：内容更新即废弃旧缓存，交给 cron 预热在后台重新生成 */
        add_action('save_post_manual', [__CLASS__, 'on_manual_saved'], 20, 3);
    }

    /* ---------------- chrome 渲染通道 ---------------- */

    /**
     * chrome 无 cookie 拉取页面：带有效令牌且来自本机时，摘掉密码门
     */
    private static $locale = '';

    // The translated print document runs without JS. Supply the same markup
    // as single-manual.php before applying the print rules in front.css.
    private static function translated_headings($html) {
        return preg_replace_callback(
            '~<table\b[^>]*>.*?</table>(*SKIP)(*F)|<h([2-5])\b([^>]*)>(.*?)</h\1>~is',
            static function ($m) {
                $text = trim(html_entity_decode(wp_strip_all_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $level = (int) $m[1] - 1;
                if (preg_match('/^\s*(?:第)?(\p{Nd}+(?:[.．、٫]\p{Nd}+)*)(?:章|節|节)?[\s.．、。]*/u', $text, $n)) {
                    $level = min(4, count(preg_split('/[.．、٫]/u', $n[1])));
                } elseif (!preg_match('/\blisun-num-lv([1-4])\b/', $m[2], $existing)) {
                    return $m[0];
                } else {
                    $level = (int) $existing[1];
                }
                $tag = 'h' . ($level + 1);
                $open = new WP_HTML_Tag_Processor('<' . $tag . $m[2] . '>');
                if (!$open->next_tag()) return $m[0];
                $open->add_class('lisun-num-heading');
                $open->add_class('lisun-num-lv' . $level);
                $body = $m[3];
                if ($level === 2 && isset($n[1]) && strpos($body, 'lisun-num-badge') === false) {
                    $rest = preg_replace('/^((?:\s*<[^>]+>)*)\s*(?:第)?' . preg_quote($n[1], '/') . '(?:節|节)?[\s.．、。]*/u', '$1', $body, 1, $removed);
                    $body = '<span class="lisun-num-badge">' . esc_html($n[1]) . '</span> '
                        . ($removed ? $rest : esc_html(substr($text, strlen($n[0]))));
                }
                return $open->get_updated_html() . $body . '</' . $tag . '>';
            },
            $html
        ) ?? $html;
    }

    // Only local code is allowed in the print renderer. Do not run scripts from the translation proxy.
    private static function print_script($with_video) {
        $assets = dirname(__DIR__) . '/assets/js/';
        $js = file_get_contents($assets . 'manual-figures.js') . <<<'JS'
        document.querySelectorAll('.lisun-manual-content table').forEach(function(table) {
            if (table.closest('.table-wrapper, .table-scroll-container')) return;
            var wrapper = document.createElement('div');
            wrapper.className = 'table-wrapper';
            var inner = document.createElement('div');
            inner.className = 'table-scroll-container';
            table.parentNode.insertBefore(wrapper, table);
            wrapper.appendChild(inner);
            inner.appendChild(table);
        });
JS;
        if ($with_video) {
            $js .= "\n" . file_get_contents($assets . 'qrcode.js') . "\n;" . file_get_contents($assets . 'manual-qr.js');
        }
        return str_replace("\r\n", "\n", $js);
    }

    // A short-lived POST ticket grants access only to the HTML of this published manual.
    // Never send a WordPress login cookie to the translation proxy.
    public static function authorize_print_preview() {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || ($_POST['lisun_print_preview'] ?? '') !== '1'
            || isset($_GET[self::Q_DOWNLOAD]) || isset($_GET[self::Q_RENDER])
            || !is_singular('manual')) return;
        $ticket = $_POST['lm_print_ticket'] ?? '';
        if (!is_string($ticket) || !preg_match('/^[a-zA-Z0-9]{48}$/D', $ticket)) return;
        $key = 'lm_preview_' . hash('sha256', $ticket);
        $id = (int) get_the_ID();
        if (!$id || (int) get_transient($key) !== $id || get_post_status($id) !== 'publish') return;
        delete_transient($key);
        nocache_headers();
        remove_action('template_redirect', ['Lisun_Manual_Access_Control', 'access_check'], 1);
    }

    // Only request the canonical manual path on an approved translation host.
    private static function translated_html($post_id) {
        $lang = self::$locale;
        $base = 'https://' . $lang . '.lisungroup.com';
        $parts = wp_parse_url(get_permalink($post_id));
        if (!$parts || empty($parts['path']) || $parts['path'][0] !== '/') return false;
        $url = $base . $parts['path'];
        if (!empty($parts['query'])) $url .= '?' . $parts['query'];
        $headers = ['Cache-Control' => 'no-store'];
        $body = ['lisun_print_preview' => '1'];
        $key = null;
        if (get_option('lisun_password_enabled', false)) {
            if (current_user_can('manage_options') || current_user_can('edit_post', $post_id)) {
                if (get_post_status($post_id) !== 'publish') return false;
                $body['lm_print_ticket'] = wp_generate_password(48, false, false);
                $key = 'lm_preview_' . hash('sha256', $body['lm_print_ticket']);
                if (!set_transient($key, (int) $post_id, 60)) return false;
            } else {
                $cookie = $_COOKIE['lisun_manual_auth'] ?? '';
                if (!is_string($cookie) || $cookie === '') return false;
                $headers['Cookie'] = 'lisun_manual_auth=' . rawurlencode($cookie);
            }
        }
        try {
            $response = wp_remote_post(add_query_arg('lm_preview', wp_generate_password(24, false, false), $url), [
                'timeout' => 28, 'redirection' => 0, 'limit_response_size' => 8000000,
                'headers' => $headers,
                'body' => $body,
            ]);
        } finally {
            if ($key !== null) delete_transient($key);
        }
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return false;
        $html = wp_remote_retrieve_body($response);
        if (strtolower(wp_remote_retrieve_header($response, 'content-language')) !== $lang ||
            !preg_match('~<main[^>]*class="lisun-manual-single"[^>]*>.*?</main>~is', $html, $match) ||
            strpos($match[0], 'lisun-manual-content') === false) return false;
        $main = preg_replace('~<(script|iframe|object)\b[^>]*>.*?</\1>~is', '', $match[0]);
        $main = self::translated_headings($main);
        $main = str_ireplace([$base.'/', 'loading="lazy"'], ['https://www.lisungroup.com/', 'loading="eager"'], $main);
        preg_match('~<h1[^>]*>(.*?)</h1>~is', $main, $heading);
        $title = trim(wp_strip_all_tags($heading[1] ?? ''));
        if (!$title || $title === get_the_title($post_id) && strpos($main, "User's Manual") !== false) return false;
        $css = file_get_contents(dirname(__DIR__) . '/assets/css/front.css');
        $css .= file_get_contents(dirname(__DIR__) . '/assets/css/manual-detail.css');
        $css .= '@media print {
            html,body { margin:0; padding:0 }
            * { box-sizing:border-box }
            .lisun-video-block h3 { font-weight:400; line-height:1.4 }
            .lisun-video-qr-url a { color:#333; text-decoration:none; font-size:10pt; overflow-wrap:anywhere }
            .lisun-dl-sub-title::before { box-sizing:content-box }
            .lisun-manual-single article > header .lisun-manual-model { line-height:1.45 }
            .lisun-manual-content .lisun-num-badge { white-space:nowrap }
            .lisun-manual-content .table-wrapper, .lisun-manual-content .table-scroll-container {
                overflow:visible!important; min-width:0!important; max-width:100%!important;
            }
            .lisun-manual-content .table-scroll-container table { min-width:0!important; max-width:100%!important }
        }';
        // Inline CSS has no stylesheet base URL. Embed the original print artwork.
        foreach (['print-header.png', 'icon-globe.png', 'icon-mail.png'] as $asset) {
            $png = file_get_contents(dirname(__DIR__) . '/assets/img/' . $asset);
            if (!$png) return false;
            $css = str_replace('../img/' . $asset, 'data:image/png;base64,' . base64_encode($png), $css);
        }
        preg_match('~<p[^>]*class="lisun-manual-subtitle"[^>]*>(.*?)</p>~is', $main, $sub);
        $subtitle = trim(html_entity_decode(wp_strip_all_tags($sub[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $label = ['vi'=>'Hướng dẫn sử dụng','ja'=>'取扱説明書'][$lang] ?? ($subtitle ?: "User's Manual");
        $size = min(16, max(10, 310 / max(1, mb_strwidth($label, 'UTF-8'))));
        $label = wp_json_encode($label, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $script = self::print_script(strpos($main, 'class="lisun-video-qr-code"') !== false);
        return '<!doctype html><html lang="'.esc_attr($lang).'"><head><meta charset="utf-8"><title>'.esc_html($title).'</title><style>'.$css
            .' @page{@top-left{content:'.$label.';font-size:'.$size.'pt;padding-top:14mm}} img{max-width:100%}</style></head>'
            .'<body class="single-manual"><div class="lisun-manual-wrap">'.$main.'</div><script>'.$script.'</script></body></html>';
    }

    public static function maybe_render_page() {
        if (!isset($_GET[self::Q_RENDER]) || !is_singular('manual')) {
            return;
        }
        $post_id = (int) get_the_ID();
        $token   = (string) ($_GET[self::Q_TOKEN] ?? '');
        if (!self::token_valid($token, $post_id, true)) {
            return;
        }
        if (isset($_GET['lm_local'])) {
            $html = get_transient('lm_html_' . md5($_GET[self::Q_TOKEN]));
            if (!$html) { status_header(503); exit; }
            self::mark_render_authorized($token, $post_id);
            nocache_headers();
            $script = self::print_script(strpos((string) $html, 'class="lisun-video-qr-code"') !== false);
            $hash = base64_encode(hash('sha256', $script, true));
            header("Content-Security-Policy: default-src 'none'; script-src 'sha256-$hash'; style-src 'unsafe-inline'; img-src 'self' data: https://www.lisungroup.com https://www.lisungroup.cn; font-src 'self' data:; base-uri 'none'");
            header('Content-Type: text/html; charset=UTF-8');
            if ($html) echo $html;
            exit;
        }
        /* 记录“本次 Chrome 请求确实通过了令牌 + 本机校验”。generate() 只接受带此标记的
           PDF；若令牌在排队期间失效，access_check 返回 401 页面，这里不会执行 → 不会缓存。 */
        self::mark_render_authorized($token, $post_id);
        remove_action('template_redirect', ['Lisun_Manual_Access_Control', 'access_check'], 1);
        // 仅供页面内容核对/排错的标记（不含令牌原文），不会出现在 PDF 正文中。
        add_action('wp_head', static function () use ($token) {
            echo '<meta name="lisun-pdf-render-check" content="' . esc_attr(substr(hash('sha256', $token), 0, 16)) . "\">\n";
        }, 1);
        nocache_headers();
    }

    /* ---------------- 下载通道 ---------------- */

    /**
     * PHP-only entry point for an already authorized business workflow.
     * No HTTP hooks. The caller must recheck session and product access
     * for this exact manual at download time. Never expose render tokens.
     * On success send_file ends the request. On failure return WP_Error.
     */
    public static function deliver_authorized_manual($post_id, callable $authorize) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || get_post_type($post_id) !== 'manual'
            || get_post_status($post_id) !== 'publish' || $authorize($post_id) !== true) {
            return new WP_Error('manual_access_denied');
        }
        $file = self::cache_file_for($post_id);
        if (!$file || !self::has_fresh_pdf($post_id) || !self::is_valid_pdf_file($file)) {
            if ($file && is_file($file) && !self::is_valid_pdf_file($file)) {
                self::delete_cached_pdf($post_id);
            }
            $token = self::issue_token($post_id);
            try {
                $file = self::ensure_pdf($post_id, $token);
            } finally {
                self::delete_token($token);
            }
        }
        if (!self::is_valid_pdf_file($file) || !self::has_fresh_pdf($post_id)) {
            return new WP_Error('manual_pdf_unavailable');
        }
        if ($authorize($post_id) !== true || get_post_status($post_id) !== 'publish') {
            return new WP_Error('manual_access_denied');
        }
        self::send_file($file, $post_id);
    }

    public static function maybe_download() {
        if (!isset($_GET[self::Q_DOWNLOAD]) || !is_singular('manual')) {
            return;
        }
        $post_id = (int) get_the_ID();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            status_header(405);
            header('Allow: POST');
            exit;
        }
        if (isset($_GET['lisun_pdf_json'])) {
            $lang = sanitize_key($_POST['lm_lang'] ?? '');
            $allowed = explode(' ', self::TRANSLATION_LANGS);
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($lang, $allowed, true)
                || ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://' . $lang . '.lisungroup.com') {
                status_header(403);
                exit;
            }
            self::$locale = $lang;
        }
        if (self::has_fresh_pdf($post_id)) {
            $file = self::cache_file_for($post_id);
        } else {
            $token = self::issue_token($post_id);
            try {
                $file = self::ensure_pdf($post_id, $token);
            } finally {
                self::delete_token($token);
            }
        }
        if (!$file) {
            wp_die(
                esc_html(self::$last_error ?: 'PDF 生成失败，请稍后重试 / PDF generation failed.'),
                'PDF 生成失败',
                ['response' => 503]
            );
        }
        self::send_file($file, $post_id);
    }

    private static function token_key($token) {
        return 'lisun_pdf_t_' . md5((string) $token);
    }

    private static function render_flag_key($token) {
        return 'lisun_pdf_r_' . md5((string) $token);
    }

    /** 签发渲染令牌，返回原始 token 字符串。 */
    private static function issue_token($post_id) {
        $token = wp_generate_password(40, false, false);
        set_transient(self::token_key($token), ['pid' => (int) $post_id], self::TOKEN_TTL);
        return $token;
    }

    /** 续签：等待全局锁之后、真正渲染之前调用，让 Chrome 的授权请求仍然有效。 */
    private static function renew_token($token, $post_id) {
        if (!is_string($token) || strlen($token) < 20) {
            return false;
        }
        return (bool) set_transient(self::token_key($token), ['pid' => (int) $post_id], self::TOKEN_TTL);
    }

    private static function delete_token($token) {
        if (is_string($token) && $token !== '') {
            delete_transient(self::token_key($token));
        }
    }

    private static function mark_render_authorized($token, $post_id) {
        set_transient(
            self::render_flag_key($token),
            ['pid' => (int) $post_id, 'at' => time()],
            self::TOKEN_TTL
        );
    }

    /** 读取并消费本次渲染授权标记（一次性）。 */
    private static function consume_render_authorization($token, $post_id) {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $key  = self::render_flag_key($token);
        $flag = get_transient($key);
        delete_transient($key);
        return is_array($flag) && (int) ($flag['pid'] ?? 0) === (int) $post_id;
    }

    private static function token_valid($token, $post_id, $require_local) {
        if (!$token || strlen($token) < 20) {
            return false;
        }
        $data = get_transient(self::token_key($token));
        if (!$data || (int) ($data['pid'] ?? 0) !== (int) $post_id) {
            return false;
        }
        if ($require_local) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
                return false;
            }
        }
        return true;
    }

    /* ---------------- 生成与缓存 ---------------- */

    private static function ensure_pdf($post_id, $token) {
        $dir = self::cache_dir();
        if ($dir === '') {
            self::$last_error = 'PDF 缓存目录不可用。请在 wp-config.php 定义 LISUN_MANUAL_PDF_CACHE_DIR，'
                . '指向 web 根目录之外、PHP 可写且在 open_basedir 允许范围内的目录。';
            return false;
        }
        $file = self::cache_file_for($post_id);
        if ($file === '') {
            return false;
        }
        $fresh = (int) get_post_modified_time('U', true, $post_id);

        if (file_exists($file) && filemtime($file) >= $fresh) {
            return $file;
        }

        // flock 防并发重复生成：后来的请求等锁，拿到锁后先看缓存是否已就绪
        $lock = @fopen($file . '.lock', 'w');
        if ($lock) {
            flock($lock, LOCK_EX);
            if (file_exists($file) && filemtime($file) >= $fresh) {
                flock($lock, LOCK_UN);
                fclose($lock);
                return $file;
            }
        }

        /* 2026-11-09 排队：不同文章之间也串行，防止并发 chrome 打爆内存 */
        $global = self::acquire_global_lock($dir);
        if (!$global) {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            self::$last_error = '服务器正在生成其他说明书，排队超时，请稍后重试';
            return false;
        }

        /* 排队（每篇锁 + 全局锁）可能已经花掉数十秒；拿到全局锁后、Chrome 渲染前
           续签一次令牌，保证 maybe_render_page() 看到的令牌仍然有效。
           令牌仍由当前请求持有（前台下载链接里的 token，或 prewarm 刚签发的 token）。 */
        self::renew_token($token, $post_id);

        $ok = self::generate($post_id, $token, $file);
        self::release_global_lock($global);

        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        /* 2026-11-09 清掉同文章的历史缓存（版本升级或正文改动后残留，单份可达数 MB） */
        if ($ok) {
            foreach ((array) glob($dir . '/' . (int) $post_id . '-*.pdf') as $stale) {
                if ($stale !== $file && preg_match('/^[0-9]+-([a-z]{2,3}(?:-[a-z]{2})?-)?(?:[a-f0-9]{32}-)?[a-f0-9]{32}\\.pdf$/', basename($stale), $m) && ($m[1] ?? '') === (self::$locale ? self::$locale . '-' : '')) {
                    @unlink($stale);
                }
            }
        }

        return $ok ? $file : false;
    }

    private static function generate($post_id, $token, $file) {
        $chrome = self::chrome_bin();
        if (!file_exists($chrome)) {
            self::$last_error = '服务器未找到 chrome-headless-shell：' . $chrome
                . '（可用 wp-config.php 的 LISUN_MANUAL_CHROME_BIN 指定实际路径）';
            return false;
        }
        // 宝塔面板常禁用 exec/putenv/proc_open（安全设置）。缺了就无法启动 chrome。
        // putenv 缺失只影响 HOME 环境变量（用 --user-data-dir 兜底），exec 缺失则无法生成。
        if (!function_exists('exec')) {
            self::$last_error = '站点 PHP 已禁用 exec()（宝塔「PHP 禁用函数」），无法调用 chrome 生成 PDF。'
                . '请在面板解除 exec（建议连同 putenv、proc_open）后重试。';
            return false;
        }
        if (function_exists('putenv')) {
            putenv('HOME=' . sys_get_temp_dir());
        }

        $permalink = get_permalink($post_id);
        $host      = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $tmp       = $file . '.tmp.' . getmypid() . '.pdf';
        $profile   = sys_get_temp_dir() . '/lisun-chrome-' . getmypid();
        $render    = add_query_arg([self::Q_RENDER => '1', self::Q_TOKEN => $token], $permalink);

        if (self::$locale) {
            $html = self::translated_html($post_id);
            if (!$html || !set_transient('lm_html_' . md5($token), $html, 120)) {
                self::$last_error = 'Translation unavailable';
                return false;
            }
            $render = add_query_arg('lm_local', '1', $render);
        }

        /* 2026-11-10 渲染提速：本站走本机 127.0.0.1（绕过 CDN/公网），
           第三方统计脚本解析到 0.0.0.0 快速失败，避免拖慢 load 事件。 */
        $resolve = ['MAP ' . $host . ' 127.0.0.1'];
        foreach (self::blocked_hosts() as $blocked) {
            if (is_string($blocked) && $blocked !== '' && $blocked !== $host) {
                $resolve[] = 'MAP ' . $blocked . ' 0.0.0.0';
            }
        }

        $cmd = escapeshellarg($chrome)
            . ' --headless --no-sandbox --disable-dev-shm-usage --hide-scrollbars'
            . ' --no-pdf-header-footer --run-all-compositor-stages-before-draw'
            /* 2026-11-09 PDF 书签：按标题层级（h1-h6）生成大纲，Chrome 126+ 支持；
               低版本 chrome 忽略该开关，不影响生成 */
            . ' --generate-pdf-document-outline'
            . ' --user-data-dir=' . escapeshellarg($profile)
            . ' --host-resolver-rules=' . escapeshellarg(implode(', ', $resolve))
            . ' --ignore-certificate-errors'
            . ' --print-to-pdf=' . escapeshellarg($tmp)
            . ' ' . escapeshellarg($render)
            . ' 2>&1';

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::GEN_TIMEOUT);
        }
        // 丢弃上一次尝试遗留的“渲染已授权”标记，只接受本次 Chrome 请求写入的标记。
        delete_transient(self::render_flag_key($token));
        try {
            exec($cmd, $out, $code);
        } finally {
            if (self::$locale) delete_transient('lm_html_' . md5($token));
        }
        self::rrmdir($profile);

        /* 关键：Chrome 是否真的拿到了通过令牌校验的说明书页面。
           maybe_render_page() 只在“令牌有效 + 本机请求”时写入该标记；若令牌过期，
           access_check 会返回 401 登录页，此时没有标记，绝不能把登录页当 PDF 缓存。 */
        if (!self::consume_render_authorization($token, $post_id)) {
            @unlink($tmp);
            self::$last_error = '渲染请求未通过令牌校验（可能返回了登录页），已放弃缓存，请重试。';
            return false;
        }

        // 有效 PDF：至少几 KB、以 %PDF- 开头且尾部有 %%EOF；失败或错误页面都视为生成失败。
        if ($code !== 0 || !self::is_valid_pdf_file($tmp) || (self::$locale && filesize($tmp) < 15000)) {
            @unlink($tmp);
            if (self::$last_error === '') {
                self::$last_error = 'PDF 生成失败或返回内容不是有效 PDF。';
            }
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            self::$last_error = 'PDF 已生成但无法写入缓存目录。';
            return false;
        }
        return true;
    }

    /**
     * 是否为结构上有效的 PDF 文件：大小、%PDF- 标头和尾部 %%EOF。
     * 公开为静态方法，便于独立测试；真正的“页面不是登录页”由渲染授权标记保证。
     */
    public static function is_valid_pdf_file($file) {
        if (!is_string($file) || $file === '' || !is_file($file)) {
            return false;
        }
        $size = @filesize($file);
        if ($size === false || $size < 2000) {
            return false;
        }
        $fh = @fopen($file, 'rb');
        if (!$fh) {
            return false;
        }
        $head = (string) fread($fh, 8);
        $tail = '';
        if ($size > 1024 && fseek($fh, -1024, SEEK_END) === 0) {
            $tail = (string) fread($fh, 1024);
        }
        fclose($fh);
        if (strncmp($head, '%PDF-', 5) !== 0) {
            return false;
        }
        return strpos($tail, '%%EOF') !== false;
    }

    private static function rrmdir($dir) {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $item) {
            is_dir($item) ? self::rrmdir($item) : @unlink($item);
        }
        @rmdir($dir);
    }

    /* ---------------- 下发 ---------------- */

    private static function send_file($file, $post_id) {
        /* 2026-11-09 文件名带说明书后缀：中文「产品名 - 操作使用说明书」，
           英文「产品名 - User's Manual」。语言判断与 single-manual.php 一致：
           _lisun_manual_lang -> lisun_page_lang -> zh。
           filename* 用原始名（rawurlencode 保证合法）；ASCII 回退单独清洗。 */
        $title     = get_the_title($post_id);
        $post_lang = get_post_meta($post_id, '_lisun_manual_lang', true);
        $site_lang = get_option('lisun_page_lang', '');
        $lang      = in_array($post_lang, array('zh', 'en'), true) ? $post_lang
                   : (in_array($site_lang, array('zh', 'en'), true) ? $site_lang : 'zh');
        $suffix    = $lang === 'en' ? "User's Manual" : '操作使用说明书';
        $name      = $title . ' - ' . $suffix;
        $ascii     = trim(preg_replace('/[^A-Za-z0-9._-]/', '_', sanitize_file_name($name)), '_-');
        if ($ascii === '' || $ascii === '.pdf') {
            $ascii = 'lisun-manual-' . (int) $post_id;
        }

        nocache_headers();
        // Translation proxies redirect binary attachments to the primary host.
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['lisun_pdf_json']) && $_GET['lisun_pdf_json'] === '1') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store, no-transform');
            header('X-Content-Type-Options: nosniff');
            $stream = fopen($file, 'rb');
            if (!$stream) {
                status_header(503);
                exit;
            }
            stream_filter_append($stream, 'convert.base64-encode', STREAM_FILTER_READ);
            echo '{"pdf":"';
            fpassthru($stream);
            fclose($stream);
            echo '"}';
            exit;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $ascii . '.pdf"; filename*=UTF-8\'\'' . rawurlencode($name . '.pdf'));
        header('Content-Length: ' . (string) filesize($file));
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        exit;
    }

    /* ---------------- 后台预热（2026-11-10 新增） ---------------- */

    /**
     * 后台预热：找出还没有新鲜缓存 PDF 的手册，逐篇生成。
     * 由系统 cron（空闲时段）调用，前台点击时直接命中缓存，避免首次 10–30 秒的跨洋拉图。
     * 每次只生成少量（默认 2 篇），配合 generate() 里的全局锁串行，避免打满内存。
     *
     * @param int $limit 本次最多生成篇数
     * @return array ['generated'=>int,'failed'=>int,'remaining'=>int]
     */
    public static function prewarm($limit = 2) {
        $out   = ['generated' => 0, 'failed' => 0, 'remaining' => 0];
        $limit = max(0, (int) $limit);
        $key = 'lisun_pdf_prewarm_failures';
        $failed = (array) get_option($key, []);
        $ready = $retry = [];
        foreach (self::stale_post_ids() as $pid) {
            $out['remaining']++;
            if (isset($failed[$pid])) {
                $retry[$pid] = true;
            } elseif (count($ready) < $limit) {
                $ready[] = $pid;
            }
        }
        // 仅保留仍需生成的失败项，按上次尝试顺序排在新任务后面。
        $failed = array_intersect_key($failed, $retry);
        $batch = array_merge($ready, array_slice(array_keys($failed), 0, $limit - count($ready)));
        foreach ($batch as $post_id) {
            // 模拟下载流程里的令牌签发：chrome 渲染时靠它（且仅限本机）摘掉密码门
            $token = self::issue_token((int) $post_id);
            try {
                $file = self::ensure_pdf((int) $post_id, $token);
            } finally {
                self::delete_token($token);
            }
            unset($failed[$post_id]);
            if ($file) {
                $out['generated']++;
                $out['remaining']--;
            } else {
                $failed[$post_id] = true;
                $out['failed']++;
            }
        }
        update_option($key, $failed, false);
        return $out;
    }

    /** 已发布且还没有新鲜缓存 PDF 的手册 ID（按更新时间倒序，优先最新改动的） */
    private static function stale_post_ids() {
        $page = 1;
        $size = 500;
        do {
            $q = new WP_Query([
                'post_type'      => 'manual',
                'post_status'    => 'publish',
                'posts_per_page' => $size,
                'paged'          => $page++,
                'orderby'        => ['modified' => 'DESC', 'ID' => 'DESC'],
                'fields'         => 'ids',
                'no_found_rows'  => true,
            ]);
            foreach ($q->posts as $pid) {
                if (!self::has_fresh_pdf((int) $pid)) {
                    yield (int) $pid;
                }
            }
        } while (count($q->posts) === $size);
    }

    /**
     * 纯函数：解析缓存目录绝对路径（不做任何 IO，便于单测）。
     *
     * 优先级：
     *   1. wp-config.php 常量 LISUN_MANUAL_PDF_CACHE_DIR / 过滤器 lisun_manual_pdf_cache_dir；
     *   2. 默认：ABSPATH 同级目录 dirname(ABSPATH)/lisun-manual-pdf-cache-<站点目录名>，
     *      即站点 web 根目录之外（假定 WordPress 安装在站点根目录）；
     *   3. 拿不到 ABSPATH 时退回 wp-content/uploads/lisun-pdf（旧目录，仅作兜底）。
     *
     * 显式配置的相对路径 / URL 会被忽略（避免把缓存写进 webroot 的相对位置）。
     *
     * @param string $configured        常量或过滤器给出的目录
     * @param string $abspath           WordPress 根目录
     * @param string $uploads_basedir   wp_upload_dir()['basedir']
     * @return string 绝对路径；'' 表示无法确定
     */
    public static function resolve_cache_dir($configured, $abspath, $uploads_basedir = '') {
        $configured = trim(str_replace('\\', '/', (string) $configured));
        if ($configured !== '' && self::is_absolute_fs_path($configured)) {
            return rtrim($configured, '/');
        }

        $root = rtrim(str_replace('\\', '/', (string) $abspath), '/');
        if ($root !== '') {
            $slug = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($root));
            if ($slug === '' || $slug === '.' || $slug === '..') {
                $slug = 'site';
            }
            $parent = dirname($root);
            if ($parent !== '' && $parent !== '.' && $parent !== $root) {
                return $parent . '/lisun-manual-pdf-cache-' . $slug;
            }
        }

        $uploads = rtrim(str_replace('\\', '/', (string) $uploads_basedir), '/');
        if ($uploads !== '') {
            return $uploads . '/lisun-pdf';
        }
        return '';
    }

    private static function is_absolute_fs_path($path) {
        if ($path === '') {
            return false;
        }
        return $path[0] === '/' || (bool) preg_match('#^[A-Za-z]:/#', $path);
    }

    /**
     * 缓存目录（不存在则创建，并写 .htaccess / index.php 纵深防护）。
     * 默认目录在 webroot 之外，Web 服务器无法直接访问；若站点显式配置到 webroot 内，
     * 必须同时按 PDF-DOWNLOAD-DEPLOY.md 配置 Nginx/Apache 拒绝规则。
     */
    private static function cache_dir() {
        $configured = '';
        if (defined('LISUN_MANUAL_PDF_CACHE_DIR')) {
            $configured = (string) LISUN_MANUAL_PDF_CACHE_DIR;
        }
        // function_exists 只为兼容不加载 WordPress 的独立回归测试；WP 运行时始终存在。
        if (function_exists('apply_filters')) {
            $configured = (string) apply_filters('lisun_manual_pdf_cache_dir', $configured);
        }

        $uploads = wp_upload_dir();
        $basedir = is_array($uploads) && isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
        $dir = self::resolve_cache_dir($configured, defined('ABSPATH') ? (string) ABSPATH : '', $basedir);
        if ($dir === '' || !wp_mkdir_p($dir) || !is_dir($dir)) {
            return '';
        }
        self::protect_cache_dir($dir);
        return $dir;
    }

    /** 写入 Apache 拒绝规则与空 index.php（Nginx 需要在站点配置里 deny，见部署文档）。 */
    private static function protect_cache_dir($dir) {
        $ht = $dir . '/.htaccess';
        $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
        if (!file_exists($ht) || @file_get_contents($ht) !== $rules) {
            @file_put_contents($ht, $rules, LOCK_EX);
        }
        $index = $dir . '/index.php';
        if (!file_exists($index)) {
            @file_put_contents($index, "<?php\n// Silence is golden.\n");
        }
    }

    /** 站点密钥：用 wp_salt('auth') 派生文件名签名；没有时退回持久化的随机密钥。 */
    private static function cache_secret() {
        if (function_exists('wp_salt')) {
            $salt = (string) wp_salt('auth');
            if ($salt !== '') {
                return $salt;
            }
        }
        foreach (['AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY'] as $const) {
            if (defined($const) && constant($const)) {
                return (string) constant($const);
            }
        }
        $fallback = get_option('lisun_pdf_cache_secret', '');
        if (!is_string($fallback) || $fallback === '') {
            $fallback = wp_generate_password(64, true, true);
            update_option('lisun_pdf_cache_secret', $fallback, false);
        }
        return $fallback;
    }

    /**
     * 纯函数：缓存文件名。
     * 前两段保持旧的 md5(public inputs) 便于排错；第三段是用站点密钥算出的 HMAC，
     * 不知道密钥无法从 post_id/lang/home_url 推导出完整文件名。
     * 同一 post_id/lang/home_url/密钥 下稳定不变 → 缓存可复用。
     */
    public static function cache_filename($post_id, $lang, $home_url, $secret) {
        $key = md5((int) $post_id . '|' . (string) $lang . '|' . (string) $home_url . '|v' . self::CACHE_VER);
        $sig = substr(hash_hmac('sha256', $key, (string) $secret), 0, 32);
        return (int) $post_id . '-' . $key . '-' . $sig . '.pdf';
    }

    /** 某篇文章的缓存 PDF 路径（含版本号与不可推导的签名） */
    private static function cache_file_for($post_id) {
        $dir = self::cache_dir();
        if ($dir === '') {
            return '';
        }
        $lang = (string) get_post_meta($post_id, '_lisun_manual_lang', true);
        if (class_exists('Lisun_Manual_Icons') && Lisun_Manual_Icons::affects_pdf($post_id)) $lang .= '|inline-icons-v2';
        if (self::$locale) $lang .= '|translated-v7-layout|' . self::$locale;
        $name = self::cache_filename($post_id, $lang, home_url(), self::cache_secret());
        if (self::$locale) $name = preg_replace('/^[0-9]+-/', (int) $post_id . '-' . self::$locale . '-', $name);
        return $dir . '/' . $name;
    }

    /** 是否已有新鲜缓存（filemtime 不早于正文最后修改时间） */
    private static function has_fresh_pdf($post_id) {
        $file = self::cache_file_for($post_id);
        if ($file === '' || !file_exists($file)) {
            return false;
        }
        $fresh = (int) get_post_modified_time('U', true, $post_id);
        return filemtime($file) >= $fresh;
    }

    /** 删除某篇的旧缓存（内容更新后废弃，交给预热重新生成） */
    public static function delete_cached_pdf($post_id) {
        $dir = self::cache_dir();
        if ($dir === '') {
            return;
        }
        foreach ((array) glob($dir . '/' . (int) $post_id . '-*.pdf') as $f) {
            @unlink($f);
        }
    }

    /**
     * 内容更新后废弃旧缓存：不在这里同步生成（跨洋拉图会卡住保存请求），
     * 交给 cron 预热在后台重新生成。
     */
    public static function on_manual_saved($post_id, $post = null, $update = false) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!$post) {
            $post = get_post($post_id);
        }
        if (!$post || $post->post_status !== 'publish') {
            return;
        }
        self::delete_cached_pdf((int) $post_id);
    }
}
