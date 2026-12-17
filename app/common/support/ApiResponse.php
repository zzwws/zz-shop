<?php

namespace app\common\support;

use think\exception\HttpResponseException;
use think\Response;

/**
 * adminapi统一响应出口（对接vben前端 requestClient 的响应契约）：
 * - 成功：HTTP 200 {code:0, data, error:null, message:'ok'}（前端defaultResponseInterceptor取data）
 * - 业务失败：HTTP 200 {code:-1, data:null, error:msg, message:msg}（前端取message展示）
 * - 登录失效：HTTP 401（触发前端refresh-token流程，刷新失败才跳登录页）
 * - 权限不足：HTTP 403（前端错误提示优先展示body中的message）
 * 全部经HttpResponseException中断流程，与项目"响应中断不放try"的约定一致
 */
class ApiResponse
{
    /**
     * 成功响应（HTTP 200, code=0）
     * @param mixed $data 业务数据
     * @param string $message 提示信息
     * @return void 经HttpResponseException中断
     */
    public static function ok($data = null, string $message = 'ok', array $headers = []): void
    {
        self::send(['code' => 0, 'data' => $data, 'error' => null, 'message' => $message], 200, $headers);
    }

    /**
     * 业务失败响应（HTTP 200, code=-1）：参数校验不过、业务规则拦截等，前端按普通错误提示
     * @param string $message 用户可见提示
     * @param mixed $data 附加数据
     * @return void
     */
    public static function fail(string $message, $data = null, int $code = -1, int $status = 200): void
    {
        self::send(['code' => $code, 'data' => $data, 'error' => $message, 'message' => $message], $status);
    }

    /**
     * 登录失效响应（HTTP 401）：token缺失/过期/被顶号/账号禁用，触发前端refresh-token流程
     * @param string $message
     * @return void
     */
    public static function unauthorized(string $message = '未登录或登录已过期'): void
    {
        self::send(['code' => -1, 'data' => null, 'error' => $message, 'message' => $message], 401);
    }

    /**
     * 权限不足响应（HTTP 403）：已登录但RBAC节点校验不过/IP白名单拦截
     * @param string $message
     * @return void
     */
    public static function forbidden(string $message = '你没有权限访问'): void
    {
        self::send(['code' => -1, 'data' => null, 'error' => $message, 'message' => $message], 403);
    }

    /**
     * 列表数据分页结构（vben表格约定：items+total）
     * @param array $rows 当页数据
     * @param int $total 总条数
     * @return array
     */
    public static function page(array $rows, int $total): array
    {
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * 发送JSON响应（唯一出口，统一body结构与状态码）
     * @param array $body 响应体
     * @param int $status HTTP状态码
     * @return void
     */
    protected static function send(array $body, int $status, array $headers = []): void
    {
        throw new HttpResponseException(Response::create($body, 'json')->code($status)->header($headers));
    }
}
