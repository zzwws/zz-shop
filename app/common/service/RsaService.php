<?php

namespace app\common\service;

use OpenSSLAsymmetricKey;

/**
 * RSA加解密服务：登录等敏感凭据的前端加密传输支撑
 *
 * 为什么用RSA而非固定密钥的AES：公钥随登录页公开下发不惧泄露，攻击者拿到前端完整代码也
 * 解不开链路上捕获的密文（私钥仅服务端持有）；密钥对首次使用时自动生成并落盘后固定使用
 * （不自动轮换）——浏览器可能缓存着带旧公钥的登录页，自动轮换会让未刷新页面的用户提交的
 * 密文解不开；确需轮换时人工删除密钥文件即可，页面重开自动重建。
 *
 * 密文负载格式：base64(RSA公钥加密(JSON{"d":字段明文,"t":加密时刻时间戳（秒）}))，
 * t由后端校验时效——链路上捕获的历史密文超过宽限窗口即失效，防止密文重放登录。
 *
 * 密钥生成兜底：Windows等未设置OPENSSL_CONF环境变量的进程里openssl_pkey_new必然失败
 * （openssl扩展在进程初始化时固化了配置路径，运行中putenv无效），此时以proc_open注入
 * 正确环境拉起 php think rsa:gen 子进程生成（子进程初始化时读到变量即可成功）。
 *
 * 安全迁移：密钥文件历史上以 config/rsa/rsa_*.pem 提交过仓库，视为已泄露；现存放于
 * config/security/rsa_login_private.pem 与 rsa_login_public.pem（不再读取旧路径），文件缺失时
 * 首次访问自动生成新密钥对——已提交过的旧公钥加密的登录页密文将解密失败，用户重新打开
 * 登录页（拿到新公钥）即可正常登录，无需人工干预。
 */
class RsaService
{
    /** 密钥位数：2048位单块上限245字节，足够容纳用户名/密码及JSON负载，无需分块加密 */
    private const KEY_BITS = 2048;

    /** 密钥相对项目根目录的路径（config/security，与JWT密钥同目录；历史提交过的config/rsa/rsa_*.pem视为已泄露，不再读取） */
    private const KEY_DIR_RELATIVE = 'config' . DIRECTORY_SEPARATOR . 'security';

    /** 私钥文件名（登录传输加密专用，与店铺等其他用途隔离命名） */
    private const PRIVATE_FILE = 'rsa_login_private.pem';

    /** 公钥文件名（登录页公开下发，与私钥成对） */
    private const PUBLIC_FILE = 'rsa_login_public.pem';

    /** openssl配置文件名（Windows下keygen必需，随密钥目录一起迁移） */
    private const OPENSSL_CONF_FILE = 'openssl.cnf';

    /** 负载时间戳允许的最大偏移（秒）：窗口过小会误杀时钟偏慢的客户端，过大则重放窗口变长 */
    private const MAX_DRIFT = 300;

    /** 子进程生成密钥的读取超时（秒）：keygen通常1-3秒，超时视为子进程异常挂起需强杀 */
    private const SUBPROCESS_TIMEOUT = 30;

    /**
     * 获取RSA公钥PEM（随登录页下发给前端加密用）
     * @return string PEM格式公钥；密钥不可用时返回空串（前端据此拦截提交，后端拒收明文）
     */
    public static function publicKey(): string
    {
        return self::readKey(self::PUBLIC_FILE);
    }

    /**
     * 解密前端提交的密文负载，还原字段明文
     * @param string $payload 前端提交的base64密文
     * @return string|null 解密出的字段明文；密文非法、过期或密钥不可用时返回null，调用方统一按校验失败处理
     */
    public static function decrypt(string $payload): ?string
    {
        $privateKey = self::readKey(self::PRIVATE_FILE);
        // 严格模式base64解码：混入非法字符直接判失败，不给变形密文试探空间
        $cipher = base64_decode(trim($payload), true);
        if ($privateKey === '' || $cipher === false || $cipher === '') {
            return null;
        }
        // 密文超长时openssl返回false，同样落入null失败分支，无需单独分支处理
        if (!openssl_private_decrypt($cipher, $decrypted, $privateKey, OPENSSL_PKCS1_PADDING)) {
            return null;
        }
        $data = json_decode($decrypted, true);
        // d必须为字符串：前端JSON.stringify的字段值恒为字符串，非字符串负载一律视为伪造
        if (!is_array($data) || !isset($data['d']) || !is_string($data['d']) || !isset($data['t']) || !is_numeric($data['t'])) {
            return null;
        }
        if (abs(time() - (int)$data['t']) > self::MAX_DRIFT) {
            return null;
        }
        return $data['d'];
    }

    /**
     * 生成RSA密钥参数选项（位数与类型收敛于此，命令行生成入口复用避免双处维护）
     * @return array openssl_pkey_new的选项数组
     */
    public static function keyOptions(): array
    {
        return ['private_key_bits' => self::KEY_BITS, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    }

    /**
     * 将已生成的密钥资源导出并原子写入密钥目录（命令行入口与自动生成交错复用，写盘逻辑单一来源）
     * @param OpenSSLAsymmetricKey $key openssl_pkey_new返回的密钥资源
     * @param string|null $dir 密钥目录绝对路径，缺省时按默认规则解析
     * @return bool 导出与落盘是否成功
     */
    public static function saveKeyPair(OpenSSLAsymmetricKey $key, ?string $dir = null): bool
    {
        $dir = $dir ?? self::keyDir();
        if ($dir === '' || !openssl_pkey_export($key, $privatePem)) {
            return false;
        }
        $publicPem = (string)(openssl_pkey_get_details($key)['key'] ?? '');
        if ($publicPem === '') {
            return false;
        }
        // LOCK_EX原子写替代手工加锁：并发首次访问各自原子写完后以盘上最终值为准（后写者胜出），
        // 而密钥读取方每次都从盘上现读现用，保证解密用的私钥与页面下发的公钥同源
        $privatePath = $dir . DIRECTORY_SEPARATOR . self::PRIVATE_FILE;
        if (@file_put_contents($privatePath, $privatePem, LOCK_EX) === false) {
            return false;
        }
        // 私钥收紧到仅属主可读（Windows FAT等不支持chmod时忽略失败，目录本身不在web根内仍有目录级保护）
        @chmod($privatePath, 0600);
        return @file_put_contents($dir . DIRECTORY_SEPARATOR . self::PUBLIC_FILE, $publicPem, LOCK_EX) !== false;
    }

    /**
     * 读取密钥文件（不存在时触发生成）
     * @param string $filename 密钥文件名（rsa_login_private.pem / rsa_login_public.pem）
     * @return string PEM内容；文件缺失、损坏或生成失败时返回空串
     */
    private static function readKey(string $filename): string
    {
        $dir = self::keyDir();
        if ($dir === '') {
            return '';
        }
        if (!is_file($dir . DIRECTORY_SEPARATOR . $filename) && !self::generate($dir)) {
            return '';
        }
        return self::readPem($dir, $filename);
    }

    /**
     * 读取单个PEM文件内容
     * @param string $dir 密钥目录绝对路径
     * @param string $filename 密钥文件名
     * @return string PEM内容；文件缺失或损坏时返回空串（纯读盘，不会触发再生成）
     */
    private static function readPem(string $dir, string $filename): string
    {
        // 校验PEM头而非仅判非空：写盘中断产生的半截文件按不可用处理，下次访问触发重新生成
        $content = (string)@file_get_contents($dir . DIRECTORY_SEPARATOR . $filename);
        return str_contains($content, '-----BEGIN') ? $content : '';
    }

    /**
     * 生成RSA密钥对并写入密钥目录（进程内直接生成，失败走子进程兜底）
     * @param string $dir 密钥目录绝对路径
     * @return bool 密钥对是否已落盘可用
     */
    private static function generate(string $dir): bool
    {
        $key = openssl_pkey_new(self::keyOptions());
        if ($key === false) {
            return self::generateViaSubprocess($dir);
        }
        return self::saveKeyPair($key, $dir);
    }

    /**
     * 子进程兜底生成：以proc_open注入OPENSSL_CONF环境拉起 php think rsa:gen 完成生成
     * @param string $dir 密钥目录绝对路径（openssl.cnf所在目录，环境变量指向它）
     * @return bool 子进程执行后密钥对是否已落盘可用
     */
    private static function generateViaSubprocess(string $dir): bool
    {
        $thinkFile = root_path() . 'think';
        // proc_open被禁用（常见于虚拟主机disable_functions）时无法兜底，返回失败走拒收分支
        if (!function_exists('proc_open') || !is_file($thinkFile)) {
            return false;
        }
        // 子进程环境继承当前进程并注入OPENSSL_CONF：openssl扩展在子进程初始化时读取该变量，
        // 配置就位后keygen即可成功；cwd设为项目根保证think入口的autoload相对路径可用
        $env = array_merge((array)getenv(), ['OPENSSL_CONF' => $dir . DIRECTORY_SEPARATOR . self::OPENSSL_CONF_FILE]);
        $process = proc_open(
            [self::cliBinary(), $thinkFile, 'rsa:gen'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            root_path(),
            $env
        );
        if (!is_resource($process)) {
            return false;
        }
        stream_set_timeout($pipes[1], self::SUBPROCESS_TIMEOUT);
        stream_get_contents($pipes[1]);
        $timedOut = stream_get_meta_data($pipes[1])['timed_out'];
        fclose($pipes[1]);
        // 排空stderr防管道缓冲区满阻塞子进程（内容仅作排空，不解析）
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        // 读管道超时说明子进程异常挂起，强杀后再回收，proc_close才不会无限等待
        if ($timedOut) {
            proc_terminate($process);
        }
        proc_close($process);
        // 以盘上最终产物为准判定成功（子进程写盘后此处现读校验），不依赖子进程输出格式
        return self::readPem($dir, self::PRIVATE_FILE) !== '' && self::readPem($dir, self::PUBLIC_FILE) !== '';
    }

    /**
     * 探测具备命令行执行语义的PHP解释器路径
     *
     * 为什么不能直接用PHP_BINARY：CLI场景下它就是php.exe自身；但web场景（nginx+php-cgi
     * 等FastCGI部署）下它指向php-cgi/php-fpm，这些SAPI不按命令行语义执行脚本（实测
     * php-cgi跑think命令直接500），导致密钥自动生成在Windows部署环境静默失败，登录页
     * 公钥为空。Windows各PHP发行版php.exe与php-cgi.exe标准布局同目录共存，按此布局
     * 借同目录php.exe兜底；Linux下openssl_pkey_new依赖系统默认openssl.cnf即可成功，
     * 子进程兜底几乎不会触发，不再额外探测PATH。
     * @return string 可用于proc_open执行命令行脚本的解释器绝对路径
     */
    private static function cliBinary(): string
    {
        // CLI家族SAPI（cli / cli-server）下PHP_BINARY本身就是命令行解释器，直接可用
        if (str_starts_with(PHP_SAPI, 'cli')) {
            return PHP_BINARY;
        }
        // web场景下按Windows标准布局借php-cgi.exe同目录的php.exe
        if (DIRECTORY_SEPARATOR === '\\' && str_ends_with(PHP_BINARY, 'php-cgi.exe')) {
            $cli = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php.exe';
            if (is_file($cli)) {
                return $cli;
            }
        }
        // 布局不符时原样返回交由proc_open失败分支兜底（子进程跑不起来等同生成失败，调用方拒收密文）
        return PHP_BINARY;
    }

    /**
     * 密钥存放目录（config/security，与JWT签名密钥同目录；不在public web根目录内，不可经URL直接访问）
     * 历史路径config/rsa已随仓库泄露事件废弃，旧文件仅在部署清理时由安装器/运维移除，代码不再读取
     * @return string 目录绝对路径；目录缺失且创建失败时返回空串
     */
    private static function keyDir(): string
    {
        $root = rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::KEY_DIR_RELATIVE;
        // 目录不存在时先创建（全新部署场景）：否则密钥文件写盘会静默失败，登录加密整体不可用；
        // 目录权限收紧到仅属主可访问（0700），目录内是登录传输加密的RSA私钥
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            return '';
        }
        @chmod($root, 0700);
        return $root;
    }
}
