<?php

namespace app\common\service;

use app\common\model\ShopOrder;
use app\common\model\ShopOrderRefund;
use app\common\model\ShopUserBill;
use think\facade\Db;

/** 整单退款保留原支付快照；在线渠道只记录人工核对过的退款结果。 */
class ShopOrderRefundService
{
    private const ORDER_FIELDS = 'id,trade_no,user_id,pay_id,pay_amount,pay_trade_no,pay_time,status';
    public const BALANCE = 0;
    public const GATEWAY = 1;

    /** 核对原始凭证；余额根据扣款流水认定，不依赖会被改动的支付配置。 */
    public static function paymentEvidence(array $order): array
    {
        $bills = ShopUserBill::field('amount,user_id')->where('scene', 'order')->where('type', 0)
            ->where('relation_id', $order['id'])->limit(2)->select()->toArray();
        $paid = ShopService::toFen($order['pay_amount']);
        $gateway = trim((string)$order['pay_trade_no']);
        if ($bills) {
            $match = count($bills) === 1 && intval($bills[0]['user_id']) === intval($order['user_id'])
                && intval($order['user_id']) > 0 && ShopService::toFen($bills[0]['amount']) === $paid && $gateway === '';
            return ['method' => $match ? self::BALANCE : null, 'text' => $match ? '余额扣款流水与实付一致' : '余额扣款流水异常，需人工核对'];
        }
        return ['method' => $gateway !== '' ? self::GATEWAY : null,
            'text' => $gateway !== '' ? '已记录支付平台流水，需与平台账单核对' : '未找到原支付凭证'];
    }

    /** 原状态、金额、支付凭证在同一订单锁内复核，防止重复退款和同时发货。 */
    public static function start(int $orderId, int $adminId, string $reason): bool
    {
        $reason = trim($reason);
        if ($adminId <= 0 || $reason === '' || mb_strlen($reason) > 200) {
            throw new \DomainException('请输入200字以内的退款原因');
        }
        return Db::transaction(function () use ($orderId, $adminId, $reason) {
            $order = self::lockOrder($orderId);
            $fen = ShopService::toFen($order['pay_amount']);
            if (!in_array(intval($order['status']), [ShopOrderService::STATUS_PAID, ShopOrderService::STATUS_DELIVERED], true)
                || !$order['pay_time'] || $fen <= 0) {
                throw new \DomainException('仅有实际支付金额且未处理退款的订单可退款');
            }
            $method = self::paymentEvidence($order)['method'];
            if ($method === null) {
                throw new \DomainException('原支付凭证缺失或不一致，请先核对流水');
            }
            $balance = $method === self::BALANCE;
            $now = time();
            if ($balance) {
                ShopUserService::changeBalance(intval($order['user_id']), $fen, 1, 'order_refund', '购买退款[' . $order['trade_no'] . ']', $orderId);
            }
            ShopOrderRefund::create([
                'order_id' => $orderId, 'pay_id' => $order['pay_id'], 'amount' => ShopService::fenToYuan($fen),
                'method' => $method, 'reason' => $reason, 'admin_id' => $adminId,
                'confirm_admin_id' => $balance ? $adminId : 0, 'refunded_at' => $balance ? $now : 0,
            ]);
            ShopOrder::where('id', $orderId)->update([
                'status' => $balance ? ShopOrderService::STATUS_REFUNDED : ShopOrderService::STATUS_REFUND_PENDING,
                'update_time' => $now,
            ]);
            // 余额退款在此刻即完成实退，佣金同步冲销；在线渠道在后台确认平台退款到账时再冲销。
            // 冲销顺序放在退款单与订单状态之后：退款是既定事实，佣金追不回只能挂账，不能反过来回滚退款。
            if ($balance) {
                ShopCommissionReversalService::reverse($order, ShopCommissionReversalService::SOURCE_BALANCE, $adminId);
            }
            // TODO 退款后的成长值与历史销售指标冲销尚未实现，评估口径需与佣金冲销一起设计。
            // 已发卡密和已用优惠券不回补，原实付与原单据保持不变，供对账使用。
            return $balance;
        });
    }

    /** 管理员确认实际到账的原路退款；本方法不调用支付平台，也不动会员余额。 */
    public static function confirm(int $orderId, int $adminId, string $gatewayNo, string $amount): void
    {
        $gatewayNo = trim($gatewayNo);
        $amount = trim($amount);
        if ($adminId <= 0 || $gatewayNo === '' || mb_strlen($gatewayNo) > 64 || !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/', $amount)) {
            throw new \DomainException('请填写支付平台退款流水号及实际退款金额');
        }
        Db::transaction(function () use ($orderId, $adminId, $gatewayNo, $amount) {
            $order = self::lockOrder($orderId);
            $refund = ShopOrderRefund::field('id,pay_id,method,amount,refunded_at')->where('order_id', $orderId)->lock(true)->find();
            if (intval($order['status']) !== ShopOrderService::STATUS_REFUND_PENDING || !$refund
                || intval($refund['method']) !== self::GATEWAY || intval($refund['refunded_at']) !== 0) {
                throw new \DomainException('该订单没有待确认的原路退款');
            }
            if (ShopService::toFen($amount) !== ShopService::toFen($refund['amount'])) {
                throw new \DomainException('平台退款金额与整单实付金额不一致');
            }
            if (ShopOrderRefund::where('pay_id', $refund['pay_id'])->where('gateway_no', $gatewayNo)->count()) {
                throw new \DomainException('该渠道退款流水号已被登记');
            }
            $now = time();
            ShopOrderRefund::where('id', $refund['id'])->update([
                'gateway_no' => $gatewayNo, 'confirm_admin_id' => $adminId, 'refunded_at' => $now, 'update_time' => $now,
            ]);
            ShopOrder::where('id', $orderId)->update(['status' => ShopOrderService::STATUS_REFUNDED, 'update_time' => $now]);
            // 平台退款经人工确认后才算实退完成，此时才冲销佣金；外部退款已发生，冲销失败只能挂账。
            ShopCommissionReversalService::reverse($order, ShopCommissionReversalService::SOURCE_GATEWAY, $adminId);
        });
    }

    /** 先锁订单再读写退款凭证，统一锁顺序。 */
    private static function lockOrder(int $orderId): array
    {
        $row = ShopOrder::field(self::ORDER_FIELDS)->lock(true)->find($orderId);
        if (!$row) {
            throw new \DomainException('订单不存在');
        }
        return $row->toArray();
    }

    /** 余额退款以入账流水为准，在线退款明确标记为人工核对，不暗示系统已查询平台。 */
    public static function refundEvidence(array $refund, array $order): string
    {
        if (!intval($refund['refunded_at'])) {
            return '待支付平台退款后确认';
        }
        if (intval($refund['method']) === self::GATEWAY) {
            return '人工确认原路退款';
        }
        $bills = ShopUserBill::where('scene', 'order_refund')->where('type', 1)->where('relation_id', $order['id'])
            ->field('user_id,amount')->limit(2)->select()->toArray();
        return count($bills) === 1 && intval($bills[0]['user_id']) === intval($order['user_id'])
            && ShopService::toFen($bills[0]['amount']) === ShopService::toFen($refund['amount'])
            ? '余额退款流水与退款金额一致' : '余额退款流水异常，需人工核对';
    }
}
