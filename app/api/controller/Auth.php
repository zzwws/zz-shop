<?php

namespace app\api\controller;

use app\common\service\ShopUserService;

/**
 * 会员认证接口：注册/登录/退出/当前用户/找回密码
 */
class Auth extends Base
{
    /**
     * 当前登录用户（未登录返回user为null，前端以此判断登录态）
     */
    public function me()
    {
        $user = $this->user();
        // 跨标签页以当前 Cookie 复核身份，不能读取之前账号的缓存响应。
        $this->ok(['user' => $user ? $this->sanitize($user) : null], 'ok', ['Cache-Control' => 'no-store']);
    }

    /** 注册仅接收 JSON，避免把初始密码放进 URL。 */
    public function register()
    {
        $param = $this->jsonBody();
        $param['password'] = $this->bodyString($param, 'password');
        try {
            $user = ShopUserService::register($param);
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        // 注册已提交；会话创建失败时明确告知用户账号已创建，避免重复注册。
        try {
            ShopUserService::login($user['username'], $param['password']);
        } catch (\Throwable $e) {
            // 只记录异常类型，避免数据库错误附带会话摘要或账户数据。
            trace('注册后创建会话失败：' . get_class($e), 'error');
            $this->fail('注册成功，但自动登录失败，请手动登录');
        }
        $this->ok(['user' => $this->sanitize($user)], '注册成功');
    }

    /**
     * 登录（用户名/邮箱/手机号任一）
     * 参数：account/password/totp_code；密码通过后才会提示是否需要动态码。
     */
    public function login()
    {
        $param = $this->jsonBody();
        try {
            $user = ShopUserService::login($this->bodyString($param, 'account'), $this->bodyString($param, 'password'), $this->bodyString($param, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok(['user' => $this->sanitize($user)], '登录成功', ['Cache-Control' => 'no-store']);
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        if (!request()->isPost()) $this->fail('请求方式错误');
        $user = $this->user();
        if ($user) {
            ShopUserService::logout($user);
        } else {
            \app\common\service\ShopSessionService::clearCookie();
        }
        $this->ok(null, '已退出登录');
    }

    /**
     * 发送找回密码验证码邮件
     * 参数：email
     */
    public function sendCode()
    {
        $param = $this->jsonBody();
        try {
            ShopUserService::sendResetCode($this->bodyString($param, 'email'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok(null, '若邮箱已绑定账号，验证码将发送至该邮箱');
    }

    /**
     * 重置密码
     * 参数：email/code/password/totp_code
     */
    public function reset()
    {
        $param = $this->jsonBody();
        try {
            ShopUserService::resetPassword($this->bodyString($param, 'email'), $this->bodyString($param, 'code'),
                $this->bodyString($param, 'password'), $this->bodyString($param, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok(null, '密码已重置，请使用新密码登录');
    }

    /**
     * 会员行脱敏（对外字段白名单，收款账号等敏感字段仅会员中心编辑接口返回）
     * 时间字段直接透传模型读取值（本项目模型自动时间戳读取即 Y-m-d H:i:s 字符串）
     * @param array $user 会员行
     * @return array
     */
    protected function sanitize(array $user): array
    {
        return [
            'id' => intval($user['id']),
            'username' => (string)$user['username'],
            'email' => (string)($user['email'] ?? ''),
            'phone' => (string)($user['phone'] ?? ''),
            'balance' => floatval($user['balance']),
            'total_recharge' => floatval($user['total_recharge']),
            'level_id' => intval($user['level_id']),
            'invite_code' => (string)$user['invite_code'],
            'avatar' => !empty($user['avatar']) ? zz_file_url($user['avatar']) : '',
            'create_time' => (string)($user['create_time'] ?? ''),
        ];
    }
}
