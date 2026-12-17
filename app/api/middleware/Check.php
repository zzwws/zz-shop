<?php

namespace app\api\middleware;

use app\common\service\ShopUserService;
use think\Request;

/**
 * 前台API通用中间件
 * 不做强制登录拦截（API大量接口面向游客），只负责把已登录会员挂到 request->shopUser，
 * 需要登录的接口自行校验（统一的 requireUser() 兜底，缺登录态直接返回未登录错误）
 */
class Check
{
    /**
     * 解析登录态并挂载当前会员
     * @param \think\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        // 会员会话由数据库校验并续期；失效会话不得降级接受旧 JWT。
        $user = ShopUserService::current();
        if ($user) {
            $request->shopUser = $user;
        }
        return $next($request);
    }
}
