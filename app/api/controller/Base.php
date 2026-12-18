<?php

namespace app\api\controller;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;

/**
 * API控制器基类
 * 统一登录态兜底：requireUser() 在需要登录的接口入口调用，未登录统一返回错误
 * 响应统一使用后台 API 契约；未登录使用 HTTP 401。
 */
class Base extends CommonController
{
    /**
     * 获取当前登录会员（未登录返回null）
     * @return array|null
     */
    protected function user(): ?array
    {
        return request()->shopUser ?? null;
    }

    /**
     * 统一读取请求参数：兼容表单与JSON body两种提交（Vue端fetch默认发JSON）
     * 解析结果挂在请求对象上避免同请求重复decode
     * @return array
     */
    protected function params(): array
    {
        $body = request()->apiJsonBody;
        if ($body === null) {
            $data = input('post.');
            if (empty($data)) {
                $data = json_decode((string)request()->getContent(), true);
            }
            $body = is_array($data) ? $data : [];
            request()->apiJsonBody = $body;
        }
        // query参数与body合并（GET场景直接带参）
        return array_merge($_GET, $body);
    }

    /** 安全写接口只接受 JSON 请求体；凭据不得取自 URL 或跨站表单。 */
    protected function jsonBody(): array
    {
        $contentType = strtolower(trim(explode(';', (string)request()->header('content-type', ''), 2)[0]));
        if (request()->method(true) !== 'POST' || $contentType !== 'application/json') {
            $this->fail('请使用 JSON 提交');
        }
        $body = json_decode(request()->getContent(), true);
        if (!is_array($body)) $this->fail('请求数据格式错误');
        return $body;
    }

    /** 不将数字转为动态码或密码，避免丢失前导零以及错误的凭据类型。 */
    protected function bodyString(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * 凭据端点（查单/续付/文件下载）统一只读请求体：POST + JSON 或表单均可，
     * 绝不合并 URL 参数（对比 params() 会并入 $_GET），避免订单号或查询密码进入访问日志。
     * 兼容已发布客户端：公共 bundle 的查单、续付、下载均为 JSON POST，行为不变。
     * @return array 请求体键值数组
     */
    protected function credentialBody(): array
    {
        if (request()->method(true) !== 'POST') {
            $this->fail('请使用 POST 提交');
        }
        $contentType = strtolower(trim(explode(';', (string)request()->header('content-type', ''), 2)[0]));
        if ($contentType === 'application/json') {
            $body = json_decode(request()->getContent(), true);
            if (!is_array($body)) $this->fail('请求数据格式错误');
            return $body;
        }
        // 表单提交（multipart/x-www-form-urlencoded）：框架已解析进 POST，不含 GET
        return request()->post(false) ?: [];
    }

    /** 安全接口仅对外展示明确的业务提示，禁止输出 SQL、凭据或其他底层错误。 */
    protected function credentialError(\Throwable $exception): void
    {
        if ($exception instanceof \DomainException) {
            $code = $exception->getCode();
            if ($code === 401) ApiResponse::unauthorized($exception->getMessage());
            $this->fail($exception->getMessage(), null, $code ?: -1);
        }
        trace('会员安全操作失败：' . get_class($exception), 'error');
        $this->fail('操作暂时不可用，请稍后再试', null, -1, 503);
    }

    /**
     * 需要登录的接口入口调用：未登录直接中断返回错误
     * @return array 会员行
     */
    protected function requireUser(): array
    {
        $user = $this->user();
        if (!$user) {
            ApiResponse::unauthorized('请先登录');
        }
        return $user;
    }

    /**
     * 服务层异常统一转API错误响应（服务层抛出的\Message文案均可直接展示）
     * @param \Throwable $e
     * @return never
     */
    protected function apiError(\Throwable $e): void
    {
        $this->fail($e->getMessage());
    }
}
