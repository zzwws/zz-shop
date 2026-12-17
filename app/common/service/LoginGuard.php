<?php

namespace app\common\service;

/**
 * 登录防护统一入口（旧后台 Login 与 adminapi Auth 共用，避免两套实现漂移）
 * 职责：IP频率限制、按账号失败锁定、等时校验防账号枚举、RSA密文解密、成功收尾
 * 校验不通过抛 LoginGuardException（message为用户可见提示），由各端控制器转为自己的响应格式
 */
class LoginGuard
{
    /** 按账号失败锁定阈值：连续失败达到该次数后锁定账号（防换IP分布式爆破单账号） */
    const ACCOUNT_FAIL_LIMIT = 5;

    /** 按账号失败锁定时长（秒） */
    const ACCOUNT_LOCK_TTL = 900;

    /** 不存在账号的等时校验假哈希：对不存在账号同样跑一次bcrypt，抹平"账号是否存在"的响应时间差（bcrypt约0.1秒） */
    const TIMING_HASH = '$2y$10$fF.XEn7uaAPEkh3gEOyYeOzvanKPSQ4ThtdR8Cs34DGoKx0p6UT1i';

    /** IP维度限流：同一IP，10分钟内最多10次登录尝试 */
    const IP_MINUTE = 10;

    /** IP维度限流次数 */
    const IP_LIMIT = 10;

    /**
     * 校验不通过的业务异常：message即为可直接展示给用户的提示
     */
    public static function fail(string $message): void
    {
        throw new LoginGuardException($message);
    }

    /**
     * IP维度登录频率限制（恒定启用：开启验证码只是提高自动化成本，不能替代频率限制，
     * 打码平台可无限速爆破）。成功登录后须调用clearIpLimit()清零计数。
     * @return void 超限抛异常
     */
    public static function checkIpLimit(): void
    {
        $ip = get_real_ip(true);
        $frequency = cache('zz_login_num_' . $ip);
        if ($frequency >= self::IP_LIMIT) {
            self::fail('登录太频繁，请' . self::IP_MINUTE . '分钟后重试！');
        }
        cache('zz_login_num_' . $ip, intval($frequency) + 1, 60 * self::IP_MINUTE);
    }

    /**
     * 登录成功后清零该IP的失败计数（失败计数语义只针对未成功的尝试）
     * @return void
     */
    public static function clearIpLimit(): void
    {
        cache('zz_login_num_' . get_real_ip(true), null);
    }

    /**
     * 按账号失败锁定检查：同一账号连续失败达阈值后锁定一段时间，
     * 不存在的账号同样计数与锁定，保证锁定提示不泄露账号存在性
     * （计数键用md5避免特殊字符拼key）
     * @param string $username 登录账号
     * @return void 锁定中抛异常
     */
    public static function checkAccountLock(string $username): void
    {
        if (intval(cache('zz_login_fail_' . md5($username))) >= self::ACCOUNT_FAIL_LIMIT) {
            self::fail('该账号失败次数过多已锁定，请15分钟后再试');
        }
    }

    /**
     * RSA密文解密登录凭据（仅收密文fail closed）：明文直发一律拒绝，否则加密传输形同虚设；
     * 密文非法/过期/密钥不可用统一走同一失败分支
     * @param mixed $usernameCipher 用户名密文
     * @param mixed $passwordCipher 密码密文
     * @return array [username, password] 明文
     */
    public static function decryptCredentials($usernameCipher, $passwordCipher): array
    {
        $username = is_string($usernameCipher) ? RsaService::decrypt($usernameCipher) : null;
        $password = is_string($passwordCipher) ? RsaService::decrypt($passwordCipher) : null;
        if ($username === null || $password === null) {
            add_log('登录数据解密失败，原因：密文非法或已过期', -1);
            self::fail('登录数据校验失败，请刷新页面后重试（若多次失败请检查本机时间是否准确）');
        }
        return [$username, $password];
    }

    /**
     * 校验账号密码并记录失败（核心校验）：
     * 不存在的账号对固定假哈希跑一次等价校验，防止按响应时间批量枚举有效账号；
     * 禁用账号密码正确时如实提示（攻击者需先破出正确密码才可能触达该分支，泄露面可控）
     * @param string $username 登录账号（用户名/手机号/邮箱）
     * @param string $password 明文密码
     * @return \app\common\model\SystemUser 校验通过的账号模型
     */
    public static function attempt(string $username, string $password)
    {
        $admin = \app\common\model\SystemUser::field('id,password,status,login_time')
            ->where('username|phone|email', '=', $username)->find();
        $passwordOk = password_verify($password, $admin ? (string)$admin['password'] : self::TIMING_HASH);
        if (empty($admin) || !$passwordOk) {
            $reason = empty($admin) ? '用户不存在' : '密码错误';
            self::recordLoginFail($username, $reason);
            self::fail('用户名或密码错误');
        }
        if ($admin['status'] == 0) {
            add_log('使用账号（' . $username . '）登录失败，原因：账号已禁用', -1);
            self::fail('账号已禁用');
        }
        return $admin;
    }

    /**
     * 登录成功收尾：清零账号失败计数与IP计数、更新登录时间、写成功日志
     * （连续失败语义只针对未成功的尝试，成功即清零）
     * @param \app\common\model\SystemUser $admin 登录成功的账号
     * @param string $username 本次提交的账号原文（进日志）
     * @return void
     */
    public static function markSuccess($admin, string $username): void
    {
        cache('zz_login_fail_' . md5($username), null);
        self::clearIpLimit();
        $admin->login_time = time();
        $admin->save();
        add_log('使用账号（' . $username . '）登录成功', $admin['id']);
    }

    /**
     * 记录按账号的登录失败计数（达阈值锁定，见checkAccountLock）
     * @param string $username 登录账号（仅进日志）
     * @param string $reason 失败原因（仅进日志）
     * @return void
     */
    protected static function recordLoginFail(string $username, string $reason): void
    {
        $failKey = 'zz_login_fail_' . md5($username);
        $fail = intval(cache($failKey)) + 1;
        cache($failKey, $fail, self::ACCOUNT_LOCK_TTL);
        add_log('使用账号（' . $username . '）登录失败，原因：' . $reason . '（累计' . $fail . '次）', -1);
    }
}
