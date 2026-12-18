<?php
/**
 * 密码保护 + 爬虫豁免模块
 * 在 PHP 层实现，不依赖 Nginx 配置
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lisun_Manual_Access_Control {

    /**
     * 爬虫 User-Agent 与反向 DNS 验证域名
     */
    const CRAWLER_PATTERNS = [
        'Googlebot'     => ['googlebot.com', 'google.com'],
        'Baiduspider'   => ['baidu.com', 'baidu.jp'],
        'Bingbot'       => ['search.msn.com'],
        'Slurp'         => ['yahoo.com', 'crawl.yahoo.net'],
        'DuckDuckBot'   => ['duckduckgo.com'],
        'YandexBot'     => ['yandex.com', 'yandex.ru'],
        'Sogou'         => ['sogou.com'],
        '360Spider'     => ['360.cn'],
        'Bytespider'    => ['bytedance.com'],
    ];

    /** 客户会话 Cookie 名（与旧版本一致，便于平滑迁移）。 */
    const AUTH_COOKIE = 'lisun_manual_auth';
    const AUTH_COOKIE_VERSION = 2;
    const AUTH_COOKIE_TTL = 2592000;          // 30 天，与原浏览器 Cookie 有效期一致
    const AUTH_COOKIE_CLOCK_SKEW = 300;       // 校验签发时间时容忍 5 分钟时钟偏差
    const AUTH_COOKIE_LEGACY_GRACE = 2592000; // 旧格式 Cookie 最多从原签发时间起再接受 30 天
    const LOGIN_MAX_FAILURES = 5;             // 同 IP+用户名 15 分钟内最多 5 次失败
    const LOGIN_WINDOW = 900;
    const LOGIN_LOCKOUT = 900;                // 第 5 次失败后锁定 15 分钟

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'access_check'], 1);
        add_action('wp_ajax_lisun_test_access', [__CLASS__, 'ajax_test']);
        add_action('pre_get_posts', [__CLASS__, 'filter_archive_by_tags']);
    }

    /**
     * 访问控制检查（template_redirect 优先级 1）
     */
    public static function access_check() {
        // 仅对 manual 页面生效
        if (!is_singular('manual') && !is_post_type_archive('manual')) {
            return;
        }

        // 检查是否启用（默认关闭）
        if (!get_option('lisun_password_enabled', false)) {
            return;
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        // 1. 爬虫识别 + 反向 DNS 验证
        if (self::is_valid_crawler($ua, $ip)) {
            return;
        }

        // 2. 管理员放行；其他 WP 用户只能预览自己有权编辑的 single manual。
        //    通用 edit_posts 也包含 Contributor，不能作为整站说明书的免密放行条件。
        if (current_user_can('manage_options')) {
            return;
        }
        if (is_singular('manual') && current_user_can('edit_post', get_the_ID())) {
            return;
        }

        // 3. 已认证客户放行（session/cookie 方式）
        $customer_data = self::is_customer_authenticated();
        if ($customer_data) {
            // 归档页：客户默认无权访问，除非开启了 archive_access
            if (is_post_type_archive('manual')) {
                $username = $customer_data['username'] ?? '';
                $customers = get_option('lisun_customers', []);
                $has_archive = $customers[$username]['archive_access'] ?? false;
                if (!$has_archive) {
                    status_header(403);
                    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="font-family:sans-serif;text-align:center;padding:60px 20px;"><h1 style="color:#cf1322;">403 Forbidden</h1><p>Archive access is not authorized for your account.</p><p style="color:#888;font-size:13px;">Please use the direct manual link provided to you.</p></body></html>';
                    exit;
                }
            }

            // 售前客户：检查产品型号权限
            if (($customer_data['type'] ?? '') === 'pre_sale') {
                $allowed = Lisun_Manual_Customer::get_model_ids($customer_data);
                if (empty($allowed)) {
                    status_header(403);
                    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="font-family:sans-serif;text-align:center;padding:60px 20px;"><h1 style="color:#cf1322;">403 Forbidden</h1><p>This account has no assigned product models.</p></body></html>';
                    exit;
                }
                if (is_singular('manual')) {
                    $manual_tags = wp_get_post_terms(get_the_ID(), 'post_tag', ['fields' => 'ids']);
                    if (is_wp_error($manual_tags)) $manual_tags = [];
                    $intersection = array_intersect($manual_tags, $allowed);
                    if (empty($intersection)) {
                        status_header(403);
                        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="font-family:sans-serif;text-align:center;padding:60px 20px;"><h1 style="color:#cf1322;">403 Forbidden</h1><p>You do not have permission to access this manual.</p><p style="color:#888;font-size:13px;">Your account is restricted to specific product models.</p></body></html>';
                        exit;
                    }
                }
            }
            self::log_access($customer_data['username'] ?? '', $ip);
            return;
        }

        // 4. 处理 HTML 表单登录（兜底方案：浏览器弹不出 Basic Auth 对话框时使用）
        $login_error = '';
        if (isset($_POST['lisun_login'], $_POST['lisun_username'], $_POST['lisun_password'])) {
            $form_user = sanitize_text_field(wp_unslash($_POST['lisun_username']));
            // 非字符串（数组）输入按空密码处理，避免 PHP 8 类型错误。
            $form_pass = is_string($_POST['lisun_password'])
                ? wp_unslash($_POST['lisun_password']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 密码无需清理
                : '';
            $throttle_key = self::login_throttle_key($form_user);
            $locked_for = self::login_lock_remaining($throttle_key);

            if ($locked_for > 0) {
                // 锁定期间即使密码正确也拒绝，避免持续猜解。
                $login_error = self::login_lock_message($locked_for);
            } else {
                $customers = get_option('lisun_customers', []);
                $hash = isset($customers[$form_user]['hash']) && is_string($customers[$form_user]['hash'])
                    ? $customers[$form_user]['hash']
                    : '';

                if ($hash !== '' && password_verify($form_pass, $hash)) {
                    // 登录成功 → 清除失败计数、种 v2 Cookie，并跳转回当前页面的规范 URL（GET）。
                    self::clear_login_failures($throttle_key);
                    if (self::set_auth_cookie($form_user) && wp_safe_redirect(self::get_login_redirect_url())) {
                        exit;
                    }
                    $login_error = 'Unable to start a session. Please try again later.';
                } else {
                    self::register_login_failure($throttle_key);
                    $remaining = self::login_lock_remaining($throttle_key);
                    $login_error = $remaining > 0
                        ? self::login_lock_message($remaining)
                        : 'Invalid username or password.';
                }
            }
        }

        // 5. 未登录 → 显示登录表单
        status_header(401);
        self::render_login_form($login_error);
        exit;
    }

    /**
     * 归档/列表页过滤：pre_sale 客户只能看到自己有权限的产品型号页面
     *
     * 通过 pre_get_posts 在查询层面过滤，不影响管理员和未选产品型号的客户。
     */
    public static function filter_archive_by_tags($query) {
        // 仅前台、主查询、manual 归档页
        if (is_admin() || !$query->is_main_query()) return;
        if (!$query->is_post_type_archive('manual')) return;

        // 管理员不受限制
        if (current_user_can('manage_options')) return;

        $customer_data = self::is_customer_authenticated();
        if (!$customer_data) return; // 未登录客户不过滤（登录表单会拦截）

        // 仅 pre_sale 且有产品型号限制
        if (($customer_data['type'] ?? '') !== 'pre_sale') return;
        $allowed = Lisun_Manual_Customer::get_model_ids($customer_data);
        if (empty($allowed)) return;

        // 添加 tax_query：只显示匹配标签的页面
        $tax_query = $query->get('tax_query', []);
        $tax_query[] = [
            'taxonomy' => 'post_tag',
            'field'    => 'term_id',
            'terms'    => $allowed,
            'operator' => 'IN',
        ];
        $query->set('tax_query', $tax_query);
    }

    /**
     * 判断是否为合法爬虫
     */
    private static function is_valid_crawler($ua, $ip) {
        $crawler_patterns = get_option('lisun_crawler_list', self::CRAWLER_PATTERNS);
        $ip_verification = get_option('lisun_crawler_ip_verify', true);

        foreach ($crawler_patterns as $bot_name => $domains) {
            if (stripos($ua, $bot_name) !== false) {
                // 如果关闭了 IP 验证，仅凭 UA 就放行
                if (!$ip_verification) {
                    return true;
                }

                // 反向 DNS 验证：域名必须按 DNS 标签边界匹配，且正向解析
                // 必须回到源 IP，防止自建 PTR 使用 google.com.attacker.example。
                $host = @gethostbyaddr($ip);
                if ($host === $ip) {
                    // DNS 查询失败，不支持反向解析
                    continue;
                }

                foreach ($domains as $domain) {
                    $host_l = strtolower(rtrim((string) $host, '.'));
                    $domain_l = strtolower(trim((string) $domain, '.'));
                    $suffix = '.' . $domain_l;
                    $host_matches = $host_l === $domain_l
                        || substr($host_l, -strlen($suffix)) === $suffix;
                    if ($host_matches) {
                        $verified_ips = @gethostbynamel($host_l);
                        if (is_array($verified_ips) && in_array($ip, $verified_ips, true)) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * 检查客户是否已通过 cookie 认证
     *
     * @return array|false 客户数据数组（含 username/type/product_models 等）或 false
     */
    private static function is_customer_authenticated() {
        $auth_cookie = $_COOKIE[self::AUTH_COOKIE] ?? '';
        if (!is_string($auth_cookie) || $auth_cookie === '') {
            return false;
        }

        $valid = self::validate_auth_cookie($auth_cookie);
        if (!$valid) {
            return false;
        }

        // 旧格式 Cookie 通过完整校验后才重签为 v2，并写回本次响应头。
        if (!empty($valid['reissue'])) {
            self::set_auth_cookie($valid['username']);
        }

        $customer = $valid['customer'];
        $customer['username'] = $valid['username']; // 注入 username 以便后续使用
        return $customer;
    }

    /**
     * 校验客户会话 Cookie（v2 AEAD/HMAC，或迁移期内的旧 AES-CBC Cookie）。
     *
     * payload: v, username, share_id, auth_version, issued_at, exp, ip。
     * - 签名/密文完整性：v2 用 AES-256-GCM；OpenSSL GCM 不可用时退化为 HMAC-SHA256。
     * - 过期：exp 必须晚于当前时间；签发时间不能来自未来（容忍 5 分钟时钟偏差）。
     * - 吊销：记录里的 auth_version 必须与 Cookie 一致（缺失字段的历史账号视为 1）。
     * - IP：默认不强制（移动网络切换不会掉线）；可用 filter 开启严格绑定。
     *
     * @param string $cookie
     * @param int|null $now 测试注入当前时间
     * @return array{customer: array, username: string, reissue: bool}|false
     */
    public static function validate_auth_cookie($cookie, $now = null) {
        $parsed = self::parse_auth_cookie($cookie);
        if (!$parsed) {
            return false;
        }
        $data = $parsed['data'];
        $legacy = $parsed['legacy'];
        $now = $now === null ? time() : (int) $now;

        $username = isset($data['username']) && is_string($data['username']) ? $data['username'] : '';
        if ($username === '') {
            return false;
        }

        $customers = get_option('lisun_customers', []);
        if (!is_array($customers) || !isset($customers[$username]) || !is_array($customers[$username])) {
            return false;
        }
        $customer = $customers[$username];

        // share_id 是日志/归属标识，只用来绑定同一客户，不用作会话版本。
        if (!hash_equals((string) ($customer['share_id'] ?? ''), (string) ($data['share_id'] ?? ''))) {
            return false;
        }

        $current_version = Lisun_Manual_Customer::get_auth_version($customer);
        $token_version = isset($data['auth_version']) ? (int) $data['auth_version'] : 1;
        if ($token_version !== $current_version) {
            return false;
        }

        if ($legacy) {
            // 旧 payload 只有 username/share_id/time/ip：没有 exp，
            // 最多从原签发时间起再接受 AUTH_COOKIE_LEGACY_GRACE（30 天），随后必须重新登录。
            $issued_at = isset($data['time']) ? (int) $data['time'] : 0;
            if ($issued_at <= 0 || $issued_at > $now + self::AUTH_COOKIE_CLOCK_SKEW) {
                return false;
            }
            if ($now - $issued_at > self::AUTH_COOKIE_LEGACY_GRACE) {
                return false;
            }
        } else {
            if ((int) ($data['v'] ?? 0) !== self::AUTH_COOKIE_VERSION) {
                return false;
            }
            $issued_at = isset($data['issued_at']) ? (int) $data['issued_at'] : 0;
            $expires_at = isset($data['exp']) ? (int) $data['exp'] : 0;
            if ($issued_at <= 0 || $expires_at <= $issued_at) {
                return false;
            }
            if ($issued_at > $now + self::AUTH_COOKIE_CLOCK_SKEW) {
                return false;
            }
            if ($expires_at <= $now) {
                return false;
            }
            // 本插件只签发 TTL 30 天的会话；拒绝被改大 exp 的异常 payload。
            if ($expires_at - $issued_at > self::AUTH_COOKIE_TTL + self::AUTH_COOKIE_CLOCK_SKEW) {
                return false;
            }
        }

        if (self::auth_cookie_binds_ip()) {
            $cookie_ip = isset($data['ip']) && is_string($data['ip']) ? $data['ip'] : '';
            $request_ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
            if ($cookie_ip === '' || $request_ip === '' || !hash_equals($cookie_ip, $request_ip)) {
                return false;
            }
        }

        return ['customer' => $customer, 'username' => $username, 'reissue' => $legacy];
    }

    /**
     * 是否强制 Cookie 绑定 IP。默认关闭，避免手机网络切换 IP 即被登出。
     */
    private static function auth_cookie_binds_ip() {
        return (bool) apply_filters('lisun_manual_auth_cookie_bind_ip', false);
    }

    /**
     * @return array{data: array, legacy: bool}|false
     */
    private static function parse_auth_cookie($cookie) {
        if (!is_string($cookie) || $cookie === '') {
            return false;
        }
        if (strncmp($cookie, 'v2.', 3) === 0) {
            $data = self::open_auth_token_v2(substr($cookie, 3));
            return $data === false ? false : ['data' => $data, 'legacy' => false];
        }
        $data = self::open_auth_token_legacy($cookie);
        return $data === false ? false : ['data' => $data, 'legacy' => true];
    }

    /**
     * 解包并认证 v2 token。
     */
    private static function open_auth_token_v2($body) {
        $raw = self::base64url_decode($body);
        if ($raw === false) {
            return false;
        }
        $envelope = json_decode($raw, true);
        if (!is_array($envelope) || !isset($envelope['alg'], $envelope['data']) || !is_string($envelope['data'])) {
            return false;
        }
        $data_b64 = $envelope['data'];

        if ($envelope['alg'] === 'gcm') {
            if (!self::auth_gcm_available()
                || !isset($envelope['iv'], $envelope['tag'])
                || !is_string($envelope['iv']) || !is_string($envelope['tag'])) {
                return false;
            }
            $iv = self::base64url_decode($envelope['iv']);
            $tag = self::base64url_decode($envelope['tag']);
            $ciphertext = self::base64url_decode($data_b64);
            if ($iv === false || $tag === false || $ciphertext === false
                || strlen($iv) !== 12 || strlen($tag) !== 16) {
                return false;
            }
            $json = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                self::auth_key('enc'),
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                'lisun_manual_auth:v2'
            );
            if (!is_string($json)) {
                return false;
            }
        } elseif ($envelope['alg'] === 'hs256') {
            if (!isset($envelope['mac']) || !is_string($envelope['mac'])) {
                return false;
            }
            $mac = self::base64url_decode($envelope['mac']);
            if ($mac === false) {
                return false;
            }
            $expected = hash_hmac('sha256', 'lisun_manual_auth:v2:hs256:' . $data_b64, self::auth_key('mac'), true);
            if (!hash_equals($expected, $mac)) {
                return false;
            }
            $json = self::base64url_decode($data_b64);
            if ($json === false) {
                return false;
            }
        } else {
            return false;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload) || (int) ($payload['v'] ?? 0) !== self::AUTH_COOKIE_VERSION) {
            return false;
        }
        return $payload;
    }

    /**
     * 解密旧格式 Cookie（仅迁移期），只做结构检查；时间/版本在 validate_auth_cookie() 中校验。
     * 旧格式：base64(16 字节 IV . openssl_encrypt(..., 'aes-256-cbc', ..., 0, IV))，
     * 第二段是 base64 字符串，而不是 raw 密文；这里按旧格式原样解码。
     */
    private static function open_auth_token_legacy($cookie) {
        if (!function_exists('openssl_decrypt')) {
            return false;
        }
        $raw = base64_decode((string) $cookie, true);
        if ($raw === false || strlen($raw) < 32) {
            return false;
        }
        $iv = substr($raw, 0, 16);
        $encrypted = substr($raw, 16);

        // 依次尝试当前密码派生密钥与更早版本直接使用 wp_salt('auth') 的密钥。
        foreach ([self::legacy_auth_key(), (string) wp_salt('auth')] as $key) {
            $json = openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
            if (!is_string($json) || $json === '') {
                continue;
            }
            $data = json_decode($json, true);
            if (!is_array($data)
                || !isset($data['username'], $data['share_id'], $data['time'])
                || !is_string($data['username']) || $data['username'] === ''
                || !is_string($data['share_id'])
                || !is_numeric($data['time'])) {
                continue;
            }
            return $data;
        }
        return false;
    }

    /**
     * 旧版 AES-256-CBC 的密钥派生，只用于验证旧 Cookie。
     */
    private static function legacy_auth_key() {
        return hash('sha256', (string) wp_salt('auth'), true);
    }

    /**
     * v2 用途分离密钥（enc / mac），来自 WordPress 的 auth salt。
     * 轮换 salts 会使全部已签发会话失效，这是 WordPress 的正常行为。
     */
    private static function auth_key($purpose) {
        return hash_hmac('sha256', 'lisun_manual_auth:v2:' . $purpose, (string) wp_salt('auth'), true);
    }

    private static function auth_gcm_available() {
        static $available = null;
        if ($available === null) {
            $available = function_exists('openssl_encrypt')
                && function_exists('openssl_get_cipher_methods')
                && in_array('aes-256-gcm', array_map('strtolower', (array) openssl_get_cipher_methods()), true);
        }
        return $available;
    }

    private static function base64url_encode($data) {
        return rtrim(strtr(base64_encode((string) $data), '+/', '-_'), '=');
    }

    private static function base64url_decode($data) {
        if (!is_string($data) || $data === '' || preg_match('/[^A-Za-z0-9\-_]/', $data)) {
            return false;
        }
        $b64 = strtr($data, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($b64, true);
    }

    /**
     * 生成 v2 会话 Cookie 值（AES-256-GCM；OpenSSL 无 GCM 时退化为 HMAC-SHA256 签名）。
     *
     * @param string $username
     * @param int|null $issued_at 测试用：注入签发时间
     * @param int|null $expires_at 测试用：注入过期时间
     * @param string|null $ip 测试用：注入 IP
     * @return string 空字符串表示客户不存在或编码失败
     */
    public static function encrypt_auth_cookie($username, $issued_at = null, $expires_at = null, $ip = null) {
        $customers = get_option('lisun_customers', []);
        if (!is_array($customers) || !isset($customers[$username]) || !is_array($customers[$username])) {
            return '';
        }
        $customer = $customers[$username];
        $now = $issued_at === null ? time() : (int) $issued_at;
        $exp = $expires_at === null ? $now + self::AUTH_COOKIE_TTL : (int) $expires_at;

        return self::seal_auth_payload([
            'v'            => self::AUTH_COOKIE_VERSION,
            'username'     => (string) $username,
            'share_id'     => (string) ($customer['share_id'] ?? ''),
            'auth_version' => Lisun_Manual_Customer::get_auth_version($customer),
            'issued_at'    => $now,
            'exp'          => $exp,
            'ip'           => $ip === null ? (string) ($_SERVER['REMOTE_ADDR'] ?? '') : (string) $ip,
        ]);
    }

    /**
     * 把 payload 封成 'v2.<base64url(envelope)>'。
     */
    private static function seal_auth_payload($payload) {
        $json = json_encode($payload);
        if (!is_string($json)) {
            return '';
        }
        if (self::auth_gcm_available()) {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt(
                $json,
                'aes-256-gcm',
                self::auth_key('enc'),
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                'lisun_manual_auth:v2',
                16
            );
            if (!is_string($ciphertext) || strlen($tag) !== 16) {
                return '';
            }
            $envelope = [
                'alg'  => 'gcm',
                'iv'   => self::base64url_encode($iv),
                'tag'  => self::base64url_encode($tag),
                'data' => self::base64url_encode($ciphertext),
            ];
        } else {
            $data = self::base64url_encode($json);
            $mac = hash_hmac('sha256', 'lisun_manual_auth:v2:hs256:' . $data, self::auth_key('mac'), true);
            $envelope = [
                'alg'  => 'hs256',
                'data' => $data,
                'mac'  => self::base64url_encode($mac),
            ];
        }
        $raw = json_encode($envelope);
        return is_string($raw) ? 'v2.' . self::base64url_encode($raw) : '';
    }

    /**
     * 签发 v2 Cookie 并输出 HttpOnly/Secure/SameSite=Lax 的 Set-Cookie 头。
     */
    private static function set_auth_cookie($username) {
        $now = time();
        $expires = $now + self::AUTH_COOKIE_TTL;
        $value = self::encrypt_auth_cookie($username, $now, $expires);
        if ($value === '') {
            return false;
        }
        if (headers_sent()) {
            // 无法下发 Set-Cookie；旧 Cookie 重签时本次请求仍可用新值。
            $_COOKIE[self::AUTH_COOKIE] = $value;
            return false;
        }
        setcookie(self::AUTH_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/',
            // 反向代理不一定让 is_ssl() 为真，同时参考 home_url 的协议。
            'secure'   => self::is_https_site(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::AUTH_COOKIE] = $value;
        return true;
    }

    private static function is_https_site() {
        if (function_exists('is_ssl') && is_ssl()) {
            return true;
        }
        return 'https' === wp_parse_url(home_url('/'), PHP_URL_SCHEME);
    }

    // ==================== 登录失败节流 ====================

    private static function login_throttle_key($username) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        return 'lisun_login_fail_' . md5($ip . '|' . strtolower(trim((string) $username)));
    }

    /**
     * @return int 剩余锁定秒数；0 表示未锁定
     */
    private static function login_lock_remaining($key) {
        $state = get_transient($key);
        if (!is_array($state) || empty($state['until']) || empty($state['count'])) {
            return 0;
        }
        if ((int) $state['until'] <= time() || (int) $state['count'] < self::LOGIN_MAX_FAILURES) {
            return 0;
        }
        return (int) $state['until'] - time();
    }

    /**
     * 记录一次失败。窗口从第一次失败起算 LOGIN_WINDOW；
     * 窗口内达到 LOGIN_MAX_FAILURES 次后锁定 LOGIN_LOCKOUT 秒。
     */
    private static function register_login_failure($key) {
        $now = time();
        $state = get_transient($key);
        if (!is_array($state) || empty($state['first']) || ($now - (int) $state['first']) >= self::LOGIN_WINDOW) {
            $state = ['count' => 0, 'first' => $now, 'until' => 0];
        }
        $state['count'] = (int) ($state['count'] ?? 0) + 1;
        if ($state['count'] >= self::LOGIN_MAX_FAILURES) {
            $state['until'] = $now + self::LOGIN_LOCKOUT;
            $ttl = self::LOGIN_LOCKOUT;
        } else {
            $state['until'] = 0;
            $ttl = max(1, (int) $state['first'] + self::LOGIN_WINDOW - $now);
        }
        set_transient($key, $state, $ttl);
        return $state;
    }

    private static function clear_login_failures($key) {
        delete_transient($key);
    }

    private static function login_lock_message($seconds) {
        $minutes = max(1, (int) ceil($seconds / 60));
        return sprintf('Too many failed login attempts. Please try again in %d minute(s).', $minutes);
    }

    /**
     * 登录成功后的跳转地址：只用当前页面的规范 URL（home_url/permalink），
     * 不使用 HTTP_HOST/REQUEST_URI 拼绝对地址，并通过 wp_safe_redirect 输出。
     */
    private static function get_login_redirect_url() {
        $url = '';
        if (is_singular('manual')) {
            $url = get_permalink(get_the_ID());
        } elseif (is_post_type_archive('manual')) {
            $url = get_post_type_archive_link('manual');
        }
        if (!is_string($url) || $url === '') {
            $url = home_url('/');
        }
        $url = remove_query_arg(['lisun_login', 'lisun_username', 'lisun_password'], $url);
        $safe = wp_validate_redirect($url, home_url('/'));
        if (!$safe) {
            $safe = home_url('/');
        }
        return add_query_arg('_t', time(), $safe); // 防缓存
    }

    /**
     * 记录访问日志 + 更新客户初访日期和访问次数
     */
    private static function log_access($username, $ip) {
        // 访问日志
        $post_id = get_the_ID();

        // 产品型号：从 manual 页面的 product-no 自定义字段读取（非标签）
        $product_model = '';
        if ($post_id && get_post_type($post_id) === 'manual') {
            $product_model = get_post_meta($post_id, 'product-no', true) ?: '';
        }

        // IP 地理位置（带缓存，避免每次登录都调外部 API）
        $geo = self::geolocate_ip($ip);

        $customers = Lisun_Manual_Customer::get_all();
        if (!isset($customers[$username])) return;
        $now = current_time('mysql');
        $logs = get_option('lisun_access_logs', []);
        $max = get_option('lisun_access_logs_max', 1000);

        array_unshift($logs, [
            'username'      => $username,
            'share_id'      => $customers[$username]['share_id'] ?? '',
            'ip'            => $ip,
            'country'       => $geo['country'] ?? '',
            'city'          => $geo['city'] ?? '',
            'product_model' => $product_model,
            'post_id'       => $post_id,
            'post_title'    => get_the_title($post_id),
            'time'          => $now,
        ]);

        if (count($logs) > $max) {
            $logs = array_slice($logs, 0, $max);
        }

        update_option('lisun_access_logs', $logs);

        if (empty($customers[$username]['first_visit'])) {
            $customers[$username]['first_visit'] = $now;
        }
        $customers[$username]['last_visit'] = $now;
        $customers[$username]['visit_count'] = ($customers[$username]['visit_count'] ?? 0) + 1;
        update_option('lisun_customers', $customers);
    }

    /**
     * AJAX: 测试爬虫判断逻辑
     */
    public static function ajax_test() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('权限不足', 'lisun-manual')]);
        }
        if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'lisun_manual_nonce')) {
            wp_send_json_error(['message' => __('安全验证失败', 'lisun-manual')]);
        }

        $ua = sanitize_text_field($_POST['ua'] ?? '');
        $ip = sanitize_text_field($_POST['ip'] ?? '8.8.8.8');

        $is_crawler = self::is_valid_crawler($ua, $ip);

        wp_send_json_success([
            'ua'          => $ua,
            'ip'          => $ip,
            'is_crawler'  => $is_crawler,
            'reverse_dns' => @gethostbyaddr($ip),
        ]);
    }

    /**
     * 输出 HTML 登录表单（401 页面）
     *
     * 作为 HTTP Basic Auth 的兜底方案：部分浏览器/环境不会弹出原生的
     * Basic Auth 对话框，此时用户可通过页内表单直接登录。
     */
    private static function render_login_form($error = '') {
        $realm = esc_html(get_option('lisun_password_realm', 'LISUN Manual Access'));

        // 隐藏 WordPress 工具栏和后台导航
        if (function_exists('show_admin_bar')) {
            show_admin_bar(false);
        }

        nocache_headers();

        echo '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . esc_html($realm) . '</title>
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    background: #f0f2f5;
    display: flex; align-items: center; justify-content: center;
    min-height: 100vh;
}
.login-box {
    background: #fff;
    border-radius: 8px;
    box-shadow: 0 2px 12px rgba(0,0,0,.08);
    padding: 40px;
    width: 360px;
    max-width: 90vw;
}
.login-box h2 {
    font-size: 20px;
    font-weight: 600;
    color: #1a1a1a;
    margin-bottom: 8px;
    text-align: center;
}
.login-box .subtitle {
    font-size: 13px;
    color: #888;
    margin-bottom: 24px;
    text-align: center;
}
.login-logo {
    text-align: center;
    margin-bottom: 16px;
}
.login-logo img {
    max-width: 120px;
    height: auto;
}
.login-box .error {
    background: #fff2f0;
    border: 1px solid #ffccc7;
    color: #cf1322;
    padding: 8px 12px;
    border-radius: 4px;
    font-size: 13px;
    margin-bottom: 16px;
}
.login-box label {
    display: block;
    font-size: 13px;
    font-weight: 500;
    color: #333;
    margin-bottom: 4px;
}
.login-box input[type="text"],
.login-box input[type="password"] {
    width: 100%;
    height: 40px;
    border: 1px solid #d9d9d9;
    border-radius: 4px;
    padding: 0 12px;
    font-size: 14px;
    margin-bottom: 16px;
    transition: border-color .2s;
}
.login-box input:focus {
    border-color: #1677ff;
    outline: none;
    box-shadow: 0 0 0 2px rgba(22,119,255,.1);
}
.login-box button {
    width: 100%;
    height: 40px;
    background: #1677ff;
    color: #fff;
    border: none;
    border-radius: 4px;
    font-size: 15px;
    font-weight: 500;
    cursor: pointer;
    transition: background .2s;
}
.login-box button:hover { background: #4096ff; }
</style>
</head>
<body>
<div class="login-box">
    <div class="login-logo"><img src="' . esc_url(LISUN_MANUAL_URL . 'LISUN-LOGO_Original.jpg') . '" alt="LISUN"></div>
    <h2>' . esc_html($realm) . '</h2>
    <p class="subtitle">Please enter your credentials to access the manuals</p>';

        if ($error) {
            echo '<div class="error">' . esc_html($error) . '</div>';
        }

        echo '<form method="post" action="">
        <input type="hidden" name="lisun_login" value="1">
        <label for="lisun-user">Username</label>
        <input type="text" id="lisun-user" name="lisun_username" autocomplete="username" required autofocus>
        <label for="lisun-pass">Password</label>
        <input type="password" id="lisun-pass" name="lisun_password" autocomplete="current-password" required>
        <button type="submit">Sign in</button>
    </form>
</div>
</body>
</html>';
    }

    /**
     * IP 地理位置查询（带 30 天缓存）
     *
     * @param string $ip
     * @return array{country: string, city: string}
     */
    private static function geolocate_ip($ip) {
        // 本地/内网 IP 不查
        if (in_array($ip, ['127.0.0.1', '::1', 'localhost']) || preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', $ip)) {
            return ['country' => '', 'city' => ''];
        }

        // 查缓存
        $cache_key = 'lisun_geo_' . md5($ip);
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return $cached;
        }

        $result = ['country' => '', 'city' => ''];

        // 第三方地理位置查询是可选功能：未配置密钥时只记录访问，
        // 不把访客 IP 发给外部服务。密钥从后台设置读取，禁止硬编码进仓库。
        $api_key = trim((string) get_option('lisun_ipgeo_api_key', ''));
        if ($api_key === '') {
            return $result;
        }
        $url = 'https://api.ipgeolocation.io/ipgeo?apiKey=' . rawurlencode($api_key) . '&ip=' . rawurlencode($ip);
        $response = wp_remote_get($url, ['timeout' => 10]);

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (!empty($body) && empty($body['message'])) {
                $result = [
                    'country' => $body['country_name'] ?? '',
                    'city'    => $body['city'] ?? '',
                ];
            }
        }

        // 缓存 30 天（IP 地理位置很少变动）
        set_transient($cache_key, $result, 30 * DAY_IN_SECONDS);

        return $result;
    }

    /**
     * 获取访问日志
     */
    public static function get_logs($limit = 100) {
        $logs = get_option('lisun_access_logs', []);
        return array_slice($logs, 0, $limit);
    }
}
