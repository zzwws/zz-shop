<?php

namespace app\common\service;

use OTPHP\InternalClock;
use OTPHP\TOTP;
use think\db\exception\PDOException;
use think\facade\Db;

/**
 * 会员动态口令：所有验证共用会员行锁和计数，避免跨操作重放。
 * TODO 丢失验证器的安全恢复流程（恢复码或人工申诉）尚未设计；当前会员丢失
 * 验证器后无法自行解绑，需联系站长核验身份后由后台处理，找回密码不解绑。
 */
class ShopTotpService
{
    public const CODE_REQUIRED = 4601;
    public const CODE_INVALID = 4602;
    private const MARKER = 'shop_totp_schema_ready';
    private const LIMIT = 5;
    private const LOCK_SECONDS = 300;
    private const PENDING_SECONDS = 600;

    /** 创建待绑定密钥；返回内容仅可经 HTTPS 返回本人，不得记录日志。 */
    public static function begin(int $userId, string $password): array
    {
        self::requireEnrollment();
        self::assertNoTransaction();
        $result = Db::transaction(function () use ($userId, $password) {
            $user = self::lockSessionUser($userId);
            $row = self::readRow($userId);
            $now = time();
            if ($row && $row['secret_cipher'] !== '') return ['error' => '已绑定验证器'];
            if (self::locked($row, $now)) return ['error' => '操作过于频繁，请稍后再试'];
            if (!password_verify($password, (string)$user['password'])) {
                self::failure($userId, $row, $now);
                return ['error' => '当前登录密码错误'];
            }
            $otp = TOTP::generate(new InternalClock());
            $cipher = self::encrypt($otp->getSecret(), $userId);
            // 重新生成待绑定密钥不能清除失败计数，否则可绕过验证码限速。
            $values = ['pending_cipher' => $cipher, 'pending_session_id' => $user['session_id'], 'pending_until' => $now + self::PENDING_SECONDS, 'update_time' => $now];
            if ($row) Db::name('shop_user_totp')->where('user_id', $userId)->update($values);
            else Db::name('shop_user_totp')->insert($values + ['user_id' => $userId, 'secret_cipher' => '', 'last_step' => -1, 'create_time' => $now]);
            return ['secret' => $otp->getSecret(), 'expires_at' => $now + self::PENDING_SECONDS];
        });
        return self::report($result);
    }

    /** 验证待绑定密钥并消耗该时间步；失败计数先提交再抛出。 */
    public static function confirm(int $userId, string $code): void
    {
        self::requireEnrollment();
        self::assertNoTransaction();
        $result = Db::transaction(function () use ($userId, $code) {
            $user = self::lockSessionUser($userId);
            $row = self::readRow($userId);
            $now = time();
            if (self::locked($row, $now)) return ['error' => '操作过于频繁，请稍后再试'];
            if (!$row || $row['secret_cipher'] !== '' || $row['pending_cipher'] === '' || (int)$row['pending_session_id'] !== $user['session_id'] || (int)$row['pending_until'] <= $now) {
                return ['error' => '没有可确认的绑定，请重新设置验证器'];
            }
            $step = self::matchStep(self::decrypt($row['pending_cipher'], $userId), $code, -1, $now);
            if ($step === null) {
                self::failure($userId, $row, $now);
                return ['error' => '验证失败'];
            }
            Db::name('shop_user_totp')->where('user_id', $userId)->update(['secret_cipher' => $row['pending_cipher'],
                'pending_cipher' => '', 'pending_session_id' => 0, 'pending_until' => 0, 'last_step' => $step, 'fail_count' => 0, 'lock_until' => 0, 'update_time' => $now]);
            // 安全设置变更后撤销所有旧会话，防止其他设备绕过新的验证状态。
            ShopSessionService::revokeAll($userId);
            return [];
        });
        self::report($result);
    }

    /** 同时核验密码及动态口令；禁用后保留限速记录。 */
    public static function disable(int $userId, string $password, string $code): void
    {
        self::assertNoTransaction();
        $result = Db::transaction(function () use ($userId, $password, $code) {
            $user = self::lockSessionUser($userId);
            $row = self::readRow($userId);
            $now = time();
            if (self::locked($row, $now)) return ['error' => '操作过于频繁，请稍后再试'];
            if (!$row || $row['secret_cipher'] === '') return ['error' => '尚未绑定验证器'];
            if (!password_verify($password, (string)$user['password']) ||
                self::matchStep(self::decrypt($row['secret_cipher'], $userId), $code, (int)$row['last_step'], $now) === null) {
                self::failure($userId, $row, $now);
                return ['error' => '当前登录密码或动态码错误'];
            }
            Db::name('shop_user_totp')->where('user_id', $userId)->update(['secret_cipher' => '', 'pending_cipher' => '',
                'pending_session_id' => 0, 'pending_until' => 0, 'last_step' => -1, 'fail_count' => 0, 'lock_until' => 0, 'update_time' => $now]);
            ShopSessionService::revokeAll($userId);
            return [];
        });
        self::report($result);
    }

    /** 查询展示状态；available 仅表示配置及迁移允许新绑定，不代表当前会话已授权操作。 */
    public static function status(int $userId): array
    {
        $row = self::readRow($userId, false);
        $bound = $row && $row['secret_cipher'] !== '';
        $available = self::enrollmentReady();
        return ['enabled' => $bound, 'available' => $available];
    }

    /** 登录或敏感操作持会员行锁后查询绑定；不能用查询结果替代验证。 */
    public static function hasBindingLocked(int $userId): bool
    {
        $row = self::readRow($userId);
        return $row && $row['secret_cipher'] !== '';
    }

    /**
     * 在外层业务事务持有会员行锁、通过主凭据校验后调用。
     * 失败返回业务码以提交计数；成功消费动态码与相应业务写入使用同一事务。
     */
    public static function checkLocked(int $userId, string $code): int
    {
        $row = self::readRow($userId);
        if (!$row || $row['secret_cipher'] === '') return 0;
        if ($code === '') return self::CODE_REQUIRED;
        $now = time();
        if (self::locked($row, $now)) return self::CODE_INVALID;
        $step = self::matchStep(self::decrypt($row['secret_cipher'], $userId), $code, (int)$row['last_step'], $now);
        if ($step === null) {
            self::failure($userId, $row, $now);
            return self::CODE_INVALID;
        }
        Db::name('shop_user_totp')->where('user_id', $userId)->update(['last_step' => $step, 'fail_count' => 0, 'lock_until' => 0, 'update_time' => $now]);
        return 0;
    }

    /** 提交事务后再返回动态码业务错误，避免失败计数被回滚。 */
    public static function reject(int $verification): void
    {
        if ($verification === self::CODE_REQUIRED) throw new \DomainException('请输入验证器动态码', self::CODE_REQUIRED);
        if ($verification === self::CODE_INVALID) throw new \DomainException('动态码无效、已使用或暂时锁定，请稍后使用新的动态码', self::CODE_INVALID);
    }

    /** 新绑定需要开关、迁移标记、openssl 和有效密钥同时就绪。 */
    private static function enrollmentReady(): bool
    {
        if (!self::enabled() || !self::migrated() || !extension_loaded('openssl')
            || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            return false;
        }
        try {
            self::key();
        } catch (\RuntimeException $exception) {
            return false;
        }
        return true;
    }

    /** 检查持久迁移标记；它用于识别安装状态，不作为查询现有绑定的开关。 */
    private static function migrated(): bool
    {
        return (string)Db::name('system_config')->where('k', self::MARKER)->value('v') === '1';
    }

    /** 新绑定必须等迁移、开关及密钥就绪；已绑定验证不依赖此开关。 */
    private static function requireEnrollment(): void
    {
        if (!self::enrollmentReady()) throw new \DomainException('当前不支持新绑定验证器');
    }

    /** 环境开关只控制新绑定，不影响现有绑定验证。 */
    private static function enabled(): bool
    {
        return filter_var(env('zz.totp_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** 防止嵌套事务导致失败计数在报告后仍被外层回滚。 */
    private static function assertNoTransaction(): void
    {
        $pdo = Db::connect()->getPdo();
        if ($pdo && $pdo->inTransaction()) throw new \LogicException('动态口令操作必须使用独立事务');
    }

    /** 锁定会员及中间件已认证的会话，避免撤销和敏感操作交错。 */
    private static function lockSessionUser(int $userId): array
    {
        $user = Db::name('shop_user')->field('id,password,status')->where('id', $userId)->lock(true)->find();
        if (!$user || (int)$user['status'] !== 1) throw new \DomainException('登录状态已失效');
        $user['session_id'] = ShopSessionService::requireActiveLocked($userId);
        return $user;
    }

    /**
     * 以绑定表为权威；不存在的行返回null而非报错。
     * 未迁移的旧库在锁事务里查询会因缺表中断，仅当开关关闭且未写迁移标记时
     * 才按兼容路径返回null；其他数据库错误原样上抛，不把故障当成未绑定。
     */
    private static function readRow(int $userId, bool $lock = true, bool $allowLegacy = true): ?array
    {
        if ($lock) {
            $pdo = Db::connect()->getPdo();
            if (!$pdo || !$pdo->inTransaction()) throw new \LogicException('验证器查询需要会员行锁事务');
        }
        $table = Db::name('shop_user_totp');
        try {
            return $table->field($lock ? 'secret_cipher,pending_cipher,pending_session_id,pending_until,last_step,fail_count,lock_until' : 'secret_cipher')
                ->where('user_id', $userId)->master()->lock($lock)->find();
        } catch (PDOException $e) {
            $driverCode = (int)($e->getData()['PDO Error Info']['Driver Error Code'] ?? 0);
            if ($allowLegacy && $driverCode === 1146 && !self::enabled() && !self::migrated()) {
                return null;
            }
            throw $e;
        }
    }

    /** 到期后允许重新尝试，但连续失败仍受到每五次锁定的约束。 */
    private static function locked(?array $row, int $now): bool
    {
        return $row && (int)$row['lock_until'] > $now;
    }

    /** 持锁写入失败计数，包括尚未产生待绑定记录的情况。 */
    private static function failure(int $userId, ?array $row, int $now): void
    {
        $count = $row && (int)$row['lock_until'] === 0 ? (int)$row['fail_count'] + 1 : 1;
        $values = ['fail_count' => $count, 'lock_until' => $count >= self::LIMIT ? $now + self::LOCK_SECONDS : 0, 'update_time' => $now];
        if ($row) Db::name('shop_user_totp')->where('user_id', $userId)->update($values);
        else Db::name('shop_user_totp')->insert($values + ['user_id' => $userId, 'secret_cipher' => '', 'pending_cipher' => '', 'pending_session_id' => 0, 'pending_until' => 0, 'last_step' => -1, 'create_time' => $now]);
    }

    /** 允许前后各一个时间步，但只接受严格大于已消费时间步的验证码。 */
    private static function matchStep(string $secret, string $code, int $lastStep, int $now): ?int
    {
        if (!preg_match('/\A[0-9]{6}\z/D', $code)) return null;
        $otp = TOTP::createFromSecret($secret, new InternalClock());
        $current = intdiv($now, 30);
        for ($step = max(0, $current - 1); $step <= $current + 1; $step++) {
            if ($step > $lastStep && hash_equals($otp->at($step * 30), $code)) return $step;
        }
        return null;
    }

    /** 独立环境密钥必须严格 base64 编码 32 字节；严禁自动生成。 */
    private static function key(): string
    {
        $encoded = (string)env('zz.totp_key', '');
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $encoded) throw new \RuntimeException('动态口令加密密钥配置无效');
        return $key;
    }

    /** GCM 认证附带会员 ID，防止不同会员之间复制密文。 */
    private static function encrypt(string $secret, int $userId): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'shop-totp:' . $userId, 16);
        if ($cipher === false || strlen($tag) !== 16) throw new \RuntimeException('动态口令加密失败');
        return base64_encode($iv . $tag . $cipher);
    }

    /** 密文或密钥异常统一拒绝，不输出密钥、密文或底层异常。 */
    private static function decrypt(string $value, int $userId): string
    {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) <= 28) throw new \RuntimeException('动态口令数据不可用');
        $secret = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'shop-totp:' . $userId);
        if ($secret === false) throw new \RuntimeException('动态口令数据不可用');
        return $secret;
    }

    /** 事务已提交后才报告业务错误，避免失败计数回滚。 */
    private static function report(array $result): array
    {
        if (isset($result['error'])) throw new \DomainException($result['error']);
        return $result;
    }
}
