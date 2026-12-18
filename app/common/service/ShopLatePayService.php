<?php

namespace app\common\service;

use app\common\model\ShopOrder;
use think\facade\Db;

/**
 * 迟到支付对账：订单已关闭/已退款等非待支付状态下，网关仍然回调成功支付。
 *
 * 资金已实际到账，但订单不会再发货、不重新占用库存，因此必须把这次支付作为独立异常登记，
 * 供运营按原渠道原路退款并留痕，禁止把它当成"重复回调"静默吞掉。
 *
 * 幂等与一致性：
 *  - 登记发生在 ShopOrderService::markPaid 的订单行锁内、同一事务中；
 *  - zz_shop_order_latepay 以 (order_id, pay_id, pay_trade_no) 唯一索引兜底，
 *    同一笔平台流水重复回调只留一条记录；
 *  - 只有与本订单已记录的平台流水不同（或订单从未记录流水）时才登记，
 *    同一笔支付的重复通知仍是幂等空操作。
 *
 * 人工退款流程（后台“迟到支付对账”页）：
 *  1、订单已关闭：运营在支付平台按原渠道原路退回 notify_amount；
 *  2、退款到账后，管理员登记平台退款流水号与退款金额（必须等于 notify_amount），记录状态置已退款；
 *  3、确属无需退款（例如渠道侧已撤销/测试单），必须填写核销说明后再置为已核销，不允许留空。
 */
class ShopLatePayService
{
    /** 对账状态：0待处理 1已原路退款 2已核销无需退款 */
    const STATUS_PENDING = 0;
    const STATUS_REFUNDED = 1;
    const STATUS_WRITTEN_OFF = 2;

    /**
     * 在订单行锁内登记迟到支付（幂等）
     * @param array $order 已加锁的订单行（id/trade_no/user_id/pay_id/pay_name/pay_amount/pay_trade_no/status）
     * @param string $payTradeNo 网关平台支付流水号（余额/免费单为空，不登记）
     * @return int|null 新登记记录ID；无需登记（余额单/同一笔重复通知/已登记）返回 null
     * @throws \Exception 流水号超出字段长度：宁可让网关重试并留日志，也不能截断成错误的对账键
     */
    public static function recordLocked(array $order, string $payTradeNo): ?int
    {
        // 与回调入口同一归一化规则（仅 trim，不改写内容），保证存量订单流水可直接比对。
        $payTradeNo = ShopPayService::normalizeTradeNo($payTradeNo, true);
        if ($payTradeNo === '') {
            return null;
        }
        // 订单已记录同一笔平台流水 = 支付成功的重复通知，不是迟到支付。
        if (ShopPayService::normalizeTradeNo((string)($order['pay_trade_no'] ?? ''), true) === $payTradeNo) {
            return null;
        }
        $orderId = intval($order['id']);
        $payId = intval($order['pay_id']);
        $exists = Db::name('shop_order_latepay')->where('order_id', $orderId)
            ->where('pay_id', $payId)->where('pay_trade_no', $payTradeNo)->value('id');
        if ($exists) {
            return null;
        }
        $now = time();
        return Db::name('shop_order_latepay')->insertGetId([
            'order_id' => $orderId,
            'trade_no' => (string)($order['trade_no'] ?? ''),
            'user_id' => intval($order['user_id'] ?? 0),
            'origin_status' => intval($order['status']),
            'pay_id' => $payId,
            'pay_name' => (string)($order['pay_name'] ?? ''),
            'order_amount' => ShopService::fenToYuan(ShopService::toFen($order['pay_amount'] ?? 0)),
            // 回调金额在验签阶段已与订单应付金额逐分核对，此处记录同一快照。
            'notify_amount' => ShopService::fenToYuan(ShopService::toFen($order['pay_amount'] ?? 0)),
            'pay_trade_no' => $payTradeNo,
            'notify_time' => $now,
            'status' => self::STATUS_PENDING,
            'refund_no' => null,
            'admin_id' => 0,
            'handled_at' => 0,
            'note' => '',
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    /**
     * 后台登记平台已完成原路退款
     * @param int $id 迟到支付记录ID
     * @param int $adminId 操作管理员ID
     * @param string $refundNo 平台退款流水号
     * @param string $amount 实际退款金额（元）
     * @return void
     * @throws \DomainException 参数或状态非法
     */
    public static function confirm(int $id, int $adminId, string $refundNo, string $amount): void
    {
        $refundNo = trim($refundNo);
        $amount = trim($amount);
        if ($adminId <= 0 || $refundNo === '' || mb_strlen($refundNo) > 64
            || !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/', $amount)) {
            throw new \DomainException('请填写支付平台退款流水号及实际退款金额');
        }
        Db::transaction(function () use ($id, $adminId, $refundNo, $amount) {
            $row = Db::name('shop_order_latepay')->where('id', $id)->lock(true)->find();
            if (!$row) {
                throw new \DomainException('迟到支付记录不存在');
            }
            if (intval($row['status']) !== self::STATUS_PENDING) {
                throw new \DomainException('该迟到支付已处理，请勿重复登记');
            }
            // 只核对金额，不向网关发起退款：本系统不代替运营执行外部资金操作。
            if (ShopService::toFen($amount) !== ShopService::toFen($row['notify_amount'])) {
                throw new \DomainException('退款金额与该笔支付到账金额不一致');
            }
            if (Db::name('shop_order_latepay')->where('pay_id', intval($row['pay_id']))
                ->where('refund_no', $refundNo)->where('id', '<>', $id)->count()) {
                throw new \DomainException('该渠道退款流水号已被登记');
            }
            $now = time();
            Db::name('shop_order_latepay')->where('id', $id)->update([
                'status' => self::STATUS_REFUNDED,
                'refund_no' => $refundNo,
                'admin_id' => $adminId,
                'handled_at' => $now,
                'note' => '已原路退款',
                'update_time' => $now,
            ]);
        });
    }

    /**
     * 后台核销（确认该笔到账无需退款），必须填写说明留痕
     * @param int $id 迟到支付记录ID
     * @param int $adminId 操作管理员ID
     * @param string $note 核销说明
     * @return void
     * @throws \DomainException 参数或状态非法
     */
    public static function writeOff(int $id, int $adminId, string $note): void
    {
        $note = trim($note);
        if ($adminId <= 0 || $note === '' || mb_strlen($note) > 200) {
            throw new \DomainException('请填写200字以内的核销说明');
        }
        Db::transaction(function () use ($id, $adminId, $note) {
            $row = Db::name('shop_order_latepay')->where('id', $id)->lock(true)->find();
            if (!$row) {
                throw new \DomainException('迟到支付记录不存在');
            }
            if (intval($row['status']) !== self::STATUS_PENDING) {
                throw new \DomainException('该迟到支付已处理，请勿重复核销');
            }
            $now = time();
            Db::name('shop_order_latepay')->where('id', $id)->update([
                'status' => self::STATUS_WRITTEN_OFF,
                'admin_id' => $adminId,
                'handled_at' => $now,
                'note' => $note,
                'update_time' => $now,
            ]);
        });
    }

    /**
     * 读取某订单的迟到支付记录（后台订单详情用）
     * @param int $orderId 订单ID
     * @return array
     */
    public static function listOfOrder(int $orderId): array
    {
        return Db::name('shop_order_latepay')
            ->field('id,order_id,trade_no,origin_status,pay_id,pay_name,order_amount,notify_amount,pay_trade_no,notify_time,status,refund_no,handled_at,note')
            ->where('order_id', $orderId)->order('id', 'asc')->select()->toArray();
    }
}
