<?php
namespace app;

// 应用请求对象类
class Request extends \think\Request
{
    /**
     * 返回原始请求体。
     *
     * 多应用中间件读取参数时可能触发框架输入缓存重置，API 控制器通过该方法仍可可靠解析 JSON body。
     *
     * @return string
     */
    public function rawInput(): string
    {
        return $this->input;
    }

    /**
     * 保存原始请求体，供中间件链路后的 API 控制器读取。
     *
     * @param string $content 原始请求体
     * @return void
     */
    public function setRawInput(string $content): void
    {
        $this->input = $content;
    }

    /**
     * 记录 API 请求体的解析结果，规避框架路由绑定后输入缓存被清空。
     *
     * @var array|null
     */
    public $apiJsonBody = null;

    /**
     * 当前登录管理员信息（由admin/api/index应用Check中间件登录校验通过后赋值，
     * 替代原USER_INFO常量：常量在Swoole等常驻内存环境下会跨请求泄漏）
     * @var array|null
     */
    public $userInfo = null;

}
