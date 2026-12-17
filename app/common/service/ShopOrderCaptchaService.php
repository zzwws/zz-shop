<?php

namespace app\common\service;

use think\captcha\Captcha;
use think\Config;
use think\facade\Cache;
use think\Session;

/** 下单图形验证码与后台登录完全隔离，不为商城 API 启动会话。 */
class ShopOrderCaptchaService
{
    public const REQUIRED = 428;
    public const DISABLED = 410;
    private const TTL = 300;
    private const PREFIX = 'zz_shop_order_captcha:';

    /** 管理员关闭时不签发、不校验；缺少配置时默认关闭，兼容旧库。 */
    public static function enabled(): bool
    {
        return (string)get_setting('shop_order_captcha') === '1';
    }

    /** 签发短时挑战，只返回图片和随机标识；缓存仅保存验证码散列和签发对象。 */
    public static function issue(?array $user): array
    {
        $binding = self::binding($user);
        $rateKey = self::PREFIX . 'issue:' . hash('sha256', get_real_ip(true));
        $count = (int)Cache::get($rateKey, 0);
        if ($count >= 30) {
            throw new \DomainException('验证码刷新过于频繁，请稍后再试');
        }
        // 缓存驱动一致的轻量节流：连续刷新达到上限后，静置一分钟即可重试。
        if (!Cache::set($rateKey, $count + 1, 60)) {
            throw new \RuntimeException('无法写入下单验证码节流缓存');
        }

        $config = new Config();
        $config->set(['api' => true, 'length' => 5, 'fontSize' => 22, 'imageW' => 176, 'imageH' => 54], 'captcha');
        // 库内部依赖 Session 存储散列；用独立实例，仅在当前请求内读取，既不保存会话也不发 Cookie。
        $session = new Session(app());
        $image = (new Captcha($config, $session))->create();
        $hash = $session->get('captcha.key');
        $token = bin2hex(random_bytes(16));
        if (!$hash || !Cache::set(self::PREFIX . $token, ['hash' => $hash, 'binding' => $binding], self::TTL)) {
            throw new \RuntimeException('无法保存下单验证码');
        }
        return ['token' => $token, 'image' => $image['img']];
    }

    /** 已签发挑战只允许提交一次；必须成功删除缓存后才接受校验结果，防并发重复使用。 */
    public static function assertValid(array $input, ?array $user): void
    {
        $token = $input['captcha_token'] ?? null;
        $code = $input['captcha'] ?? null;
        if (!is_string($token) || !preg_match('/\A[0-9a-f]{32}\z/', $token) || !is_string($code) || trim($code) === '') {
            throw new \DomainException('请输入图形验证码', self::REQUIRED);
        }
        $key = self::PREFIX . $token;
        $challenge = Cache::get($key);
        if (!is_array($challenge) || $challenge['binding'] !== self::binding($user)
            || !Cache::delete($key) || strlen(trim($code)) !== 5
            || !password_verify(strtolower(trim($code)), $challenge['hash'])) {
            throw new \DomainException('图形验证码错误或已过期，请重新输入', self::REQUIRED);
        }
    }

    /** 避免游客和会员之间、不同来源之间共用挑战。 */
    private static function binding(?array $user): string
    {
        return hash('sha256', (int)($user['id'] ?? 0) . ':' . get_real_ip(true));
    }
}
