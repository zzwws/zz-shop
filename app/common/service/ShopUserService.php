<?php

namespace app\common\service;

use app\common\model\ShopUser;
use app\common\model\ShopUserBill;
use app\common\model\ShopUserLevel;
use think\facade\Db;

/**
 * 店铺会员服务：注册登录、余额变动、流水、会员等级
 * 余额变动的唯一入口是 changeBalance()：锁行 + 更新余额 + 写流水在同一事务内完成，
 * 保证"余额=流水累加"可审计；内部金额一律用整数分运算，出入库转元字符串
 */
class ShopUserService
{
    /** 同一IP登录失败限流：窗口秒数与次数 */
    const LOGIN_LIMIT_WINDOW = 600;
    const LOGIN_LIMIT_TIMES = 10;

    /** 会员登录失败计数范围：与后台"操作+IP"计数同形，避免与其他业务计数串味 */
    private const LOGIN_SCOPE = 'user';
    private const AUTH_FIELDS = 'id,username,email,phone,balance,total_recharge,level_id,invite_code,avatar,create_time';
    private const RESET_TTL = 600;
    private const RESET_LIMIT = 5;

    /**
     * 会员注册
     * @param array $data username/password/password2/email(选填)/invite_code(选填)
     * @return array 新会员行
     * @throws \Exception 校验失败/注册关闭时抛出，文案可直接展示
     */
    public static function register(array $data): array
    {
        if (intval(get_setting('shop_registered')) !== 1) {
            throw new \DomainException('当前站点未开放注册');
        }
        // 注册限流：同IP每小时最多20次，防批量注册薅优惠券/推广返佣
        $ipKey = 'zz_shop_reg_ip_' . md5(get_real_ip());
        if (intval(cache($ipKey)) >= 20) {
            throw new \DomainException('注册过于频繁，请稍后再试');
        }
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');
        if (!preg_match('/\A[a-zA-Z0-9_]{3,16}\z/', $username)) {
            throw new \DomainException('用户名为3-16位字母、数字或下划线');
        }
        self::validateNewPassword($password);
        if (isset($data['password2']) && $password !== $data['password2']) {
            throw new \DomainException('两次输入的密码不一致');
        }
        $email = trim((string)($data['email'] ?? ''));
        if ($email !== '' && (strlen($email) > 128 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new \DomainException('邮箱格式不正确');
        }
        if (ShopUser::where('username', $username)->count()) {
            throw new \DomainException('用户名已被占用');
        }
        if ($email !== '' && ShopUser::where('email', $email)->count()) {
            throw new \DomainException('邮箱已被占用');
        }
        // 推广绑定：邀请码必须真实存在才建立上下级，写死无效码不报错（避免泄露码表）
        $pid = 0;
        $inviteCode = strtoupper(trim((string)($data['invite_code'] ?? '')));
        if ($inviteCode !== '' && intval(get_setting('shop_promote_enable')) === 1) {
            $pid = intval(ShopUser::where('invite_code', $inviteCode)->value('id'));
        }

        cache($ipKey, intval(cache($ipKey)) + 1, 3600);
        ShopUser::create([
            'username' => $username,
            'email' => $email,
            'password' => password_hash($password, PASSWORD_BCRYPT),
            // 推广码撞码概率极低，撞上时重试一次即可（8位62字符空间约2.1万亿）
            'invite_code' => self::uniqueInviteCode(),
            'pid' => $pid,
            'status' => 1,
            'login_ip' => get_real_ip(),
        ]);
        // 模型新建后只含写入字段，重查注册响应所需的默认字段。
        return ShopUser::field(self::AUTH_FIELDS)->where('username', $username)->find()->toArray();
    }

    /**
     * 生成不重复的推广码（撞码时重试）
     * @return string
     */
    protected static function uniqueInviteCode(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $code = ShopService::inviteCode();
            if (!ShopUser::where('invite_code', $code)->count()) {
                return $code;
            }
        }
        // 极端兜底：追加时间戳保证唯一
        return ShopService::inviteCode() . substr((string)time(), -3);
    }

    /**
     * 会员登录（用户名/邮箱/手机号任一登录）
     * 失败限流按"会员+IP"与"IP"两个维度共同计数：账号维度防分布式换IP爆破单账号，
     * IP维度防单机穷举他人账号；不存在的账号同样计入会员维度（键为账号摘要），提示保持一致不泄露存在性。
     * @param string $account 登录账号
     * @param string $password 密码
     * @param string $totpCode 已绑定会员的动态码
     * @return array 会员行
     * @throws \Exception
     */
    public static function login(string $account, string $password, string $totpCode = ''): array
    {
        $ip = get_real_ip(true);
        $ipKey = self::loginFailKey(self::LOGIN_SCOPE . ':ip:' . $ip);
        // IP维度原子预占（成功不退回，按固定总尝试窗生效）：序号超预算直接拒绝
        // （同键并发尝试各自拿到递增序号，无检查竞态）；限流组件异常时上抛，入口按不可用处理。
        if (ThrottleService::reserve($ipKey, self::LOGIN_LIMIT_TIMES, self::LOGIN_LIMIT_WINDOW) === 0) {
            throw new \DomainException('登录尝试过于频繁，请10分钟后再试');
        }
        $account = trim($account);
        $user = $account !== '' ? ShopUser::field(self::AUTH_FIELDS . ',password,status')->where('username|email|phone', '=', $account)->find() : null;
        // 会员维度计数键：解析到会员用ID，未解析到用账号摘要——两者都不泄露账号存在性（键内容不外发）。
        $userKey = self::loginFailKey(self::LOGIN_SCOPE . ':uid:' . ($user ? (int)$user['id'] : hash('sha256', mb_strtolower($account))));
        $userToken = ThrottleService::reserve($userKey, self::LOGIN_LIMIT_TIMES, self::LOGIN_LIMIT_WINDOW);
        if ($userToken === 0) {
            throw new \DomainException('登录尝试过于频繁，请10分钟后再试');
        }
        if (!$user || !password_verify($password, $user['password'])) {
            throw new \DomainException('账号或密码错误');
        }
        if (intval($user['status']) !== 1) {
            // 封禁账号不消耗失败额度：密码已验证正确，不属于凭据失败。
            throw new \DomainException('账号已被封禁，请联系客服');
        }
        // 密码正确：只退回会员维度的本次预占额度（带窗口标记，旧窗口不扣新窗口）；
        // IP 维度保留计数（同IP上其他账号的尝试预算不因本次成功被抵销），窗口自然过期后恢复。
        // 会员维度若在 TOTP 前退回，攻击者的动态码尝试会被错误抵销，因此退回放在
        // ShopSessionService::issue 完整成功（TOTP 已消费）之后。
        ShopSessionService::issue((int)$user['id'], $password, $totpCode);
        ThrottleService::release($userKey, $userToken);
        return $user->hidden(['password'])->toArray();
    }

    /**
     * 登录失败计数键（会员维度与IP维度共用前缀）：只落摘要，不落账号原文或IP原文
     * @param string $identity "范围:会员ID"或"范围:摘要"
     * @return string
     */
    private static function loginFailKey(string $identity): string
    {
        return 'zz_shop_login_fail_' . hash('sha256', $identity);
    }

    /**
     * 当前请求的登录会员（未登录返回null，封禁会员视为未登录并吊销残留token）
     * @return array|null
     */
    public static function current(): ?array
    {
        $userId = ShopSessionService::authenticate();
        if (!$userId) {
            return null;
        }
        $user = ShopUser::field('id,username,password,status,email,phone,balance,total_recharge,level_id,invite_code,pid,avatar,alipay,wechat,usdt,create_time,update_time,login_time,login_ip')->find($userId);
        if (!$user || intval($user['status']) !== 1) {
            return null;
        }
        return $user->toArray();
    }

    /**
     * 会员退出：撤销当前会话并清除本端 Cookie
     * @param array $user 当前会员行
     * @return void
     */
    public static function logout(array $user): void
    {
        ShopSessionService::revoke((int)$user['id'], (int)(request()->shopSessionId ?? 0));
        ShopSessionService::clearCookie();
    }

    /**
     * 修改登录密码（改后吊销全部token强制重登）
     * @param array $user 当前会员行
     * @param string $old 旧密码
     * @param string $new 新密码
     * @param string $totpCode 已绑定会员的动态码
     */
    public static function changePassword(array $user, string $old, string $new, string $totpCode = ''): void
    {
        self::validateNewPassword($new);
        $userId = (int)$user['id'];
        $verification = Db::transaction(function () use ($userId, $old, $new, $totpCode) {
            $current = ShopUser::field('password,status')->where('id', $userId)->lock(true)->find();
            if (!$current || (int)$current['status'] !== 1) throw new \DomainException('登录状态已失效，请重新登录', 401);
            ShopSessionService::requireActiveLocked($userId);
            if (!password_verify($old, (string)$current['password'])) throw new \DomainException('旧密码错误');
            $verification = ShopTotpService::checkLocked($userId, $totpCode);
            if ($verification !== 0) return $verification;
            self::replacePasswordLocked($userId, $new);
            self::forgetResetCode($userId);
            return 0;
        });
        ShopTotpService::reject($verification);
        ShopSessionService::clearCookie();
    }

    /** 以持锁后的资料判定登录标识是否变动，防止并发保存绕过密码和动态码确认。 */
    public static function saveProfile(int $userId, array $data, string $password, string $totpCode): void
    {
        $verification = Db::transaction(function () use ($userId, $data, $password, $totpCode) {
            $current = ShopUser::field('email,phone,password,status')->where('id', $userId)->lock(true)->find();
            if (!$current || (int)$current['status'] !== 1) throw new \DomainException('登录状态已失效，请重新登录', 401);
            ShopSessionService::requireActiveLocked($userId);
            $emailChanged = array_key_exists('email', $data) && $data['email'] !== $current['email'];
            $phoneChanged = array_key_exists('phone', $data) && $data['phone'] !== $current['phone'];
            if (($emailChanged || $phoneChanged) && ShopTotpService::hasBindingLocked($userId)) {
                if ($password === '') throw new \DomainException('请输入当前登录密码和验证器动态码', ShopTotpService::CODE_REQUIRED);
                if (!password_verify($password, (string)$current['password'])) throw new \DomainException('当前登录密码错误');
                $verification = ShopTotpService::checkLocked($userId, $totpCode);
                if ($verification !== 0) return $verification;
            }
            if ($emailChanged && $data['email'] !== '' && ShopUser::where('email', $data['email'])->where('id', '<>', $userId)->count()) {
                throw new \DomainException('邮箱已被其他账号占用');
            }
            if ($emailChanged) self::forgetResetCode($userId);
            if ($data) ShopUser::where('id', $userId)->update($data + ['update_time' => time()]);
            return 0;
        });
        ShopTotpService::reject($verification);
    }

    /**
     * 发送找回密码验证码邮件（未配置SMTP或发送失败抛异常）
     * @param string $email 邮箱
     * @throws \Exception
     */
    public static function sendResetCode(string $email): void
    {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \DomainException('邮箱格式不正确');
        $recipient = Db::transaction(function () use ($email) {
            $user = ShopUser::field('id,email,status')->where('email', $email)->lock(true)->find();
            if (!$user || (int)$user['status'] !== 1) return null;
            $key = self::resetKey((int)$user['id']);
            if (cache($key . '_send_limit')) return null;
            $code = (string)random_int(100000, 999999);
            if (!cache($key . '_send_limit', 1, 60) || !cache($key, [
                'digest' => hash('sha256', $code), 'email' => (string)$user['email'],
                'expires_at' => time() + self::RESET_TTL, 'failures' => 0,
            ], self::RESET_TTL)) {
                throw new \RuntimeException('无法写入找回密码验证码');
            }
            return ['id' => (int)$user['id'], 'email' => (string)$user['email'], 'code' => $code];
        });
        if (!$recipient) return;
        // 数据库可能忽略大小写等差异，邮件只能发送至数据库内已登记的地址。
        $sent = false;
        try {
            $sent = SendService::mail($recipient['email'], '找回密码验证码', '您的验证码为：' . $recipient['code'] . '，10分钟内有效。如非本人操作请忽略本邮件。') === true;
        } finally {
            if (!$sent) self::forgetResetCode($recipient['id']);
        }
        if (!$sent) throw new \DomainException('邮件发送失败，请稍后再试');
    }

    /**
     * 通过邮箱验证码重置密码（重置后吊销全部token）
     * @param string $email 邮箱
     * @param string $code 验证码
     * @param string $password 新密码
     * @param string $totpCode 已绑定会员的动态码；找回密码不能作为解绑途径
     */
    public static function resetPassword(string $email, string $code, string $password, string $totpCode = ''): void
    {
        self::validateNewPassword($password);
        $email = trim($email);
        $code = trim($code);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/\A[0-9]{6}\z/', $code)) {
            throw new \DomainException('邮箱验证码错误或已过期');
        }
        $verification = Db::transaction(function () use ($email, $code, $password, $totpCode) {
            $user = ShopUser::field('id,email,status')->where('email', $email)->lock(true)->find();
            if (!$user || (int)$user['status'] !== 1) throw new \DomainException('邮箱验证码错误或已过期');
            $userId = (int)$user['id'];
            $key = self::resetKey($userId);
            $record = cache($key);
            $remaining = (int)($record['expires_at'] ?? 0) - time();
            if ($remaining <= 0 || ($record['email'] ?? '') !== (string)$user['email']) {
                throw new \DomainException('邮箱验证码错误或已过期');
            }
            if ($record['failures'] >= self::RESET_LIMIT) throw new \DomainException('邮箱验证码已失效，请重新获取');
            if (!hash_equals($record['digest'], hash('sha256', $code))) {
                ++$record['failures'];
                if (!cache($key, $record, $remaining)) throw new \RuntimeException('无法更新找回密码验证码');
                throw new \DomainException('邮箱验证码错误或已过期');
            }
            $verification = ShopTotpService::checkLocked($userId, $totpCode);
            if ($verification !== 0) return $verification;
            // 两项凭据均通过后才消耗邮件码，并在同一会员行锁内完成密码变更。
            self::forgetResetCode($userId);
            self::replacePasswordLocked($userId, $password);
            return 0;
        });
        ShopTotpService::reject($verification);
    }

    /** 改密和找回复用密码规则，避免两个入口对同一账号行为不一致。 */
    private static function validateNewPassword(string $password): void
    {
        if (strlen($password) < 6 || strlen($password) > 20 || str_contains($password, "\0")) {
            throw new \DomainException('请输入6-20位有效密码');
        }
    }

    /** 在会员行锁内更换密码并撤销所有会话；不改动验证器状态。 */
    private static function replacePasswordLocked(int $userId, string $password): void
    {
        ShopUser::where('id', $userId)->update(['password' => password_hash($password, PASSWORD_BCRYPT), 'withdraw_pwd_fail_count' => 0, 'withdraw_pwd_lock_until' => 0, 'update_time' => time()]);
        ShopSessionService::revokeAll($userId);
    }

    /** 邮件验证码按会员编号维护，不能用邮箱大小写变化绕过发送和失败限制。 */
    private static function resetKey(int $userId): string
    {
        return 'zz_shop_pwd_reset_' . $userId;
    }

    /** 改密或变更邮箱时作废旧找回凭据；缓存删除失败时拒绝相关写入。 */
    public static function forgetResetCode(int $userId): void
    {
        $key = self::resetKey($userId);
        if (cache('?' . $key) && !cache($key, null)) throw new \RuntimeException('无法作废找回密码验证码');
    }

    /**
     * 余额变动（唯一入口）：锁行 -> 更新余额 -> 写流水，同一事务
     * 可嵌套在外层事务中调用（think事务按层级计数，最外层才真正提交）
     * @param int $userId 会员ID
     * @param int $fen 变动金额（分，正数）
     * @param int $type 0支出，1收入
     * @param string $scene 场景：order/recharge/gift/commission/withdraw/withdraw_refund/adjust
     * @param string $log 说明
     * @param int $relationId 关联单据ID
     * @return string 变动后余额（元字符串）
     * @throws \Exception 余额不足等
     */
    public static function changeBalance(int $userId, int $fen, int $type, string $scene, string $log, int $relationId = 0): string
    {
        if ($fen <= 0) {
            throw new \Exception('变动金额非法');
        }
        Db::startTrans();
        try {
            // lock(true)行锁：并发下余额扣减串行化，杜绝负余额
            $user = ShopUser::lock(true)->find($userId);
            if (!$user) {
                throw new \Exception('会员不存在');
            }
            $balanceFen = ShopService::toFen($user['balance']);
            $newFen = $type === 0 ? $balanceFen - $fen : $balanceFen + $fen;
            if ($newFen < 0) {
                throw new \Exception('余额不足');
            }
            $balanceYuan = ShopService::fenToYuan($newFen);
            ShopUser::where('id', $userId)->update([
                'balance' => $balanceYuan,
                'update_time' => time(),
            ]);
            ShopUserBill::create([
                'user_id' => $userId,
                'amount' => ShopService::fenToYuan($fen),
                'balance' => $balanceYuan,
                'type' => $type,
                'scene' => $scene,
                'log' => mb_substr($log, 0, 200),
                'relation_id' => $relationId,
                'create_time' => time(),
            ]);
            Db::commit();
            return $balanceYuan;
        } catch (\Throwable $e) {
            Db::rollback();
            throw new \Exception($e->getMessage());
        }
    }

    /**
     * 增加累计充值（成长值）并在达标时自动升级，须在调用方事务内执行
     * @param int $userId 会员ID
     * @param int $fen 增加的成长值（分）
     * @throws \Exception
     */
    public static function addTotalRecharge(int $userId, int $fen): void
    {
        if ($fen <= 0) {
            return;
        }
        $user = ShopUser::lock(true)->find($userId);
        if (!$user) {
            return;
        }
        $total = ShopService::fenToYuan(ShopService::toFen($user['total_recharge']) + $fen);
        ShopUser::where('id', $userId)->update(['total_recharge' => $total, 'update_time' => time()]);
        self::syncLevel($userId);
    }

    /**
     * 按累计充值同步会员等级（取满足门槛的最高启用等级）
     * @param int $userId 会员ID
     * @return void
     */
    public static function syncLevel(int $userId): void
    {
        $user = ShopUser::find($userId);
        if (!$user) {
            return;
        }
        $level = ShopUserLevel::where('status', 1)
            ->where('recharge', '<=', $user['total_recharge'])
            ->order('recharge', 'desc')
            ->find();
        $levelId = $level ? intval($level['id']) : 0;
        if ($levelId !== intval($user['level_id'])) {
            ShopUser::where('id', $userId)->update(['level_id' => $levelId, 'update_time' => time()]);
        }
    }

    /**
     * 获取会员当前生效的等级规则（无匹配等级返回默认规则：不打折、无佣金）
     * @param array $user 会员行
     * @return array
     */
    public static function levelOf(array $user): array
    {
        $levelId = intval($user['level_id'] ?? 0);
        if ($levelId > 0) {
            $level = ShopUserLevel::where('status', 1)->find($levelId);
            if ($level) {
                return $level->toArray();
            }
        }
        return ['id' => 0, 'name' => '普通会员', 'recharge' => '0.00', 'discount' => '100.00', 'commission' => '0.00', 'sort' => 0, 'status' => 1];
    }

    /**
     * 会员中心汇总（API /user/dashboard 用）
     * @param array $user 会员行
     * @return array
     */
    public static function dashboard(array $user): array
    {
        $orderModel = new \app\common\model\ShopOrder();
        $todayStart = strtotime(date('Y-m-d'));
        // 未确认退款仍计入成交；确认后移出当前有效成交口径。
        $paidStatuses = [ShopOrderService::STATUS_PAID, ShopOrderService::STATUS_DELIVERED, ShopOrderService::STATUS_REFUND_PENDING];
        return [
            'balance' => $user['balance'],
            'total_recharge' => $user['total_recharge'],
            'level' => self::levelOf($user)['name'],
            'level_id' => intval($user['level_id']),
            'invite_code' => $user['invite_code'],
            'order_count' => $orderModel->where('user_id', $user['id'])->where('status', 'in', $paidStatuses)->count(),
            'today_order_count' => $orderModel->where('user_id', $user['id'])->where('status', 'in', $paidStatuses)->where('create_time', '>=', $todayStart)->count(),
            'today_order_amount' => (float)$orderModel->where('user_id', $user['id'])->where('status', 'in', $paidStatuses)->where('create_time', '>=', $todayStart)->sum('amount'),
            'message_unread' => ShopMessageService::unreadCount($user['id']),
            'ticket_unread' => ShopTicketService::userUnreadCount($user['id']),
        ];
    }
}
