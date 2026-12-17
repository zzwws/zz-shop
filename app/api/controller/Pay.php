<?php

namespace app\api\controller;

use app\common\service\ShopPayService;

/**
 * 支付接口：易支付异步回调（网关通知入口，无需登录）
 */
class Pay extends Base
{
    /**
     * 支付回调（GET，易支付协议）
     * 响应纯文本 success / fail：fail时网关会按策略重试通知，success后不再通知
     */
    public function notify()
    {
        try {
            ShopPayService::handleNotify(intval(input('id')), input('get.'));
            echo 'success';
        } catch (\Throwable $e) {
            // 回调异常不暴露内部细节（防止探测验签规则），仅留排查日志
            \think\facade\Log::error('支付回调失败：' . $e->getMessage() . '，参数：' . json_encode(input('get.'), JSON_UNESCAPED_UNICODE));
            // exit会跳过请求收尾的日志flush，必须显式save保证排查日志落盘
            \think\facade\Log::save();
            echo 'fail';
        }
        // 回调以纯文本应答：直接exit终止，防调试模式trace附加进网关应答体
        exit;
    }
}
