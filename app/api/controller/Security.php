<?php

namespace app\api\controller;

use app\common\service\ShopSessionService;
use app\common\service\ShopTotpService;

/** 会员安全中心：管理本账号的登录会话和身份验证器。 */
class Security extends Base
{
    /** 获取本账号有效设备，不暴露登录凭据或摘要。 */
    public function sessions()
    {
        $user = $this->requireUser();
        $this->ok(['items' => ShopSessionService::activeSessions((int)$user['id'], (int)request()->shopSessionId)]);
    }

    /** 注销自己的指定设备，注销当前设备后清除 Cookie。 */
    public function revoke()
    {
        $user = $this->requireUser();
        $value = $this->jsonBody()['id'] ?? null;
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int)$value <= 0) {
            $this->fail('会话编号无效');
        }
        $id = (int)$value;
        if (!ShopSessionService::revoke((int)$user['id'], $id)) $this->fail('会话不存在或已失效');
        $current = $id === (int)request()->shopSessionId;
        if ($current) ShopSessionService::clearCookie();
        $this->ok(['current' => $current], '设备已退出');
    }

    /** 状态只返回是否已绑定及是否允许新绑定，不输出密钥信息。 */
    public function totpStatus()
    {
        $user = $this->requireUser();
        try {
            $status = ShopTotpService::status((int)$user['id']);
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok($status, 'ok', ['Cache-Control' => 'no-store']);
    }

    /** 初始化绑定时需校验当前密码，原始密钥仅返回本次请求。 */
    public function totpBegin()
    {
        $user = $this->requireUser();
        $body = $this->jsonBody();
        // 只允许安全连接；本机回环 HTTP 留给开发联调，不允许远端通过明文取密钥。
        if (!ShopSessionService::isSecureTransport() && !in_array(request()->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)) {
            $this->fail('请通过 HTTPS 设置验证器');
        }
        try {
            $data = ShopTotpService::begin((int)$user['id'], $this->bodyString($body, 'password'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok($data, '请在验证器中输入密钥并提交动态码', ['Cache-Control' => 'no-store']);
    }

    /** 绑定成功后旧会话均失效，下次登录即要求动态码。 */
    public function totpConfirm()
    {
        $user = $this->requireUser();
        $body = $this->jsonBody();
        try {
            ShopTotpService::confirm((int)$user['id'], $this->bodyString($body, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        ShopSessionService::clearCookie();
        $this->ok(null, '验证器已开启，请重新登录');
    }

    /** 关闭需同时核对当前密码和未使用的动态码，也会撤销所有会话。 */
    public function totpDisable()
    {
        $user = $this->requireUser();
        $body = $this->jsonBody();
        try {
            ShopTotpService::disable((int)$user['id'], $this->bodyString($body, 'password'), $this->bodyString($body, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        ShopSessionService::clearCookie();
        $this->ok(null, '验证器已关闭，请重新登录');
    }
}
