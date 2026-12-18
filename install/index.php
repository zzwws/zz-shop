<?php
/**
 * ZzAdmin 安装向导（独立入口）
 *
 * 未安装时由 public/index.php 直接 require 本文件接管全部路由，因此：
 * 1、页面与 AJAX 都发往当前 URL（window.location.href），不存在独立路由；
 * 2、流程为四步向导：环境检查 → 数据库（含缓存驱动）→ 管理员 → 完成；
 * 3、AJAX 按 action 分发：env 检测环境 / testDb 测试数据库连接 / install 执行安装。
 */

$title = 'ZzAdmin';

use think\facade\Db;

define('DS', DIRECTORY_SEPARATOR);
// 安装器位于站点根目录的 install/ 下，直接用自身位置反推根目录。
// 不依赖 $_SERVER['DOCUMENT_ROOT']：面板、子目录或别名部署时它未必指向 public，反推会落到错误目录。
define('ROOT_PATH', dirname(__DIR__) . DS);
define('INSTALL_PATH', ROOT_PATH . 'install' . DS);
define('INSTALL_GRANT_COOKIE', 'zz_install_grant');

// 环境要求：与 composer.json 的 "php": "^8.1" 保持一致，扩展为框架与常用功能的最小集合
const PHP_MIN = '8.1';
const EXT_REQUIRED = ['pdo', 'pdo_mysql', 'mbstring', 'ctype', 'json', 'curl', 'fileinfo', 'date', 'openssl', 'gd', 'zip', 'bcmath', 'session'];// opcache,sourceguardian,ioncube,swoole

/* ==================================================================
   安装器入口保护（页面 / env / testDb / install 共用同一道门）
   ------------------------------------------------------------------
   1、安装锁存在时一律阻断，独立访问 install/index.php 也不能重新安装；
   2、默认拒绝一切 HTTP 请求，包括来自 loopback 的请求：反向代理会把
      REMOTE_ADDR 变成 loopback，且未必转发来源头，"没有转发头"不能证明
      是直连，因此不能作为放行依据；
   3、隔离环境的本机安装需运维显式配置 INSTALL_ALLOW_LOCAL=true 才放行，
      该开关等同于声明"安装器没有暴露在代理之后"，生产环境禁止在反向代理
      后开启；
   4、远端安装必须通过可信 HTTPS 提交高熵安装凭证（INSTALL_TOKEN），
      凭证只接受 POST 表单，不走 query string；HTTPS 只采信 Web 服务器/
      FastCGI 注入的 HTTPS 变量，不采信客户端可伪造的 X-Forwarded-Proto，
      也不以 443 端口推测 TLS。反向代理终止 TLS 时，须由运维在受信边界把
      HTTPS=on 传给 PHP，否则按明文处理；
   5、授权结果以 HMAC 签名、始终 Secure 的 HttpOnly cookie 保存，凭证不落
      日志、不进前端源码；PRG 跳转只使用同源单斜杠路径。
   ================================================================== */

/**
 * 读取安装器保护配置，系统环境变量优先于根目录 .env
 *
 * 支持 INSTALL_TOKEN（高熵安装凭证）与 INSTALL_ALLOW_LOCAL（是否允许隔离环境
 * 本机直连安装），可写在 .env 顶层或 [ZZ] 段。
 * 凭证短于 32 字符视为未配置，防止弱口令被暴力猜测。
 *
 * TODO: 安装器通常只在部署窗口短暂暴露，暂未做失败次数限制；若需长期暴露在不可信网络，
 * 应在反向代理或本函数外层增加按来源的失败计数与限速。
 *
 * @return array{token:string,allow_local:bool}
 */
function installGuardConfig(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    // 未安装时 .env 可能不存在，解析失败按未配置处理，不影响 token 方式安装
    $file = [];
    $envPath = ROOT_PATH . '.env';
    if (is_file($envPath)) {
        $parsed = @parse_ini_file($envPath, true, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            $file = $parsed;
        }
    }

    $read = function (string $key) use ($file): string {
        // 面板、容器、fastcgi_param 注入的环境变量优先；数组等非字符串值直接忽略
        foreach ([$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        foreach ([$file[$key] ?? null, $file['ZZ'][$key] ?? null] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return '';
    };

    // 开关只认显式真值，缺省、空值、拼写错误一律按关闭处理（安全默认）
    $flag = function (string $value): bool {
        return in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    };

    $token = $read('INSTALL_TOKEN');
    if (strlen($token) < 32) {
        $token = '';
    }

    $config = [
        'token'       => $token,
        'allow_local' => $flag($read('INSTALL_ALLOW_LOCAL')),
    ];
    return $config;
}

/**
 * 判断请求是否来自 loopback 或 CLI
 *
 * 缺省情况下本函数不参与放行判断：反向代理会把 REMOTE_ADDR 变成 loopback
 * 且未必转发来源头，"缺少转发头"无法证明请求来自本机。只有在运维显式配置
 * INSTALL_ALLOW_LOCAL=true（声明安装器不在代理之后）时，才以 loopback/CLI
 * 作为放行范围；此时若仍出现代理来源头，一律视为经代理访问而不放行。
 *
 * @return bool
 */
function installIsLoopbackRequest(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    // 出现代理来源头说明请求并非直连本机，此时 loopback 只是代理地址，
    // 不满足"隔离环境本机安装"的前提（缺头不放行，有头则明确拒绝）
    foreach (['HTTP_FORWARDED', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_CLIENT_IP', 'HTTP_VIA'] as $header) {
        if (isset($_SERVER[$header]) && $_SERVER[$header] !== '' && $_SERVER[$header] !== []) {
            return false;
        }
    }
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($remote)) {
        return false;
    }
    // ::1、IPv4 映射地址与 127.0.0.0/8 整段都属于 loopback
    return $remote === '::1' || $remote === '::ffff:127.0.0.1' || (bool)preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $remote);
}

/**
 * 判断当前请求是否为可信 HTTPS
 *
 * 只采信 Web 服务器 / FastCGI 注入的 HTTPS 变量（反向代理终止 TLS 时，由运维
 * 在受信边界设置 HTTPS=on 传给 PHP）。不采信客户端可伪造的 X-Forwarded-Proto，
 * 也不以 443 端口推测 TLS 状态：监听 443 不等于本次请求加密，明文 HTTP 也可能
 * 落在 443 端口上被拒绝，反向推断会把明文请求误判为安全。HTTPS 变量为
 * "0"/"off"/"false"/空时均按明文处理。
 *
 * @return bool
 */
function installIsTrustedHttps(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';
    if (!is_string($https)) {
        return false;
    }
    return !in_array(strtolower(trim($https)), ['', '0', 'off', 'false', 'no'], true);
}

/**
 * 读取并规范化表单提交的安装凭证
 *
 * 只接受字符串；数组等非字符串提交视为无效凭证并显式拒绝，
 * 避免隐式类型转换产生 "Array to string conversion" 告警。
 *
 * @return string|null 未提交返回 null，已提交返回字符串（非法值归一为空串）
 */
function installSubmittedToken(): ?string
{
    if (!array_key_exists('install_token', $_POST)) {
        return null;
    }
    return is_string($_POST['install_token']) ? $_POST['install_token'] : '';
}

/**
 * 生成授权后跳转的同源路径
 *
 * 只保留单斜杠开头的站内路径：拒绝 //host、/\host、控制字符与百分号编码的
 * 斜杠/反斜杠，避免 PRG 跳转被构造成网络路径跳转。
 *
 * @return string 安全的站内路径，非法时回退到站点根路径
 */
function installSafeRedirectPath(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (!is_string($uri) || $uri === '') {
        return '/';
    }
    // 先按原始串截掉查询串与片段，再判断形态：parse_url 会把 //host/x 解析成
    // http://host/x、把绝对地址解析成其 path，反而掩盖了网络路径跳转
    $path = preg_split('/[?#]/', $uri, 2)[0];
    if ($path === '' || $path[0] !== '/') {
        return '/';
    }
    $decoded = rawurldecode($path);
    if ($decoded === '' || $decoded[0] !== '/' || preg_match('/[\x00-\x1F\x7F]/', $decoded)) {
        return '/';
    }
    // 第二个字符为斜杠或反斜杠时，浏览器/代理可能解析成 //host 形式的网络路径
    if (strlen($decoded) > 1 && ($decoded[1] === '/' || $decoded[1] === '\\')) {
        return '/';
    }
    if (strpos($decoded, '\\') !== false) {
        return '/';
    }
    return $path;
}

/**
 * 校验安装凭证授权 cookie
 *
 * cookie 内容为"过期时间.HMAC"，签名密钥由安装凭证派生，服务端不保存会话，
 * 凭证与签名值都不会写入日志或前端静态源码；非字符串 cookie 直接视为无效。
 *
 * @param string $token 安装凭证
 * @return bool
 */
function installGrantValid(string $token): bool
{
    if ($token === '') {
        return false;
    }
    $raw = $_COOKIE[INSTALL_GRANT_COOKIE] ?? '';
    if (!is_string($raw)) {
        return false;
    }
    $parts = explode('.', $raw);
    if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] <= time()) {
        return false;
    }
    $expect = hash_hmac('sha256', 'install-grant|' . $parts[0], hash('sha256', $token, true));
    return hash_equals($expect, $parts[1]);
}

/**
 * 下发安装授权 cookie
 *
 * 有效期 2 小时，足够完成一次安装；凭证只可能在 HTTPS 下提交，因此始终附带
 * Secure，另加 HttpOnly 与 SameSite=Strict 防止脚本读取和跨站携带。
 *
 * @param string $token 安装凭证
 * @return void
 */
function installGrantIssue(string $token): void
{
    $expire = (string)(time() + 7200);
    $sign   = hash_hmac('sha256', 'install-grant|' . $expire, hash('sha256', $token, true));
    setcookie(INSTALL_GRANT_COOKIE, $expire . '.' . $sign, [
        'expires'  => (int)$expire,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

/**
 * 输出统一的拒绝响应并结束请求
 *
 * Ajax 返回 JSON 供向导的 fetch 直接提示；页面请求返回凭证输入页。
 * 页面不回显任何凭证，也不展示环境、目录等安装信息。
 *
 * @param string $message      页面提示，为空时使用默认说明
 * @param bool   $inputAllowed 是否展示凭证输入框（仅在已配置凭证且可信 HTTPS 时展示）
 * @return void
 */
function installDeny(string $message = '', bool $inputAllowed = true): void
{
    $ajaxHeader = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    $ajax = is_string($ajaxHeader) && strtolower($ajaxHeader) === 'xmlhttprequest';

    http_response_code(403);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');

    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['code' => 0, 'msg' => '安装器已受保护，请在本机显式开启安装或通过 HTTPS 使用安装凭证'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $safeMessage = htmlspecialchars($message !== '' ? $message : '安装器已受保护，默认拒绝匿名访问。', ENT_QUOTES, 'UTF-8');
    $formHtml    = '';
    if ($inputAllowed) {
        $formHtml = '<form method="post" action="" autocomplete="off">'
            . '<div class="bg">'
            . '<p class="desc" style="margin-bottom:12px">请输入运维配置的安装凭证（根目录 .env 的 [ZZ] 段 INSTALL_TOKEN，至少 32 位随机字符）。</p>'
            . '<input type="password" name="install_token" placeholder="安装凭证" autocomplete="current-password" required style="width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #dcdfe6;border-radius:3px;font-size:14px">'
            . '<button type="submit" style="margin-top:14px;padding:10px 20px;border:0;border-radius:3px;background:#3C5675;color:#fff;font-size:14px;cursor:pointer">验证并继续</button>'
            . '</div>'
            . '</form>';
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>安装向导 · ZzAdmin</title>
<link rel="stylesheet" href="/static/common/css/install.css" media="all">
</head>
<body>
<div class="content">
<div class="error">' . $safeMessage . '</div>
<h2>安装器已受保护</h2>
' . $formHtml . '
</div>
</body>
</html>';
    exit;
}

// 安装锁优先：已安装后安装器彻底关闭，独立访问 install/index.php 也不会再次初始化
if (is_file(INSTALL_PATH . 'install.lock')) {
    installDeny('系统已安装完成，安装器已关闭。如需重新安装，请先删除 /install/install.lock。', false);
}

$installGuard = installGuardConfig();
$installHttps = installIsTrustedHttps();

// 隔离环境本机安装：必须由运维显式开启 INSTALL_ALLOW_LOCAL 且来源为 loopback/CLI，
// 该开关不适用于反向代理之后（代理会把 REMOTE_ADDR 变成 loopback）
$installLocalAllowed = $installGuard['allow_local'] && installIsLoopbackRequest();

if (!$installLocalAllowed) {
    // 明文 HTTP 既不能匿名安装，也不接收安装凭证，避免凭证在传输链路中泄露
    if (!$installHttps) {
        installDeny('安装器已受保护。远端安装必须通过 HTTPS 访问并输入安装凭证；本机安装请在根目录 .env 的 [ZZ] 段设置 INSTALL_ALLOW_LOCAL = true 后重试。', false);
    }
    if ($installGuard['token'] === '') {
        installDeny('安装器已受保护，尚未配置安装凭证（INSTALL_TOKEN）。请在根目录 .env 的 [ZZ] 段配置至少 32 位随机凭证后重试。', false);
    }
    // 凭证只从 POST 表单读取：query string 会进入访问日志、Referer 与浏览器历史
    $submitted = installSubmittedToken();
    if ($submitted !== null) {
        if ($submitted !== '' && hash_equals($installGuard['token'], $submitted)) {
            installGrantIssue($installGuard['token']);
            // PRG：授权后重定向到同源路径，刷新页面不会重复提交凭证
            header('Location: ' . installSafeRedirectPath(), true, 302);
            exit;
        }
        installDeny('安装凭证不正确，请向运维确认后重试。');
    }
    if (!installGrantValid($installGuard['token'])) {
        installDeny();
    }
}

require ROOT_PATH . 'vendor/autoload.php';
require ROOT_PATH . 'vendor/topthink/framework/src/helper.php';

// 仅用于生成后台跳转地址与写入站点 URL，不参与入口保护判定：
// 有 Web 服务器注入的 HTTPS 状态时以它为准，否则按 443 端口兜底
// TODO: HTTP_HOST 仍来自客户端请求头，写入 system_config.url 前应改为由运维在 .env 配置站点域名
$currentScheme = installIsTrustedHttps() || (($_SERVER['SERVER_PORT'] ?? '') == 443) ? 'https' : 'http';
$currentHost   = $currentScheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/';

/**
 * 判断是否为 Ajax 请求（前端 fetch 统一带 X-Requested-With 头）
 *
 * @return bool
 */
function isAjax()
{
    return isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
}

/**
 * 检查目录/文件是否可写（Windows 开发环境直接视为可写）
 *
 * @param string $file 目录或文件路径
 * @return bool
 */
function isReadWrite($file)
{
    if (DIRECTORY_SEPARATOR == '\\') {
        return true;
    }
    if (DIRECTORY_SEPARATOR == '/' && @ini_get("safe_mode") === false) {
        return is_writable($file);
    }
    if (!is_file($file) || ($fp = @fopen($file, "r+")) === false) {
        return false;
    }
    fclose($fp);
    return true;
}

/**
 * 比较当前 PHP 版本是否不低于要求的最低版本
 *
 * @param string $version 最低版本号
 * @return bool
 */
function checkPhpVersion($version)
{
    $php_version = explode('-', phpversion());
    return strnatcasecmp($php_version[0], $version) >= 0;
}

/**
 * 汇总环境检测事实数据（PHP 版本 / 扩展 / 目录可写 / 安装锁状态）
 *
 * 服务端只输出事实，文案与展示逻辑由前端负责，检测结果可直接复用于 AJAX 重复检测。
 *
 * @return array
 */
function envFacts()
{
    // redis 为可选扩展（仅缓存驱动选 redis 时才需要），单独保留状态供前端提示
    $ext = ['redis' => extension_loaded('redis')];
    foreach (EXT_REQUIRED as $item) {
        $ext[$item] = extension_loaded($item);
    }
    // 必检目录：config/runtime/public 供框架运行，install/ 写安装锁，根目录写 .env
    $writable = [
        'config'  => isReadWrite(ROOT_PATH . 'config' . DS),
        'runtime' => isReadWrite(ROOT_PATH . 'runtime' . DS),
        'public'  => isReadWrite(ROOT_PATH . 'public' . DS),
        'install' => isReadWrite(INSTALL_PATH),
        '.'       => isReadWrite(ROOT_PATH),
    ];

    $missing    = [];
    foreach (EXT_REQUIRED as $item) {
        if (!$ext[$item]) {
            $missing[] = $item;
        }
    }
    $unwritable = [];
    foreach ($writable as $dir => $ok) {
        if (!$ok) {
            $unwritable[] = $dir;
        }
    }

    $phpOk  = checkPhpVersion(PHP_MIN);
    $locked = is_file(INSTALL_PATH . 'install.lock');

    return [
        'php'        => ['version' => phpversion(), 'min' => PHP_MIN, 'ok' => $phpOk],
        'ext'        => $ext,
        'writable'   => $writable,
        'missing'    => $missing,
        'unwritable' => $unwritable,
        'locked'     => $locked,
        // install 为"可立即安装"的总开关：全部检查通过且未安装过
        'install'    => $phpOk && empty($missing) && empty($unwritable) && !$locked,
    ];
}

/**
 * 统一输出 JSON 并结束请求
 *
 * 安装器是框架引导前的独立入口，无法走框架的 res_json，这里保持同样的 {code, msg, data} 结构。
 *
 * @param array $data 响应数据
 * @return void
 */
function jsonOut(array $data)
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 校验安装表单参数
 *
 * 数据库名与前缀会拼进 SQL，后台地址用于目录名，均按白名单严格限制；
 * $section 为 db 时只校验数据库与缓存（测试连接用），all 时包含管理员字段（执行安装用）。
 *
 * @param array  $post    表单数据
 * @param string $section 校验范围：db | all
 * @return array 字段名 => 错误文案，空数组表示通过
 */
function validateParams(array $post, string $section): array
{
    $errors = [];

    $hostname = trim($post['hostname'] ?? '');
    if (!preg_match('/^[A-Za-z0-9\.\-_]{1,255}$/', $hostname)) {
        $errors['hostname'] = '请填写有效的数据库地址';
    }
    $hostport = $post['hostport'] ?? '';
    if (!preg_match('/^\d{1,5}$/', (string)$hostport) || $hostport < 1 || $hostport > 65535) {
        $errors['hostport'] = '端口范围为 1-65535';
    }
    // 数据库名会拼进 SHOW TABLES / DROP TABLE 语句，仅允许字母数字下划线
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $post['database'] ?? '')) {
        $errors['database'] = '数据库名只能包含字母、数字和下划线';
    }
    if (trim($post['db_username'] ?? '') === '') {
        $errors['db_username'] = '请填写数据库用户名';
    }
    // 禁止空前缀，避免覆盖安装误删目标库中的全部数据表。
    if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $post['prefix'] ?? '')) {
        $errors['prefix'] = '表前缀不能为空，且只能包含字母、数字和下划线';
    }

    // 选择 redis 驱动时才校验 redis 连接参数
    if (($post['cache'] ?? '') === 'redis') {
        $cachePort = $post['cache_port'] ?? '';
        if (!preg_match('/^\d{1,5}$/', (string)$cachePort) || $cachePort < 1 || $cachePort > 65535) {
            $errors['cache_port'] = 'redis 端口范围为 1-65535';
        }
        $cacheSelect = $post['cache_select'] ?? '';
        if (!preg_match('/^\d{1,2}$/', (string)$cacheSelect) || $cacheSelect < 0 || $cacheSelect > 15) {
            $errors['cache_select'] = 'redis 数据库取值 0-15';
        }
    }

    if ($section === 'all') {
        // 统一小写，避免大小写不敏感文件系统产生目录及入口歧义。
        if (!preg_match('/^[a-z0-9]{2,32}$/', $post['admin_url'] ?? '')) {
            $errors['admin_url'] = '后台地址只能包含小写字母或数字，长度 2-32';
        } elseif (in_array($post['admin_url'], ['adminapi', 'install', 'static', 'api', 'index'], true)) {
            $errors['admin_url'] = '后台地址与系统入口冲突，请更换地址';
        }
        if (strlen($post['username'] ?? '') < 4) {
            $errors['username'] = '管理员账号不能小于 4 位数';
        }
        if (strlen($post['password'] ?? '') < 5) {
            $errors['password'] = '管理员密码不能小于 5 位数';
        }
    }

    return $errors;
}

/**
 * 测试数据库连接（action=testDb）
 *
 * 连接失败时按原因分类返回（connect/auth/unknown_db/invalid），前端据此给出针对性提示；
 * 同时统计库内同名前缀数据表，供前端展示"覆盖安装"确认。
 *
 * @param array $post 表单数据
 * @return void
 */
function testDbAction(array $post)
{
    $errors = validateParams($post, 'db');
    if (!empty($errors)) {
        jsonOut(['code' => 1, 'data' => ['ok' => false, 'reason' => 'invalid', 'fields' => $errors]]);
    }

    $database = $post['database'];
    $prefix   = $post['prefix'];

    $config = [
        'type'     => 'mysql',
        'hostname' => trim($post['hostname']),
        'username' => trim($post['db_username']),
        'password' => (string)($post['db_password'] ?? ''),
        'hostport' => $post['hostport'],
        'charset'  => 'utf8',
        'prefix'   => $prefix,
        'debug'    => true,
    ];
    Db::setConfig([
        'default'     => 'mysql',
        'connections' => ['mysql' => $config],
    ]);

    // 先测服务器连通性并取版本号
    try {
        $row     = Db::query("select version()");
        $version = array_values($row[0] ?? [])[0] ?? '';
    } catch (\Throwable $e) {
        // Access denied 是凭据错误，其余（连不上、超时、拒绝）一律归为连接失败
        $reason = stripos($e->getMessage(), 'access denied') !== false ? 'auth' : 'connect';
        jsonOut(['code' => 1, 'data' => ['ok' => false, 'reason' => $reason, 'message' => $e->getMessage()]]);
    }

    // 再确认目标库存在并统计同名前缀数据表，统计口径与覆盖安装一致。
    try {
        $tables   = Db::query("SHOW TABLES FROM `{$database}`");
        $prefixed = 0;
        foreach ($tables as $table) {
            if (stripos(array_values($table)[0], $prefix) === 0) {
                $prefixed++;
            }
        }
    } catch (\Throwable $e) {
        jsonOut(['code' => 1, 'data' => ['ok' => false, 'reason' => 'unknown_db', 'message' => $e->getMessage()]]);
    }

    jsonOut(['code' => 1, 'data' => [
        'ok'     => true,
        'reason' => 'ok',
        'server' => ['version' => (string)$version],
        'tables' => ['total' => count($tables), 'prefixed' => $prefixed],
    ]]);
}

/**
 * 检查后台构建目录及目标路径，避免安装时覆盖已有文件。
 *
 * @param string $adminUrl 后台目录名称
 * @return string 错误信息，空字符串表示可以继续
 */
function checkAdminDirectory(string $adminUrl): string
{
    $publicPath = ROOT_PATH . 'public' . DS;
    $source = $publicPath . 'admin';
    if (!is_dir($source) || is_link($source) || !is_file($source . DS . 'index.html')) {
        return '未找到有效的 public/admin 前端构建目录，请先部署前端构建产物';
    }
    $entries = @scandir($publicPath);
    if ($entries === false) {
        return '无法读取 public 目录，请检查目录权限';
    }
    foreach ($entries as $entry) {
        if (strcasecmp($entry, $adminUrl) === 0 && !($adminUrl === 'admin' && $entry === 'admin')) {
            return '后台目标路径已存在，请更换地址，安装器不会覆盖已有文件';
        }
    }
    return '';
}

/**
 * 取得安装互斥锁，必须在写库、删表、改名、写文件等副作用之前调用
 *
 * 用 runtime 下的独立互斥文件加 flock 排他锁：不占用 install.lock（安装锁代表
 * 安装已完成，会影响 envFacts 的安装状态判断），进程��束或异常中断时锁随句柄
 * 自动释放，不会留下需要人工清理的"僵尸锁"；runtime 在安装成功收尾时才清空，
 * 且清空发生在互斥锁持有期间，另一个并发安装进程必须先通过取锁前的
 * install.lock 二次确认或取锁失败被拒，不会与此清理并发执行。
 *
 * @return resource|false 成功返回文件句柄，已被占用或无法创建返回 false
 */
function acquireInstallLock()
{
    $runtime = ROOT_PATH . 'runtime' . DS;
    if (!is_dir($runtime) && !@mkdir($runtime, 0755, true) && !is_dir($runtime)) {
        return false;
    }
    // 'c' 模式：文件不存在则创建，存在则保留内容并从头打开，不会清空并发方的锁
    $handle = @fopen($runtime . 'install.mutex', 'c');
    if ($handle === false) {
        return false;
    }
    // 非阻塞独占：拿不到说明另一个安装请求正在执行，直接拒绝而不是排队等待
    if (!@flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }
    return $handle;
}

/**
 * 释放安装互斥锁
 *
 * @param resource|false $handle 锁句柄
 * @return void
 */
function releaseInstallLock($handle): void
{
    if (is_resource($handle)) {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * 使旧运行时密钥失效，必须在安装锁写盘之前、任何副作用之后调用
 *
 * 只处理运行时自动生成的三枚新密钥（config/security/ 下的 JWT 签名密钥与登录
 * 传输 RSA 密钥对，见 TokenService / RsaService）：重装后旧密钥必须失效，缺失时
 * 运行时会自动重新生成。config/rsa/*.pem、config/salt.php 等历史文件留给运维
 * 人工处置，安装器不代删。
 *
 * @return string 删除失败的文件清单，空串表示全部失效
 */
function invalidateRuntimeKeys(): string
{
    $failed = [];
    foreach (['jwt.key', 'rsa_login_private.pem', 'rsa_login_public.pem'] as $keyFile) {
        $path = ROOT_PATH . 'config' . DS . 'security' . DS . $keyFile;
        if (is_file($path) && !@unlink($path)) {
            $failed[] = 'config/security/' . $keyFile;
        }
    }
    return implode('、', $failed);
}

/**
 * 执行安装（action=install）
 *
 * 校验通过后：清空同名前缀表（覆盖时）→ 导入 install.sql → 初始化管理员 →
 * 写入 .env 与安装锁 → 清理运行时缓存。
 *
 * @return void
 */
function installAction(array $post)
{
    // 已安装（锁文件存在）时不允许重复安装，未安装时该检查不成立
    if (is_file(INSTALL_PATH . 'install.lock')) {
        jsonOut(['code' => 0, 'msg' => '已安装系统，如需重新安装请删除文件：/install/install.lock']);
    }

    $errors = validateParams($post, 'all');
    if (!empty($errors)) {
        jsonOut(['code' => 0, 'msg' => array_values($errors)[0]]);
    }

    // 互斥必须在任何副作用之前取得：并发请求只有一个能真正初始化，
    // 避免两个安装流程同时删表、导入 SQL、改名后台目录而互相破坏。
    $lockHandle = acquireInstallLock();
    if ($lockHandle === false) {
        jsonOut(['code' => 0, 'msg' => '另一个安装请求正在执行，请稍后刷新页面确认安装状态，不要重复提交']);
    }
    // 安装流程各分支都以 jsonOut 直接结束请求，用 shutdown 回调统一释放互斥锁
    register_shutdown_function('releaseInstallLock', $lockHandle);

    // 取锁后二次确认安装锁：前一个流程可能在"检查安装锁"与"取互斥锁"之间刚好完成
    if (is_file(INSTALL_PATH . 'install.lock')) {
        jsonOut(['code' => 0, 'msg' => '已安装系统，如需重新安装请删除文件：/install/install.lock']);
    }

    $cover         = !empty($post['cover']) && $post['cover'] == 1;
    $cache         = ($post['cache'] ?? '') === 'redis' ? 'redis' : 'file';
    $cacheHost     = !empty($post['cache_host']) ? $post['cache_host'] : '127.0.0.1';
    $cachePort     = !empty($post['cache_port']) ? $post['cache_port'] : '6379';
    $cachePassword = !empty($post['cache_password']) ? $post['cache_password'] : '';
    $cacheSelect   = !empty($post['cache_select']) ? $post['cache_select'] : 0;
    $database      = $post['database'];
    $hostname      = trim($post['hostname']);
    $hostport      = $post['hostport'];
    $dbUsername    = trim($post['db_username']);
    $dbPassword    = (string)($post['db_password'] ?? '');
    $prefix        = $post['prefix'];
    $adminUrl      = $post['admin_url'];
    $username      = $post['username'];
    $password      = $post['password'];

    // DB类初始化：mysql 连接不指定库（供 SHOW TABLES / 建库判断），install 连接指向目标库
    $config = [
        'type'     => 'mysql',
        'hostname' => $hostname,
        'username' => $dbUsername,
        'password' => $dbPassword,
        'hostport' => $hostport,
        'charset'  => 'utf8',
        'prefix'   => $prefix,
        'debug'    => true,
    ];
    Db::setConfig([
        'default'     => 'mysql',
        'connections' => [
            'mysql'   => $config,
            'install' => array_merge($config, ['database' => $database]),
        ],
    ]);

    // 检测数据库连接
    try {
        Db::query("select version()");
    } catch (\Throwable $e) {
        jsonOut(['code' => 0, 'msg' => '数据库连接失败']);
    }

    // 检测数据库是否存在（本安装器不代建库，需提前在面板中创建）
    $check = Db::query("SELECT schema_name FROM information_schema.schemata WHERE schema_name='{$database}'");
    if (empty($check)) {
        jsonOut(['code' => 0, 'msg' => '数据库不存在，请检查是否有该数据库']);
    }

    // 所有前置条件必须在删表前检查，避免安装中途失败导致已有数据丢失。
    $environment = envFacts();
    if (!$environment['install']) {
        jsonOut(['code' => 0, 'msg' => '安装环境不满足要求，请返回环境检查页面重新检测']);
    }
    if ($cache == 'redis' && !extension_loaded('redis')) {
        jsonOut(['code' => 0, 'msg' => '未安装redis，请先安装redis或者选择file']);
    }
    if (!is_readable(INSTALL_PATH . 'install.sql')) {
        jsonOut(['code' => 0, 'msg' => '安装文件install.sql不存在或不可读']);
    }

    $directoryError = checkAdminDirectory($adminUrl);
    if ($directoryError !== '') {
        jsonOut(['code' => 0, 'msg' => $directoryError]);
    }

    // 使旧运行时密钥失效：放在 checkAdminDirectory 成功之后、任何数据库/部署副作用
    // 之前（覆盖删表、导入 SQL、改后台目录、写 .env 与安装锁），此时尚未改动任何
    // 数据与部署文件，失败可以直接报告给用户修正，重试不会留下半初始化环境
    $keyFailure = invalidateRuntimeKeys();
    if ($keyFailure !== '') {
        jsonOut(['code' => 0, 'msg' => '旧运行时密钥删除失败，请检查文件权限后重试：' . $keyFailure]);
    }

    // 覆盖安装：删除同前缀数据表（口径与测试连接的统计一致）
    if ($cover) {
        $sql    = '';
        $tables = Db::query("SHOW TABLES FROM `{$database}`");
        foreach ($tables as $v) {
            if (stripos(array_values($v)[0], $prefix) === 0) {
                $sql .= "`" . array_values($v)[0] . "`,";
            }
        }
        $sql = rtrim($sql, ',');
        if ($sql) {
            Db::connect('install')->query('DROP TABLE ' . $sql);
        }
    }

    // 导入 sql 语句并写入配置
    $install = install($username, $password, array_merge($config, [
        'database'      => $database,
        'adminUrl'      => $adminUrl,
        'cache'         => $cache,
        'cacheHost'     => $cacheHost,
        'cachePort'     => $cachePort,
        'cachePassword' => $cachePassword,
        'cacheSelect'   => $cacheSelect,
    ]));
    if ($install !== true) {
        jsonOut(['code' => 0, 'msg' => '系统安装失败：' . $install]);
    }

    // 运行时缓存清理：持互斥锁完成，清完再释放（互斥文件就在 runtime 内，先删会让
    // 并发请求新建一把锁）。安装锁已在 install() 内写盘，二次确认（取锁后检查
    // install.lock）已保证不会有第二个安装进程并发进入；新后台首次登录时框架按需
    // 重建缓存，无需为保留缓存而跳过清理。
    do_rmdir(ROOT_PATH . 'runtime', false);
    releaseInstallLock($lockHandle);

    global $currentHost;
    jsonOut([
        'code' => 1,
        'msg'  => '系统安装成功，正在跳转登录页面',
        'url'  => $currentHost . $adminUrl . '/',
    ]);
}

// AJAX 按 action 分发（前端统一 POST 到当前 URL）
if (isAjax()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'env') {
        jsonOut(['code' => 1, 'data' => envFacts()]);
    } elseif ($action === 'testDb') {
        testDbAction($_POST);
    } elseif ($action === 'install') {
        installAction($_POST);
    }
    jsonOut(['code' => 0, 'msg' => '未知操作']);
}

/**
 * 解析并替换 SQL 文件中的表前缀，按语句拆分为数组
 *
 * @param string $from 原前缀
 * @param string $to   目标前缀
 * @param string $sql  SQL 文件内容
 * @return array SQL 语句数组
 */
function parseSql($from, $to, $sql = '')
{
    list($pure_sql, $comment) = [[], false];
    $sql = explode("\n", trim(str_replace(["\r\n", "\r"], "\n", $sql)));
    foreach ($sql as $key => $line) {
        if ($line == '') {
            continue;
        }
        if (preg_match("/^(#|--)/", $line)) {
            continue;
        }
        if (preg_match("/^\/\*(.*?)\*\//", $line)) {
            continue;
        }
        if (substr($line, 0, 2) == '/*') {
            $comment = true;
            continue;
        }
        if (substr($line, -2) == '*/') {
            $comment = false;
            continue;
        }
        if ($comment) {
            continue;
        }
        if ($from != '') {
            $line = str_replace('`' . $from, '`' . $to, $line);
        }
        if ($line == 'BEGIN;' || $line == 'COMMIT;') {
            continue;
        }
        array_push($pure_sql, $line);
    }
    $pure_sql = implode("\n", $pure_sql);
    $pure_sql = explode(";\n", $pure_sql);
    return $pure_sql;
}

/**
 * 执行安装：导入数据表、初始化管理员、写入配置文件与安装锁
 *
 * @param string $username 管理员账号
 * @param string $password 管理员密码
 * @param array  $config   数据库与站点配置
 * @return true|string 成功返回 true，失败返回错误信息
 */
function install($username, $password, $config)
{
    // 安装SQL与安装器同目录（install/下），文件缺失时直接返回失败信息由外层提示
    $sqlFile = __DIR__ . DIRECTORY_SEPARATOR . 'install.sql';
    if (!is_file($sqlFile)) {
        return '安装文件install.sql不存在';
    }
    $sqlPath = file_get_contents($sqlFile);
    $sqlArray = parseSql('zz_', $config['prefix'], $sqlPath);
    $source = ROOT_PATH . 'public' . DS . 'admin';
    $target = ROOT_PATH . 'public' . DS . $config['adminUrl'];
    $renamed = false;
    $envPath = ROOT_PATH . '.env';
    $envExisted = file_exists($envPath);
    $envOriginal = $envExisted ? @file_get_contents($envPath) : false;
    if ($envExisted && $envOriginal === false) {
        return '无法读取原有 .env，无法在失败时恢复配置';
    }
    $envChanged = false;
    $lockCreated = false;
    try {
        Db::connect('install')->startTrans();
        foreach ($sqlArray as $vo) {
            // 跳过空语句（分段解析可能产生空元素，空SQL会导致PDO fatal）
            if (trim($vo) === '') {
                continue;
            }
            Db::connect('install')->execute($vo);
        }
        $res = Db::connect('install')
            ->name('system_user')
            ->where('id', 1)
            ->update([
                'username'    => $username,
                'password'    => password_hash($password, PASSWORD_BCRYPT),
                'create_time' => time(),
                'update_time' => 0,
                'login_time'  => 0,
                'head_img'    => '/static/admin/images/head.jpg',
                'status'      => 1,
                'phone'       => '',
                'email'       => '',
                'role'        => 1
            ]);
        if (!$res) {
            throw new \RuntimeException('修改管理员信息失败');
        }
        global $currentHost;
        Db::connect('install')->name('system_config')->where('k','url')->update(['v' => $currentHost]);
        Db::connect('install')->name('system_log')->delete(true);
        Db::connect('install')->name('system_notice')->delete(true);

        // 再次检查并改名，避免导入期间新出现的目标路径被覆盖。
        $directoryError = checkAdminDirectory($config['adminUrl']);
        if ($directoryError !== '') {
            throw new \RuntimeException($directoryError);
        }
        if ($config['adminUrl'] !== 'admin') {
            // TODO: PHP 的 rename 在部分 Unix 系统可覆盖并发创建的空目录；需使用支持 NOREPLACE 的原子目录迁移方案。
            if (!@rename($source, $target)) {
                throw new \RuntimeException('后台目录改名失败，请检查 public 目录权限');
            }
            $renamed = true;
        }

        // 先写配置再生成安装锁：任一写入失败都不能向前端报告安装成功。
        $envChanged = true;
        if (file_put_contents($envPath, getDatabaseConfig($config)) === false) {
            throw new \RuntimeException('写入 .env 失败，请检查站点根目录权限');
        }
        Db::connect('install')->commit();
        $lockHandle = @fopen(INSTALL_PATH . 'install.lock', 'x');
        if ($lockHandle === false) {
            throw new \RuntimeException('创建安装锁失败，请检查 install 目录权限及锁文件');
        }
        $lockCreated = true;
        $lockWritten = fwrite($lockHandle, date('Y-m-d H:i:s')) !== false;
        $lockClosed = fclose($lockHandle);
        if (!$lockWritten || !$lockClosed) {
            throw new \RuntimeException('写入安装锁失败，请检查 install 目录权限');
        }
    } catch (\Throwable $e) {
        try {
            Db::connect('install')->rollback();
        } catch (\Throwable $rollbackError) {
            // MySQL DDL 会隐式提交，回滚失败时仍需继续恢复文件。
        }
        $message = $e->getMessage();
        if ($lockCreated && !@unlink(INSTALL_PATH . 'install.lock')) {
            $message .= '；安装锁未能移除，请手动检查 install/install.lock';
        }
        if ($envChanged) {
            if ($envExisted && @file_put_contents($envPath, $envOriginal) === false) {
                $message .= '；原 .env 未能恢复，请手动检查配置';
            } elseif (!$envExisted && file_exists($envPath) && !@unlink($envPath)) {
                $message .= '；新建的 .env 未能移除，请手动检查配置';
            }
        }
        $message .= '；MySQL 建表操作无法回滚，请检查数据库后再决定是否重试';
        if ($renamed && (file_exists($source) || is_link($source) || !@rename($target, $source))) {
            $message .= '；后台目录未能恢复，请手动将 public/' . $config['adminUrl'] . ' 改回 public/admin';
        }
        return $message;
    }
    return true;
}

/**
 * 生成 .env 配置文件内容
 *
 * .env为ini单行格式，hostname/账号/密码/redis密码来自表单未受白名单约束，
 * 换行等控制字符可注入伪造任意环境变量（如开APP_DEBUG），写入前统一剥离。
 *
 * @param array $data 数据库与站点配置
 * @return string
 */
function getDatabaseConfig($data)
{
    $sanitizeLine = function ($value) {
        return str_replace(["\r", "\n", "\0"], '', trim((string)$value));
    };
    foreach (['hostname', 'username', 'password', 'hostport', 'cachePassword'] as $key) {
        $data[$key] = $sanitizeLine($data[$key] ?? '');
    }
    // 默认后台保留历史别名，自定义目录与前端请求的同名别名保持一致。
    $adminApi = $data['adminUrl'] === 'admin' ? 'adminapi' : $data['adminUrl'];
    $config = <<<EOT
APP_DEBUG = false

[APP]
DEFAULT_TIMEZONE = Asia/Shanghai

[DATABASE]
TYPE = mysql
HOSTNAME = {$data['hostname']}
DATABASE = {$data['database']}
USERNAME = {$data['username']}
PASSWORD = {$data['password']}
HOSTPORT = {$data['hostport']}
CHARSET = utf8
DEBUG = true
PREFIX = {$data['prefix']}

[ZZ]
# 后台登录验证码开关
CAPTCHA = true

# 单点登录开关（同一账号仅一处登录，默认开启）
SINGLE_LOGIN = true

# 登录滑动续期（访问一次自动重签续期）
RENEW_EXPIRES_DAYS = 7

# 默认后台使用 adminapi，自定义后台目录使用同名 API 别名
ADMIN_API = {$adminApi}

[CACHE]
# 默认缓存驱动
DRIVER = {$data['cache']}
# 缓存驱动地址
HOST = {$data['cacheHost']}
# 缓存驱动端口
PORT = {$data['cachePort']}
# 缓存驱动密码
PASSWORD = {$data['cachePassword']}
# 缓存驱动数据库（0-15）
SELECT = {$data['cacheSelect']}

[LANG]
default_lang = zh-cn

EOT;
    return $config;
}

/**
 * 递归删除目录（$self 为 false 时保留目录本身，仅清空内容）
 *
 * @param string $dirname 目录路径
 * @param bool   $self    是否删除目录本身
 * @return bool
 */
function do_rmdir($dirname, $self = true)
{
    if (!file_exists($dirname)) {
        return false;
    }
    if (is_file($dirname) || is_link($dirname)) {
        return unlink($dirname);
    }
    $dir = dir($dirname);
    if ($dir) {
        while (false !== $entry = $dir->read()) {
            if ($entry == '.' || $entry == '..') {
                continue;
            }
            do_rmdir($dirname . '/' . $entry);
        }
    }
    $dir->close();
    $self && rmdir($dirname);
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="light" data-theme-pref="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    <title>安装向导 · <?php echo $title; ?></title>
    <link rel="icon" href="/static/admin/images/logo.png">
    <link rel="stylesheet" href="/static/common/fonts/material-icons.css" media="all">
    <link rel="stylesheet" href="/static/common/css/install.css?v=<?php echo time() ?>" media="all">
    <script>
        /* 首屏防闪：主题在 CSS 生效前定下来，避免暗色用户先看到白屏再翻转 */
        (function () {
            var root = document.documentElement;
            try {
                var pref = localStorage.getItem('zz-install-theme') || 'auto';
                if (pref !== 'light' && pref !== 'dark') pref = 'auto';
                var dark = pref === 'dark' || (pref === 'auto' && window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches);
                root.setAttribute('data-theme', dark ? 'dark' : 'light');
                root.setAttribute('data-theme-pref', pref);
            } catch (e) {
                root.setAttribute('data-theme', 'light');
            }
        })();
    </script>
</head>

<body>
<script type="application/json" id="boot"><?php echo json_encode(['host' => $currentHost, 'env' => envFacts()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>

<header class="topbar">
    <div class="brand">
        <img src="/static/admin/images/logo.png" alt="">
        <span class="brand-name"><?php echo $title; ?></span>
        <span class="chip">安装向导</span>
    </div>
    <div class="tools">
        <div class="seg" role="group" aria-label="主题" id="theme-seg">
            <button type="button" data-pref="light" title="浅色"><span class="mi material-icons-outlined">light_mode</span></button>
            <button type="button" data-pref="auto" title="跟随系统"><span class="mi material-icons-outlined">brightness_auto</span></button>
            <button type="button" data-pref="dark" title="深色"><span class="mi material-icons-outlined">dark_mode</span></button>
        </div>
    </div>
</header>

<main class="stage">
    <div class="panel">
        <ol class="steps" id="steps">
            <li class="step active" data-step="0"><span class="step-dot"><span class="n">1</span></span><span class="step-title">环境检查</span></li>
            <li class="step" data-step="1"><span class="step-dot"><span class="n">2</span></span><span class="step-title">数据库</span></li>
            <li class="step" data-step="2"><span class="step-dot"><span class="n">3</span></span><span class="step-title">管理员</span></li>
            <li class="step" data-step="3"><span class="step-dot"><span class="n">4</span></span><span class="step-title">完成</span></li>
        </ol>
        <div id="panel"></div>
    </div>
</main>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script>
(function () {
    'use strict';

    /* ================================================================
       启动数据（服务端只给事实，不给文案）
       ================================================================ */
    var BOOT = {};
    try { BOOT = JSON.parse(document.getElementById('boot').textContent || '{}'); } catch (e) {}
    var env = BOOT.env || {};

    /* 目录用途说明（与后端 envFacts 的 writable 键一一对应） */
    var DIR_DESC = {
        'config':  '框架与应用配置',
        'runtime': '缓存与运行时文件',
        'public':  '静态资源与上传目录',
        'install': '安装锁文件',
        '.':       '站点根目录（写入 .env）'
    };
    /* 安装进度文案（顺序与后端 installAction 实际执行顺序一致，不编百分比） */
    var INSTALL_LINES = ['导入数据表结构', '初始化管理员账号', '写入站点配置', '生成 .env 配置文件', '清理缓存并锁定安装'];

    /* ================================================================
       状态
       ================================================================ */
    var state = {
        step: 0,
        form: {
            hostname: '127.0.0.1', hostport: '3306', database: 'zz', db_username: 'root', db_password: '', prefix: 'zz_',
            cache: 'file', cache_host: '127.0.0.1', cache_port: '6379', cache_password: '', cache_select: '0',
            admin_url: 'admin', username: 'admin', password: '', re_password: ''
        },
        dbResult: null,          // 最近一次测试连接的结果
        dbTestedFor: '',         // 测试时的表单指纹，参数变了就作废
        overwriteOk: false,      // 用户已确认覆盖同名前缀数据表
        installError: null,
        installUrl: ''           // 安装成功后的后台完整地址
    };
    // 表单在刷新后回显（sessionStorage）；密码类字段不落盘，避免明文残留
    var PERSIST_SKIP = {db_password: 1, cache_password: 1, password: 1, re_password: 1};
    try {
        var saved = JSON.parse(sessionStorage.getItem('zz-install-state') || 'null');
        if (saved && saved.form) {
            Object.keys(state.form).forEach(function (k) {
                if (typeof saved.form[k] === 'string' && !PERSIST_SKIP[k]) state.form[k] = saved.form[k];
            });
            // 密码与连接测试结果不持久化，刷新后必须重新测试数据库。
            if (typeof saved.step === 'number' && saved.step > 0 && env.install) state.step = 1;
        }
    } catch (e) {}
    function persist() {
        var form = {};
        Object.keys(state.form).forEach(function (k) { if (!PERSIST_SKIP[k]) form[k] = state.form[k]; });
        try { sessionStorage.setItem('zz-install-state', JSON.stringify({step: state.step, form: form})); } catch (e) {}
    }
    // 数据库连接指纹：任何一项变化都让上次的测试结果作废
    function dbFingerprint() {
        var f = state.form;
        return JSON.stringify([f.hostname, f.hostport, f.database, f.db_username, f.db_password, f.prefix]);
    }

    var panel = document.getElementById('panel');
    var toastTimer = null;
    function toast(msg) {
        var el = document.getElementById('toast');
        el.textContent = msg;
        el.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.classList.remove('show'); }, 1600);
    }

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }

    function post(data) {
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(window.location.href, {method: 'POST', body: body, headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
            .then(function (r) { return r.text(); })
            .then(function (txt) {
                try { return JSON.parse(txt); } catch (e) { throw new Error('服务器返回了意外的响应'); }
            });
    }

    function setStep(n) {
        state.step = n;
        persist();
        document.querySelectorAll('#steps .step').forEach(function (li) {
            var i = +li.getAttribute('data-step');
            li.classList.toggle('active', i === n);
            li.classList.toggle('done', i < n);
            var dot = li.querySelector('.step-dot');
            dot.innerHTML = i < n ? '<span class="mi material-icons-outlined">check</span>' : '<span class="n">' + (i + 1) + '</span>';
        });
        render();
        window.scrollTo({top: 0, behavior: 'smooth'});
    }

    /* 视图切换：换步骤时旧视图先淡出再换新内容；同一步内重绘（如轮询刷新）时直接替换，避免闪烁 */
    var instantSwap = false;
    function swap(html, after) {
        var old = panel.firstElementChild;
        var go = function () {
            panel.innerHTML = '<div class="view">' + html + '</div>';
            if (after) after(panel.firstElementChild);
        };
        if (old && !instantSwap && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
            old.classList.add('leaving');
            old.style.pointerEvents = 'none';   /* 淡出期间别再响应点击 */
            setTimeout(go, 160);
        } else {
            go();
        }
    }

    function render(instant) {
        stopPoll();
        instantSwap = !!instant;
        try {
            if (state.step === 0) renderEnv();
            else if (state.step === 1) renderDb();
            else if (state.step === 2) renderAdmin();
            else renderDone();
        } finally {
            instantSwap = false;
        }
    }

    /* ================================================================
       主题切换（三段式：浅色 / 跟随系统 / 深色）
       ================================================================ */
    (function theme() {
        var seg = document.getElementById('theme-seg');
        var mq = window.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : null;
        function apply(pref) {
            var dark = pref === 'dark' || (pref === 'auto' && mq && mq.matches);
            document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
            document.documentElement.setAttribute('data-theme-pref', pref);
            seg.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-pref') === pref)); });
        }
        apply(document.documentElement.getAttribute('data-theme-pref') || 'auto');
        seg.addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            var pref = b.getAttribute('data-pref');
            try { localStorage.setItem('zz-install-theme', pref); } catch (err) {}
            apply(pref);
        });
        if (mq && mq.addEventListener) mq.addEventListener('change', function () {
            if (document.documentElement.getAttribute('data-theme-pref') === 'auto') apply('auto');
        });
    })();

    /* ================================================================
       第 1 步：环境检查
       ================================================================ */
    var pollTimer = null;
    var POLL_S = 4;
    var lastIssues = -1;
    function stopPoll() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

    // 统计需要处理的检查项数量（PHP 版本 + 缺失扩展 + 不可写目录），驱动横幅文案与是否轮询
    function envIssues(e) {
        var n = 0;
        if (!(e.php && e.php.ok)) n++;
        n += (e.missing || []).length;
        n += (e.unwritable || []).length;
        return n;
    }

    function pill(ok, okText, badText, optText) {
        if (arguments.length > 3 && !ok) return '<span class="pill opt"><span class="mi material-icons-outlined">remove</span>' + esc(optText) + '</span>';
        return '<span class="pill ' + (ok ? 'ok' : 'bad') + '"><span class="mi material-icons-outlined">' + (ok ? 'check' : 'close') + '</span>' + esc(ok ? okText : badText) + '</span>';
    }

    function renderEnv() {
        stopPoll();   /* 从 recheck() 直接进来时也要先清掉旧计时器，否则每次状态变化都叠一个新的 setInterval */
        var e = env;
        var issues = envIssues(e);
        var ok = !!e.install;
        var locked = !!e.locked;
        var extKeys = Object.keys(e.ext || {}).filter(function (k) { return k !== 'redis'; });
        var fsKeys = Object.keys(e.writable || {});
        var php = e.php || {};

        var bannerHtml;
        if (locked) {
            bannerHtml = banner('bad', 'lock', '系统已安装过',
                '检测到安装锁文件。如需重新安装，请删除 <code>install/install.lock</code> 后刷新本页。');
        } else if (ok) {
            bannerHtml = banner('ok', 'verified', '环境就绪', '所有检查项均已通过，可以开始安装。');
        } else {
            bannerHtml = banner('warn', 'error_outline', '还有 ' + issues + ' 项需要处理',
                '按下面的提示修复后，本页会自动重新检测。',
                '<span class="aux"><span class="spin" style="width:14px;height:14px;border-width:2px"></span>每 ' + POLL_S + ' 秒自动检测</span>');
        }

        var html = '' +
            '<span class="eyebrow">第 1 步 · 环境检查</span>' +
            '<h1>检查运行环境</h1>' +
            '<p class="lead">安装前先确认服务器满足要求。发现问题会告诉你怎么修，修好后这里会自动更新。</p>' +
            bannerHtml +

            '<div class="card"><div class="card-h"><h3>运行环境</h3></div><div class="rows">' +
                '<div class="row"><span class="ico"><span class="mi material-icons-outlined">memory</span></span>' +
                    '<div class="grow"><div class="name">PHP 版本 <code>' + esc(php.version || '?') + '</code></div>' +
                    '<div class="sub">当前 ' + esc(php.version || '?') + '，需要 ' + esc(php.min) + ' 或更高</div></div>' +
                    pill(php.ok, '已就绪', '版本过低') +
                '</div>' +
                '<div class="row"><span class="ico"><span class="mi material-icons-outlined">bolt</span></span>' +
                    '<div class="grow"><div class="name">Redis 扩展</div>' +
                    '<div class="sub">可选，未安装时请使用 file 缓存驱动</div></div>' +
                    pill(e.ext && e.ext.redis, '已安装', '', '可选，未安装') +
                '</div>' +
            '</div></div>' +

            '<div class="card"><div class="card-h"><h3>PHP 扩展</h3><span class="help">' +
                extKeys.filter(function (k) { return e.ext[k]; }).length + ' / ' + extKeys.length + '</span></div>' +
                '<div class="ext-grid">' + extKeys.map(function (k) {
                    return '<div class="ext ' + (e.ext[k] ? 'ok' : 'bad') + '"><span>' + esc(k) + '</span><span class="mi material-icons-outlined">' + (e.ext[k] ? 'check_circle' : 'cancel') + '</span></div>';
                }).join('') + '</div>' +
            '</div>' +

            '<div class="card"><div class="card-h"><h3>目录权限</h3></div><div class="rows">' + fsKeys.map(function (k) {
                var w = e.writable[k];
                return '<div class="row"><span class="ico"><span class="mi material-icons-outlined">' + (w ? 'folder' : 'folder_off') + '</span></span>' +
                    '<div class="grow"><div class="name"><code>' + (k === '.' ? './' : esc(k) + '/') + '</code></div><div class="sub">' + esc(DIR_DESC[k] || '') + '</div></div>' +
                    pill(w, '可写', '不可写') + '</div>';
            }).join('') + '</div></div>' +

            (locked || ok ? '' : renderFix(e)) +

            '<div class="actions">' +
                '<button type="button" class="btn btn-ghost" id="recheck"><span class="mi material-icons-outlined">refresh</span><span>重新检测</span></button>' +
                '<span class="spacer"></span>' +
                '<button type="button" class="btn btn-primary" id="next" ' + (ok ? '' : 'disabled') + '><span>下一步</span><span class="mi material-icons-outlined">arrow_forward</span></button>' +
            '</div>';

        swap(html, function (view) {
            view.querySelector('#next').addEventListener('click', function () { if (env.install) setStep(1); });
            view.querySelector('#recheck').addEventListener('click', function () { recheck(true); });
            bindCopy(view);
            /* 只有"真的有问题"时才轮询；已安装（锁文件）是人工状态，轮询没有意义 */
            if (!locked && !ok) pollTimer = setInterval(function () { recheck(false); }, POLL_S * 1000);
        });
    }

    function banner(kind, icon, title, body, aux) {
        return '<div class="banner ' + kind + '"><span class="mi material-icons-outlined">' + icon + '</span><div style="flex:1;min-width:0"><b>' + title + '</b>' + (body ? '<p>' + body + '</p>' : '') + '</div>' + (aux || '') + '</div>';
    }

    /* 修复指引：只在有问题时出现，命令可一键复制 */
    function renderFix(e) {
        var items = [];
        var php = e.php || {};
        if (!php.ok) {
            items.push('<div class="fix-item"><b>PHP 版本</b><p>PHP 版本过低（当前 ' + esc(php.version) + '），本程序需要 ' + esc(php.min) + ' 及以上。请在宝塔等面板里切换到更高的 PHP 版本，或更换运行环境。</p></div>');
        }
        var missing = e.missing || [];
        if (missing.length) {
            // 扩展名 → 常见包管理器的包名映射（pdo/pdo_mysql 都由 mysql 包提供）
            var map = function (m, apt) {
                if (m === 'pdo' || m === 'pdo_mysql') return apt ? 'php8.2-mysql' : 'php-mysqlnd';
                return (apt ? 'php8.2-' : 'php-') + m;
            };
            var apt = 'apt install ' + missing.map(function (m) { return map(m, true); }).filter(function (v, i, a) { return a.indexOf(v) === i; }).join(' ');
            var yum = 'yum install ' + missing.map(function (m) { return map(m, false); }).filter(function (v, i, a) { return a.indexOf(v) === i; }).join(' ');
            // fileinfo 无法用 docker-php-ext-install 安装（编译内置），Docker 命令中剔除
            var dkExts = missing.filter(function (m) { return m !== 'fileinfo'; });
            items.push('<div class="fix-item"><b>缺少扩展：' + esc(missing.join(', ')) + '</b>' +
                '<p>宝塔 / aaPanel：软件商店 → 对应 PHP 版本 → 设置 → 安装扩展，勾选后安装。</p>' +
                cmd('命令行', apt) + cmd('', yum) + (dkExts.length ? cmd('Docker', 'docker-php-ext-install ' + dkExts.join(' ')) : '') +
                '<p>安装完成后重启 PHP 即可生效。</p></div>');
        }
        var unw = e.unwritable || [];
        if (unw.length) {
            items.push('<div class="fix-item"><b>以下目录不可写：' + esc(unw.map(function (d) { return d === '.' ? './' : d + '/'; }).join(', ')) + '</b>' +
                '<p>把站点目录的所有者改成运行 PHP 的用户（宝塔通常是 www）：</p>' +
                cmd('', 'chown -R www:www /path/to/site && chmod -R 755 /path/to/site') + '</div>');
        }
        if (!items.length) return '';
        return '<div class="card fix"><div class="card-h"><h3>如何修复</h3></div><div class="fix-body">' + items.join('') + '</div></div>';
    }
    function cmd(label, text) {
        return '<div class="cmd">' + (label ? '<span class="k">' + esc(label) + '</span>' : '') + '<span class="txt">' + esc(text) + '</span>' +
            '<button type="button" class="copy" data-copy="' + esc(text) + '" title="复制"><span class="mi material-icons-outlined">content_copy</span></button></div>';
    }
    function bindCopy(view) {
        view.querySelectorAll('[data-copy]').forEach(function (b) {
            b.addEventListener('click', function () {
                var text = b.getAttribute('data-copy');
                var done = function () { toast('已复制'); };
                if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text); done(); });
                else { fallbackCopy(text); done(); }
            });
        });
    }
    function fallbackCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
        document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
    }

    var rechecking = false;
    function recheck(manual) {
        if (rechecking) return;
        rechecking = true;
        var btn = panel.querySelector('#recheck');
        if (manual && btn) { btn.classList.add('loading'); btn.innerHTML = '<span class="spin"></span><span>检测中…</span>'; }
        post({action: 'env'}).then(function (res) {
            if (res && res.code === 1 && res.data) {
                var before = env.install;
                env = res.data;
                if (state.step === 0) {
                    /* 状态变了才重绘，免得每 4 秒闪一下 */
                    if (manual || env.install !== before || envIssues(env) !== lastIssues) renderEnv();
                    lastIssues = envIssues(env);
                }
            } else if (manual) toast('服务器返回了意外的响应');
        }).catch(function () { if (manual) toast('网络错误，请稍后重试'); }).then(function () { rechecking = false; });
    }

    /* ================================================================
       表单工具
       ================================================================ */
    function field(opt) {
        var tail = '';
        if (opt.password) tail = '<button type="button" class="tail" data-eye="' + opt.name + '" title="显示密码"><span class="mi material-icons-outlined">visibility</span></button>';
        return '<div class="field ' + (opt.span || '') + '" data-field="' + opt.name + '">' +
            '<label class="label" for="f-' + opt.name + '"><span>' + esc(opt.label) + '</span>' + (opt.optional ? '<span class="opt">可选</span>' : '') + '</label>' +
            '<div class="control' + (tail ? ' has-tail' : '') + '">' +
            '<input class="input" id="f-' + opt.name + '" name="' + opt.name + '" type="' + (opt.password ? 'password' : (opt.type || 'text')) + '" value="' + esc(opt.value || '') + '"' +
            ' autocomplete="' + (opt.autocomplete || 'off') + '" autocapitalize="off" autocorrect="off" spellcheck="false"' + (opt.inputmode ? ' inputmode="' + opt.inputmode + '"' : '') + (opt.placeholder ? ' placeholder="' + esc(opt.placeholder) + '"' : '') + '>' +
            tail + '</div>' +
            '<div class="help" data-help>' + esc(opt.help || '') + '</div>' + (opt.extra || '') +
            '</div>';
    }
    function bindForm(view, names, onChange) {
        names.forEach(function (n) {
            var input = view.querySelector('[name="' + n + '"]');
            if (!input) return;
            input.addEventListener('input', function () {
                state.form[n] = input.value;
                persist();
                clearInvalid(view, n);
                if (onChange) onChange(n, input.value);
            });
            input.addEventListener('blur', function () { validateField(view, n, true); });
        });
        view.querySelectorAll('[data-eye]').forEach(function (b) {
            b.addEventListener('click', function () {
                var input = view.querySelector('[name="' + b.getAttribute('data-eye') + '"]');
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                b.title = show ? '隐藏密码' : '显示密码';
                b.querySelector('.mi').textContent = show ? 'visibility_off' : 'visibility';
                input.focus();
            });
        });
        view.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target.tagName === 'INPUT') {
                e.preventDefault();
                var primary = view.querySelector('.btn-primary');
                if (primary && !primary.disabled) primary.click();
            }
        });
        var first = null;
        names.some(function (n) { var i = view.querySelector('[name="' + n + '"]'); if (i && !i.value) { first = i; return true; } return false; });
        (first || view.querySelector('[name="' + names[0] + '"]')).focus({preventScroll: true});
    }
    function setInvalid(view, name, msg) {
        var f = view.querySelector('[data-field="' + name + '"]');
        if (!f) return;
        f.classList.add('invalid'); f.classList.remove('ok');
        f.querySelector('[data-help]').textContent = msg;
        f.querySelector('input').setAttribute('aria-invalid', 'true');
    }
    function clearInvalid(view, name) {
        var f = view.querySelector('[data-field="' + name + '"]');
        if (!f || !f.classList.contains('invalid')) return;
        f.classList.remove('invalid');
        f.querySelector('[data-help]').textContent = f.getAttribute('data-help-default') || '';
        f.querySelector('input').removeAttribute('aria-invalid');
    }
    /* 记录各字段默认帮助文案，校验失败切换为错误、修正后还原 */
    function rememberHelp(view) {
        view.querySelectorAll('.field').forEach(function (f) { f.setAttribute('data-help-default', f.querySelector('[data-help]').textContent); });
    }

    /* 校验规则与后端 validateParams 保持一致 */
    var RULES = {
        hostname: function (v) { return /^[A-Za-z0-9\.\-_]{1,255}$/.test(v.trim()) ? '' : '请填写有效的数据库地址'; },
        hostport: function (v) { return (/^\d{1,5}$/.test(v) && +v >= 1 && +v <= 65535) ? '' : '端口范围为 1-65535'; },
        database: function (v) { return /^[A-Za-z0-9_]{1,64}$/.test(v) ? '' : '数据库名只能包含字母、数字和下划线'; },
        db_username: function (v) { return v.trim() ? '' : '请填写数据库用户名'; },
        prefix: function (v) { return /^[A-Za-z0-9_]{1,32}$/.test(v) ? '' : '表前缀不能为空，且只能包含字母、数字和下划线'; },
        cache_port: function (v) { return (/^\d{1,5}$/.test(v) && +v >= 1 && +v <= 65535) ? '' : 'redis 端口范围为 1-65535'; },
        cache_select: function (v) { return (/^\d{1,2}$/.test(v) && +v >= 0 && +v <= 15) ? '' : 'redis 数据库取值 0-15'; },
        admin_url: function (v) {
            if (!/^[a-z0-9]{2,32}$/.test(v)) return '后台地址只能包含小写字母或数字，长度 2-32';
            return ['adminapi', 'install', 'static', 'api', 'index'].indexOf(v) < 0 ? '' : '后台地址与系统入口冲突，请更换地址';
        },
        username: function (v) { return v.length >= 4 ? '' : '管理员账号不能小于 4 位数'; },
        password: function (v) { return v.length >= 5 ? '' : '管理员密码不能小于 5 位数'; },
        re_password: function (v) { return v === state.form.password ? '' : '两次输入的密码不一致'; }
    };
    function validateField(view, name) {
        var rule = RULES[name];
        if (!rule) return true;
        var msg = rule(state.form[name] || '');
        if (msg) { setInvalid(view, name, msg); return false; }
        clearInvalid(view, name);
        return true;
    }
    function validateAll(view, names) {
        var firstBad = null;
        names.forEach(function (n) { if (!validateField(view, n) && !firstBad) firstBad = n; });
        if (firstBad) { var i = view.querySelector('[name="' + firstBad + '"]'); if (i) i.focus(); }
        return !firstBad;
    }

    /* ================================================================
       第 2 步：数据库（含缓存驱动）
       ================================================================ */
    var DB_NAMES = ['hostname', 'hostport', 'database', 'db_username', 'db_password', 'prefix'];
    var REDIS_NAMES = ['cache_host', 'cache_port', 'cache_password', 'cache_select'];

    function renderDb() {
        var f = state.form;
        var redisOn = f.cache === 'redis';
        var html = '' +
            '<span class="eyebrow">第 2 步 · 数据库</span>' +
            '<h1>连接数据库</h1>' +
            '<p class="lead">填写 MySQL 连接信息，继续之前会先测试连接，后面的步骤就不会因为它失败。</p>' +
            '<form class="form" id="db-form" autocomplete="off" novalidate>' +
                field({name: 'hostname', label: '数据库地址', value: f.hostname, help: '通常是 127.0.0.1', span: 'c4'}) +
                field({name: 'hostport', label: '端口', value: f.hostport, inputmode: 'numeric', span: 'c2'}) +
                field({name: 'database', label: '数据库名称', value: f.database, help: '只能包含字母、数字和下划线，需提前创建'}) +
                field({name: 'db_username', label: '数据库账号', value: f.db_username, span: 'c3'}) +
                field({name: 'db_password', label: '数据库密码', value: f.db_password, password: true, span: 'c3', autocomplete: 'new-password'}) +
                field({name: 'prefix', label: '数据表前缀', value: f.prefix, help: '不能为空；多个程序共用一个数据库时用前缀区分'}) +
            '</form>' +

            '<div class="card" style="margin-top:15px"><div class="card-h"><h3>缓存驱动</h3><span class="help">配置写入 .env 文件</span></div>' +
                '<div style="padding:2px 16px 12px">' +
                    '<div class="radio-line">' +
                        '<label><input type="radio" name="cache" value="file"' + (redisOn ? '' : ' checked') + '> file</label>' +
                        '<label><input type="radio" name="cache" value="redis"' + (redisOn ? ' checked' : '') + '> redis</label>' +
                    '</div>' +
                    (env.ext && env.ext.redis ? '' : '<div class="help" style="color:var(--warn);margin-top:6px">未检测到 redis 扩展，选择 redis 将无法安装，建议使用 file</div>') +
                    '<form class="form" id="redis-form" autocomplete="off" novalidate' + (redisOn ? '' : ' hidden') + '>' +
                        field({name: 'cache_host', label: 'redis 地址', value: f.cache_host, span: 'c4'}) +
                        field({name: 'cache_port', label: 'redis 端口', value: f.cache_port, inputmode: 'numeric', span: 'c2'}) +
                        field({name: 'cache_password', label: 'redis 密码', value: f.cache_password, password: true, span: 'c3', optional: true, autocomplete: 'new-password', help: '设置或修改密码后，需要重载配置才会生效'}) +
                        field({name: 'cache_select', label: 'redis 数据库', value: f.cache_select, inputmode: 'numeric', span: 'c3', help: '取值 0-15'}) +
                    '</form>' +
                '</div>' +
            '</div>' +

            '<div id="db-result"></div>' +
            '<div class="actions">' +
                '<button type="button" class="btn btn-ghost" id="back"><span class="mi material-icons-outlined">arrow_back</span><span>上一步</span></button>' +
                '<span class="spacer"></span>' +
                '<button type="button" class="btn btn-ghost" id="test"><span class="mi material-icons-outlined">cable</span><span>测试连接</span></button>' +
                '<button type="button" class="btn btn-primary" id="next"><span>下一步</span><span class="mi material-icons-outlined">arrow_forward</span></button>' +
            '</div>';

        swap(html, function (view) {
            rememberHelp(view);
            bindForm(view, DB_NAMES.concat(redisOn ? REDIS_NAMES : []), function (n) {
                /* 改了任何连接参数，上次的测试结果就不作数了 */
                if (state.dbResult && dbFingerprint() !== state.dbTestedFor) {
                    state.dbResult = null; state.overwriteOk = false;
                    renderDbResult(view, {stale: true});
                }
            });

            /* 缓存驱动切换：redis 时展开连接参数，且把 redis 字段纳入校验范围 */
            view.querySelectorAll('input[name="cache"]').forEach(function (radio) {
                radio.addEventListener('change', function () {
                    state.form.cache = radio.value;
                    persist();
                    var show = radio.value === 'redis';
                    view.querySelector('#redis-form').hidden = !show;
                    if (show) bindForm(view, REDIS_NAMES);
                    else REDIS_NAMES.forEach(function (n) { clearInvalid(view, n); });
                });
            });

            if (state.dbResult && dbFingerprint() === state.dbTestedFor) renderDbResult(view, state.dbResult);

            view.querySelector('#back').addEventListener('click', function () { setStep(0); });
            view.querySelector('#test').addEventListener('click', function () { testDb(view, false); });
            view.querySelector('#next').addEventListener('click', function () {
                var r = state.dbResult;
                if (state.form.cache === 'redis' && !validateAll(view, REDIS_NAMES)) return;
                if (r && r.ok && dbFingerprint() === state.dbTestedFor) {
                    if (r.tables && r.tables.prefixed > 0 && !state.overwriteOk) {
                        var box = view.querySelector('#overwrite');
                        if (box) { box.classList.remove('shake'); void box.offsetWidth; box.classList.add('shake'); box.querySelector('input').focus(); }
                        return;
                    }
                    setStep(2);
                    return;
                }
                testDb(view, true);
            });
        });
    }

    function testDb(view, advance) {
        var names = DB_NAMES.concat(state.form.cache === 'redis' ? REDIS_NAMES : []);
        if (!validateAll(view, names)) return;
        var testBtn = view.querySelector('#test'), nextBtn = view.querySelector('#next');
        testBtn.classList.add('loading'); testBtn.innerHTML = '<span class="spin"></span><span>正在连接…</span>';
        nextBtn.disabled = true;
        var fp = dbFingerprint();
        var f = state.form;
        var data = {
            action: 'testDb',
            hostname: f.hostname, hostport: f.hostport, database: f.database,
            db_username: f.db_username, db_password: f.db_password, prefix: f.prefix
        };
        post(data).then(function (res) {
            if (!res || res.code !== 1 || !res.data) throw new Error((res && res.msg) || '服务器返回了意外的响应');
            state.dbResult = res.data; state.dbTestedFor = fp; state.overwriteOk = false;
            renderDbResult(view, res.data);
            if (res.data.ok && advance && fp === dbFingerprint() && !(res.data.tables && res.data.tables.prefixed > 0)) {
                setTimeout(function () { setStep(2); }, 350);
            }
        }).catch(function (err) {
            renderDbResult(view, {ok: false, reason: 'other', message: err && err.message});
        }).then(function () {
            testBtn.classList.remove('loading'); testBtn.innerHTML = '<span class="mi material-icons-outlined">cable</span><span>测试连接</span>';
            nextBtn.disabled = false;
        });
    }

    /* 测试连接结果横幅：成功/需覆盖/库名不存在/凭据错误/连不上，各自给出针对性的下一步 */
    function renderDbResult(view, r) {
        var box = view.querySelector('#db-result');
        if (!box) return;
        var f = state.form;
        var srv = r.server || {};
        var html = '';
        if (r.stale) {
            html = banner('info', 'info', '连接信息已修改，继续前会重新测试', '');
        } else if (r.ok) {
            var over = r.tables && r.tables.prefixed > 0;
            if (over) {
                html = banner('warn', 'warning_amber', '该前缀下已有 ' + r.tables.prefixed + ' 张数据表', '安装会清空并重建这些表，其中的数据将全部丢失。如果这是上一次没完成的安装，直接覆盖即可；否则请换一个前缀或数据库。' +
                    '<label class="check" id="overwrite"><input type="checkbox"' + (state.overwriteOk ? ' checked' : '') + '><span>我已了解，覆盖这些表</span></label>');
            } else {
                var desc = r.tables && r.tables.total > 0
                    ? 'MySQL ' + esc(srv.version) + ' · 数据库里已有 ' + r.tables.total + ' 张其它前缀的表，不受影响'
                    : 'MySQL ' + esc(srv.version) + ' · 数据库为空，可以直接安装';
                html = banner('ok', 'check_circle', '连接成功', desc);
            }
        } else {
            switch (r.reason) {
                case 'connect': html = banner('bad', 'wifi_off', '无法连接到 ' + esc(f.hostname) + ':' + esc(f.hostport), '请确认地址和端口正确、MySQL 正在运行、防火墙已放行。') + detail(r.message); break;
                case 'auth': html = banner('bad', 'lock', '用户名或密码不正确', 'MySQL 拒绝了这组凭据。注意大小写，并确认该用户允许从当前主机连接。') + detail(r.message); break;
                case 'unknown_db': html = banner('bad', 'help_outline', '数据库「' + esc(f.database) + '」不存在', '连接正常，但服务器上没有这个数据库，请先在面板中创建。') + detail(r.message); break;
                case 'invalid': html = banner('bad', 'error_outline', '参数不合法，请检查各项填写', ''); if (r.fields) Object.keys(r.fields).forEach(function (n) { setInvalid(view, n, r.fields[n]); }); break;
                default: html = banner('bad', 'error_outline', '连接失败', '') + detail(r.message);
            }
        }
        box.innerHTML = html ? '<div class="view" style="margin-top:18px">' + html + '</div>' : '';
        var ov = box.querySelector('#overwrite input');
        if (ov) ov.addEventListener('change', function () { state.overwriteOk = ov.checked; });
    }
    function detail(msg) {
        return msg ? '<div class="detail">服务器返回：' + esc(msg) + '</div>' : '';
    }

    /* ================================================================
       第 3 步：管理员（后台地址 + 管理员账号）
       ================================================================ */
    function renderAdmin() {
        var f = state.form;
        var html = '' +
            '<span class="eyebrow">第 3 步 · 管理员</span>' +
            '<h1>设置后台与管理员账号</h1>' +
            '<p class="lead">后台地址是登录入口的一部分，为了安全不建议使用 admin。管理员账号之后可以在后台修改。</p>' +
            '<form class="form" id="admin-form" autocomplete="off" novalidate>' +
                field({name: 'admin_url', label: '后台地址', value: f.admin_url, help: '只能包含小写字母或数字，长度 2-32；默认 admin 使用 adminapi，自定义目录使用同名 API 地址',
                    extra: '<div class="help">后台登录地址：<b id="admin-name">' + esc(BOOT.host) + esc(f.admin_url) + '/</b></div>'}) +
                field({name: 'username', label: '管理员账号', value: f.username, span: 'c3', help: '至少 4 位'}) +
                field({name: 'password', label: '管理员密码', value: f.password, password: true, span: 'c3', autocomplete: 'new-password', help: '至少 5 位，建议混合字母、数字和符号',
                    extra: '<div class="meter" id="meter" data-level="0"><i></i><i></i><i></i><i></i></div><div class="meter-txt"><span id="meter-txt"></span><span class="caps hidden" id="caps"><span class="mi material-icons-outlined">keyboard_capslock</span>大写锁定已开启</span></div>'}) +
                field({name: 're_password', label: '确认密码', value: f.re_password, password: true, autocomplete: 'new-password'}) +
            '</form>' +
            '<div class="actions">' +
                '<button type="button" class="btn btn-ghost" id="back"><span class="mi material-icons-outlined">arrow_back</span><span>上一步</span></button>' +
                '<span class="spacer"></span>' +
                '<button type="button" class="btn btn-primary" id="install"><span class="mi material-icons-outlined">rocket_launch</span><span>开始安装</span></button>' +
            '</div>';

        swap(html, function (view) {
            rememberHelp(view);
            var names = ['admin_url', 'username', 'password', 're_password'];
            bindForm(view, names, function (n) {
                if (n === 'admin_url') { var el = view.querySelector('#admin-name'); if (el) el.textContent = BOOT.host + state.form.admin_url + '/'; }
                if (n === 'password') { meter(view); if (state.form.re_password) validateField(view, 're_password'); }
                if (n === 're_password') validateField(view, 're_password');
            });
            meter(view);
            view.querySelectorAll('input[type="password"]').forEach(function (i) {
                i.addEventListener('keyup', function (e) {
                    var on = e.getModifierState && e.getModifierState('CapsLock');
                    var caps = view.querySelector('#caps');
                    if (caps) caps.classList.toggle('hidden', !on);
                });
            });
            view.querySelector('#back').addEventListener('click', function () { setStep(1); });
            view.querySelector('#install').addEventListener('click', function () {
                if (!validateAll(view, names)) return;
                install();
            });
        });
    }
    /* 密码强度：长度 + 字符种类，四档显示 */
    function strength(p) {
        if (!p) return 0;
        var s = 0;
        if (p.length >= 5) s++;
        if (p.length >= 10) s++;
        if (/[a-z]/.test(p) && /[A-Z]/.test(p)) s++;
        if (/\d/.test(p)) s++;
        if (/[^A-Za-z0-9]/.test(p)) s++;
        return Math.max(1, Math.min(4, Math.round(s * 4 / 5)));
    }
    function meter(view) {
        var p = state.form.password;
        var lv = strength(p);
        var el = view.querySelector('#meter');
        if (!el) return;
        el.setAttribute('data-level', String(p ? lv : 0));
        view.querySelector('#meter-txt').textContent = p ? ['弱', '一般', '良好', '很强'][lv - 1] : '';
    }

    /* ================================================================
       安装
       ================================================================ */
    function install() {
        var html = '<div class="installing">' +
            '<h1 style="margin:0 0 6px">正在安装</h1>' +
            '<p class="lead" style="margin-bottom:0">大约需要几秒钟，请不要关闭本页。</p>' +
            '<div class="stage-lines"><ul>' + INSTALL_LINES.map(function (k, i) {
                return '<li data-i="' + i + '"><span class="mi material-icons-outlined">radio_button_unchecked</span><span>' + esc(k) + '</span></li>';
            }).join('') + '</ul></div>' +
            '</div>';
        swap(html, function (view) {
            /* 服务端是一次调用做完全部工作，这里按它实际的执行顺序逐行点亮，不编百分比 */
            var i = 0, items = view.querySelectorAll('.stage-lines li');
            var tick = function () {
                if (i > 0) { items[i - 1].classList.remove('on'); items[i - 1].classList.add('did'); items[i - 1].querySelector('.mi').textContent = 'check_circle'; }
                if (i < items.length) { items[i].classList.add('on'); items[i].querySelector('.mi').textContent = 'radio_button_checked'; i++; }
            };
            tick();
            var timer = setInterval(function () { if (i < items.length - 1) tick(); }, 900);
            var f = state.form;
            var started = Date.now();
            post({
                action: 'install',
                hostname: f.hostname, hostport: f.hostport, database: f.database,
                db_username: f.db_username, db_password: f.db_password, prefix: f.prefix,
                cache: f.cache, cache_host: f.cache_host, cache_port: f.cache_port,
                cache_password: f.cache_password, cache_select: f.cache_select,
                admin_url: f.admin_url, username: f.username, password: f.password,
                cover: state.overwriteOk ? '1' : '0'
            })
            .then(function (res) {
                clearInterval(timer);
                if (res && res.code === 1) {
                    while (i < items.length) tick();
                    tick();
                    state.installUrl = res.url;
                    try { sessionStorage.removeItem('zz-install-state'); } catch (e) {}
                    setTimeout(function () { setStep(3); }, Math.max(0, 900 - (Date.now() - started)));
                } else {
                    clearInterval(timer);
                    state.installError = (res && res.msg) || '服务器返回了意外的响应';
                    renderInstallError();
                }
            })
            .catch(function (err) {
                clearInterval(timer);
                state.installError = (err && err.message) || '网络错误，请稍后重试';
                renderInstallError();
            });
        });
    }
    function renderInstallError() {
        var html = '<span class="eyebrow">第 3 步 · 管理员</span>' +
            '<h1>安装没有完成</h1>' +
            '<p class="lead">服务器返回了以下信息，修正后可以重试：</p>' +
            banner('bad', 'error_outline', esc(state.installError), '') +
            '<div class="actions"><span class="spacer"></span><button type="button" class="btn btn-primary" id="retry"><span class="mi material-icons-outlined">arrow_back</span><span>返回修改</span></button></div>';
        swap(html, function (view) {
            view.querySelector('#retry').addEventListener('click', function () { setStep(2); });
        });
    }

    /* ================================================================
       第 4 步：完成
       ================================================================ */
    function renderDone() {
        var adminUrl = state.installUrl || (BOOT.host + state.form.admin_url + '/');
        var html = '' +
            '<span class="eyebrow">全部完成</span>' +
            '<h1>安装成功</h1>' +
            '<p class="lead">ZzAdmin 已经准备就绪，用刚设置的管理员账号登录后台开始配置吧。</p>' +
            '<div class="card"><dl class="kv">' +
                '<dt>后台地址</dt><dd><code>' + esc(adminUrl) + '</code> <button type="button" class="tail" data-copy="' + esc(adminUrl) + '" title="复制" style="position:static;vertical-align:middle"><span class="mi material-icons-outlined">content_copy</span></button></dd>' +
                '<dt>管理员账号</dt><dd>' + esc(state.form.username) + '</dd>' +
            '</dl></div>' +
            '<p class="help" style="margin:14px 0 0">安装锁已生成。如需重新安装，删除 <code>install/install.lock</code> 后刷新本页。</p>' +
            '<div class="actions">' +
                '<span class="spacer"></span>' +
                '<a class="btn btn-primary" href="' + esc(adminUrl) + '" id="go-admin"><span class="mi material-icons-outlined">admin_panel_settings</span><span>进入后台</span></a>' +
            '</div>';
        swap(html, function (view) {
            bindCopy(view);
            view.querySelector('#go-admin').focus({preventScroll: true});
        });
    }

    /* ================================================================
       启动
       ================================================================ */
    lastIssues = envIssues(env);
    setStep(state.step);
})();
</script>
</body>

</html>
