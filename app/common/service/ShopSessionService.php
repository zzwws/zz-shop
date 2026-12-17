<?php

namespace app\common\service;

use app\common\model\ShopUser;
use think\facade\Db;

/** 会员会话以数据库为权威；Cookie 仅含随机凭据，数据库保存不可逆摘要。 */
class ShopSessionService
{
    private const IDLE_SECONDS = 604800;
    private const ABSOLUTE_SECONDS = 2592000;
    private const UPDATE_INTERVAL = 300;
    private const COOKIE = 'zz_web_token';

    /**
     * 持有会员行锁复核凭据；动态码消费、旧会话撤销、新会话签发必须一起提交。
     * @return string 本次签发的会话令牌（Cookie 由本方法写入；CLI/测试可直接取返回值）
     */
    public static function issue(int $userId, string $password, string $totpCode = ''): string
    {
        if (headers_sent()) throw new \RuntimeException('无法写入登录 Cookie');
        $token = bin2hex(random_bytes(32));
        $now = time();
        $verification = Db::transaction(function () use ($userId, $password, $totpCode, $token, $now) {
            $user = ShopUser::field('id,password,status')->where('id', $userId)->lock(true)->find();
            if (!$user || (int)$user['status'] !== 1 || !password_verify($password, (string)$user['password'])) {
                throw new \DomainException('账号状态或密码已变更，请重新登录');
            }
            $verification = ShopTotpService::checkLocked($userId, $totpCode);
            if ($verification !== 0) return $verification;
            // 先吊销当前活跃会话再签发：吊销条件 revoked_at=0 不能命中新会话。
            Db::name('shop_user_session')->where('user_id', $userId)->where('revoked_at', 0)->update(['revoked_at' => $now]);
            Db::name('shop_user_session')->insert([
                'user_id' => $userId, 'token_hash' => hash('sha256', $token),
                'user_agent' => mb_substr((string)request()->header('user-agent', ''), 0, 255),
                'ip' => mb_substr((string)get_real_ip(true), 0, 64),
                'created_at' => $now, 'last_seen_at' => $now,
                'idle_expires_at' => $now + self::IDLE_SECONDS,
                'absolute_expires_at' => $now + self::ABSOLUTE_SECONDS, 'revoked_at' => 0,
            ]);
            ShopUser::where('id', $userId)->update(['login_time' => $now, 'login_ip' => get_real_ip(true)]);
            // 限定保留最近的失效记录，避免单点账号每次登录持续堆积。
            $oldIds = Db::name('shop_user_session')->where('user_id', $userId)->where('revoked_at', '>', 0)
                ->order('id', 'desc')->limit(100, 1000)->column('id');
            if ($oldIds) Db::name('shop_user_session')->where('user_id', $userId)->where('id', 'in', $oldIds)->delete();
            return 0;
        });
        // 先提交验证失败计数，再报告错误；失败时保留原有设备会话。
        ShopTotpService::reject($verification);
        self::setCookie($token, $now + self::ABSOLUTE_SECONDS);
        return $token;
    }

    /** 校验服务端会话且只节流更新活动时间；被吊销的会话不能被续期复活。 */
    public static function authenticate(): ?int
    {
        $token = (string)request()->cookie(self::COOKIE, '');
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) return null;
        $now = time();
        $row = Db::name('shop_user_session')->field('id,user_id,last_seen_at,absolute_expires_at')
            ->where('token_hash', hash('sha256', $token))->where('revoked_at', 0)
            ->where('idle_expires_at', '>', $now)->where('absolute_expires_at', '>', $now)->find();
        if (!$row) return null;
        if ((int)$row['last_seen_at'] < $now - self::UPDATE_INTERVAL) {
            $updated = Db::name('shop_user_session')->where('id', $row['id'])->where('revoked_at', 0)
                ->where('idle_expires_at', '>', $now)->where('absolute_expires_at', '>', $now)
                ->where('last_seen_at', '<', $now - self::UPDATE_INTERVAL)
                ->update(['last_seen_at' => $now, 'idle_expires_at' => min($now + self::IDLE_SECONDS, (int)$row['absolute_expires_at'])]);
            // 零行既可能是另一个请求已续期，也可能是会话此时已被撤销；复核后才放行。
            if (!$updated && !Db::name('shop_user_session')->where('id', $row['id'])->where('revoked_at', 0)
                ->where('idle_expires_at', '>', time())->where('absolute_expires_at', '>', time())->value('id')) {
                return null;
            }
        }
        request()->shopSessionId = (int)$row['id'];
        return (int)$row['user_id'];
    }

    /** 在敏感写操作的会员行锁内复核中间件认证的会话，防止已撤销设备继续提交。 */
    public static function requireActiveLocked(int $userId): int
    {
        $sessionId = (int)(request()->shopSessionId ?? 0);
        $session = $sessionId > 0 ? Db::name('shop_user_session')->field('revoked_at,idle_expires_at,absolute_expires_at')
            ->where('id', $sessionId)->where('user_id', $userId)->lock(true)->find() : null;
        $now = time();
        if (!$session || (int)$session['revoked_at'] !== 0 || (int)$session['idle_expires_at'] <= $now || (int)$session['absolute_expires_at'] <= $now) {
            throw new \DomainException('登录状态已失效，请重新登录', 401);
        }
        return $sessionId;
    }

    /** 只列当前会员有效会话，设备信息仅用于展示而非认证依据。 */
    public static function activeSessions(int $userId, int $currentId): array
    {
        $now = time();
        $rows = Db::name('shop_user_session')->field('id,user_agent,ip,created_at,last_seen_at,idle_expires_at')
            ->where('user_id', $userId)->where('revoked_at', 0)->where('idle_expires_at', '>', $now)
            ->where('absolute_expires_at', '>', $now)->order('last_seen_at', 'desc')->limit(50)->select()->toArray();
        foreach ($rows as &$row) {
            $row['current'] = (int)$row['id'] === $currentId;
            foreach (['created_at', 'last_seen_at', 'idle_expires_at'] as $key) $row[$key] = date('Y-m-d H:i:s', (int)$row[$key]);
        }
        unset($row);
        return $rows;
    }

    /** 吊销自己的指定会话，无法通过修改 ID 操作其他会员的设备。 */
    public static function revoke(int $userId, int $sessionId): bool
    {
        if ($sessionId <= 0) return false;
        return Db::name('shop_user_session')->where('user_id', $userId)->where('id', $sessionId)
            ->where('revoked_at', 0)->update(['revoked_at' => time()]) > 0;
    }

    /** 吊销该会员全部会话；调用方应在修改密码或状态的同一事务内持有会员行锁。 */
    public static function revokeAll(int $userId): void
    {
        Db::name('shop_user_session')->where('user_id', $userId)->where('revoked_at', 0)->update(['revoked_at' => time()]);
    }

    /** 清除本浏览器的会话凭据。 */
    public static function clearCookie(): void
    {
        self::setCookie('', time() - 3600);
    }

    /** 只信任直连 TLS 或已配置可信代理转发的 HTTPS 状态。 */
    public static function isSecureTransport(): bool
    {
        $https = strtolower((string)request()->server('HTTPS', ''));
        if (in_array($https, ['on', '1'], true) || request()->server('REQUEST_SCHEME') === 'https') return true;
        return request()->header('x-forwarded-proto') === 'https' && CdnService::isTrustedProxy((string)request()->server('REMOTE_ADDR', ''));
    }

    /** 使用同源 HttpOnly Cookie，生产环境必须部署 HTTPS。 */
    private static function setCookie(string $value, int $expires): void
    {
        if (headers_sent()) throw new \RuntimeException('无法写入登录 Cookie');
        if (!setcookie(self::COOKIE, $value, ['expires' => $expires, 'path' => '/', 'httponly' => true,
            'samesite' => 'Lax', 'secure' => self::isSecureTransport()])) {
            throw new \RuntimeException('无法写入登录 Cookie');
        }
    }
}
