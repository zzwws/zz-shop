<?php

namespace app\adminapi\controller;

use app\common\controller\CommonController;
use app\common\service\OfficialNoticeService;
use app\common\service\RoleService;
use app\common\service\ShopOrderService;
use think\facade\Db;

/** 经营报表汇总接口，仅返回统计数据。 */
class Index extends CommonController
{
    /** 官网公告接口由官方固定提供，不接受站点或用户配置。 */
    public function officialNotices()
    {
        $this->ok(OfficialNoticeService::get());
    }

    /** 顶栏待办的计数与筛选状态跟随列表权限，无权限的项目不查也不返回。 */
    public function pendingTasks()
    {
        $codes = RoleService::auth();
        if (!is_array($codes)) {
            $this->fail((string)$codes);
        }
        $this->ok($this->countPendingTasks($codes));
    }

    /** 与控制台共用状态定义，避免列表跳转与经营统计的口径不一致。 */
    private function countPendingTasks(?array $codes = null): array
    {
        $tasks = [
            'pending_delivery' => ['shop_order', 'shop.order/index', ShopOrderService::STATUS_PAID],
            'pending_refund' => ['shop_order', 'shop.order/index', ShopOrderService::STATUS_REFUND_PENDING],
            // 迟到支付对账：资金已到账但订单不再发货，必须进入待办提醒，不能被静默忽略。
            'pending_latepay' => ['shop_order_latepay', 'shop.order/latepay', 0],
            'pending_withdraw' => ['shop_withdraw', 'shop.withdraw/index', 0],
            'pending_ticket' => ['shop_ticket', 'shop.ticket/index', 0],
        ];
        $items = [];
        foreach ($tasks as $key => [$table, $node, $status]) {
            // RoleService 已归一化节点，直接按实际列表节点判断即可。
            if ($codes !== null && !in_array($node, $codes, true)) {
                continue;
            }
            $items[] = [
                'key' => $key,
                'status' => $status,
                'count' => (int)Db::name($table)->where('status', $status)->count(),
            ];
        }
        return $items;
    }

    /** 按支付时间统计成交，按当前状态统计待处理事项。 */
    public function data()
    {
        $todayStart = strtotime(date('Y-m-d'));
        $tomorrowStart = strtotime('+1 day', $todayStart);
        // 已确认退款不计入成交，待确认退款仍计入；历史数据会随订单当前状态变化。
        $paid = [ShopOrderService::STATUS_PAID, ShopOrderService::STATUS_DELIVERED, ShopOrderService::STATUS_REFUND_PENDING];
        $daily = [];
        for ($i = 6; $i >= 0; $i--) {
            $start = strtotime('-' . $i . ' days', $todayStart);
            $end = strtotime('+1 day', $start);
            // 使用 PHP 的日期边界，避免数据库会话时区不同导致跨日错计。
            $row = Db::name('shop_order')->field('count(*) as num, coalesce(sum(pay_amount), 0) as amount')
                ->where('status', 'in', $paid)->where('pay_time', '>=', $start)->where('pay_time', '<', $end)->find();
            $daily[] = ['day' => date('Y-m-d', $start), 'orders' => (int)$row['num'], 'amount' => round((float)$row['amount'], 2)];
        }
        $today = $daily[count($daily) - 1];
        $pendingCounts = array_column($this->countPendingTasks(), 'count', 'key');
        $this->ok([
            'today_order' => $today['orders'],
            'today_amount' => $today['amount'],
            'unpaid' => Db::name('shop_order')->where('status', ShopOrderService::STATUS_UNPAID)->count(),
            ...$pendingCounts,
            'today_user' => Db::name('shop_user')->where('create_time', '>=', $todayStart)->where('create_time', '<', $tomorrowStart)->count(),
            'total_user' => Db::name('shop_user')->count(),
            'today_recharge' => round((float)Db::name('shop_user_recharge')->where('status', 1)->where('pay_time', '>=', $todayStart)->where('pay_time', '<', $tomorrowStart)->sum('pay_amount'), 2),
            // 销量字段是商品累计展示值，并非按订单实时回算的净销量。
            'top_sales' => Db::name('shop_commodity')->field('id,name,sales,price')->where('status', 1)->order('sales', 'desc')->order('id', 'desc')->limit(5)->select()->toArray(),
            'daily' => $daily,
        ]);
    }
}
