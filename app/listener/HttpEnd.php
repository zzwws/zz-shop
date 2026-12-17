<?php

namespace app\listener;

/**
 * 请求响应结束事件：回写日志的回调数据
 * 说明：add_log记录日志时把日志id挂到request->zz_log_ids，
 *      响应输出完成后由此监听器统一回写callback_data
 */
class HttpEnd
{
    /**
     * 响应结束处理
     * @param \think\Response $response 响应对象
     * @return void
     */
    public function handle(\think\Response $response)
    {
        $ids = request()->zz_log_ids;
        if (empty($ids)) {
            return;
        }
        // json响应为数组；view/redirect等为字符串或null，统一兜底处理
        $data = $response->getData();
        if (!is_array($data)) {
            $data = ['response' => is_string($data) ? mb_substr($data, 0, 2000) : ''];
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 4096) {
            $json = mb_substr($json, 0, 4000) . '...';
        }
        // Query级update不自动更新时间戳，手动带上保持一致
        \app\common\model\SystemLog::where('id', 'in', $ids)->update(['callback_data' => $json, 'update_time' => time()]);
    }
}
