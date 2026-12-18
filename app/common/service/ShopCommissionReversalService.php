<?php

namespace app\common\service;

use app\common\model\ShopUser;
use app\common\model\ShopUserBill;
use think\facade\Db;

/**
 * 推广佣金冲销：订单实退完成时按原佣金流水与金额幂等扣回。
 *
 * 设计要点：
 *  - 幂等：zz_shop_commission_reversal 以 order_id 唯一索引兜底，一单最多一条冲销记录；
 *    重复退款、支付回调重试都不会二次扣款。
 *  - 冲销口径：以原佣金流水（scene=commission、relation_id=订单ID）的会员与金额为准，
 *    不按当前等级比例重算——退款时等级可能已变化，重算会多扣或少扣。
 *  - 凭证异常不静默：订单 rebate>0 却查不到佣金流水、或同一订单存在多笔佣金流水时，
 *    无法确定应扣谁、扣多少，此时只登记待人工审计记录（不自动扣款），由运营核对后
 *    人工核销或据实处理，避免"看起来冲销了、实际没扣"。
 *  - 余额不足：绝不扣成负数，也绝不因为佣金退不回来就回滚已发生的外部退款。此时记录挂账
 *    （status=0 待追偿），由后台重试或人工核销，全程留痕可审计。
 *  - 锁序（全模块唯一顺序：订单行 -> 会员钱包行 -> 冲销记录行）：
 *    调用方在退款事务内已持有订单行锁；本模块对已知 parent_id 的路径先锁定对应会员
 *    钱包行，再创建/复核冲销记录，与提现（会员行锁内做待追偿检查）及余额支付共用同一
 *    把会员行锁，任何路径都不会出现"冲销记录 -> 会员"的反向等待。
 *  - 提现对待追偿的判定用普通当前读：待追偿记录只在持会员锁的事务里创建，未持锁的
 *    并发插入不会先于会员锁持有者提交，因此读到的状态不会早于本事务视角，无需 lock 查。
 *
 * 调用方须在退款事务内调用，且此时已持有订单行锁（与 ShopOrderRefundService 的锁顺序一致）。
 */
class ShopCommissionReversalService
{
    /** 冲销状态：0待追偿/待人工审计 1已冲销 2人工核销 */
    const STATUS_PENDING = 0;
    const STATUS_DONE = 1;
    const STATUS_WRITTEN_OFF = 2;

    /** 触发点：0余额退款立即冲销，1平台退款确认时冲销 */
    const SOURCE_BALANCE = 0;
    const SOURCE_GATEWAY = 1;

    /** 列表与详情共用的显式字段，避免未使用 cache 的查询读取整行。 */
    const FIELDS = 'id,order_id,trade_no,buyer_id,parent_id,bill_id,amount,source,status,admin_id,handled_at,note,create_time';

    /**
     * 读取某订单的佣金冲销记录（后台订单详情用）
     * @param int $orderId 订单ID
     * @return array|null 冲销记录；未冲销过返回 null
     */
    public static function ofOrder(int $orderId): ?array
    {
        $row = Db::name('shop_commission_reversal')->field(self::FIELDS)
            ->where('order_id', $orderId)->find();
        return $row ?: null;
    }

    /**
     * 读取订单对应的全部佣金流水（正常只有一条；多笔说明历史数据异常）
     * @param int $orderId 订单ID
     * @return array 佣金流水行，按入账顺序
     */
    public static function originBills(int $orderId): array
    {
        return ShopUserBill::field('id,user_id,amount,type,scene')
            ->where('scene', 'commission')->where('type', 1)->where('relation_id', $orderId)
            ->order('id', 'asc')->limit(10)->select()->toArray();
    }

    /**
     * 订单实退完成时冲销佣金（幂等）。调用方必须���持有订单行锁并在同一事务内。
     * @param array $order 订单行（id/trade_no/user_id/from/rebate）
     * @param int $source 触发点：SOURCE_BALANCE / SOURCE_GATEWAY
     * @param int $adminId 操作管理员ID（平台退款确认时有值，余额退款也传操作人）
     * @return array|null 冲销记录行；该订单已冲销过返回 null
     */
    public static function reverse(array $order, int $source, int $adminId = 0): ?array
    {
        $orderId = intval($order['id']);
        if (self::ofOrder($orderId)) {
            // 已冲销过：无论上次成功、挂账还是待审计，都不重复创建，等待后台重试或核销。
            return null;
        }
        $bills = self::originBills($orderId);

        // 先确定收款会员（parent_id），确定后立刻锁定其钱包行——所有创建路径统一在
        // 会员锁内插入记录，保证 全模块 锁序恒为 订单行 -> 会员 -> 冲销记录。
        $parentId = 0;
        $amountFen = 0;
        $note = '';
        if (!$bills) {
            // 订单标注了佣金却查不到佣金流水：无法确定收款人，只留审计记录，不猜着扣款。
            $rebateFen = ShopService::toFen($order['rebate'] ?? 0);
            if (intval($order['from'] ?? 0) <= 0 || $rebateFen <= 0) {
                return null;
            }
            $parentId = intval($order['from']);
            $amountFen = $rebateFen;
            $note = '订单标记有佣金但未找到佣金流水，需人工核对';
        } elseif (count($bills) > 1) {
            // 历史重复佣金：金额与收款人需人工确认，系统只登记不扣款，避免扣错人。
            // bill_id 保持 0，表示凭证不唯一；retry 会据此拒绝自动扣款，只能人工核销。
            $parentId = intval($bills[0]['user_id']);
            $totalFen = 0;
            foreach ($bills as $bill) {
                $totalFen += ShopService::toFen($bill['amount']);
            }
            $amountFen = $totalFen;
            $note = '存在 ' . count($bills) . ' 笔佣金流水，需人工核对';
        } else {
            $amountFen = ShopService::toFen($bills[0]['amount']);
            if ($amountFen <= 0) {
                return null;
            }
            $parentId = intval($bills[0]['user_id']);
        }

        $now = time();
        $record = [
            'order_id' => $orderId,
            'trade_no' => (string)($order['trade_no'] ?? ''),
            'buyer_id' => intval($order['user_id'] ?? 0),
            'parent_id' => $parentId,
            'bill_id' => $bills && count($bills) === 1 ? intval($bills[0]['id']) : 0,
            'amount' => ShopService::fenToYuan($amountFen),
            'source' => $source,
            'status' => self::STATUS_PENDING,
            'admin_id' => 0,
            'handled_at' => 0,
            'note' => $note,
            'create_time' => $now,
            'update_time' => $now,
        ];

        // 会员锁内创建记录：若会员已删除（锁不到行），仅登记 parent_id 供人工审计。
        $parentRow = ShopUser::field('id,status,balance')->where('id', $parentId)->lock(true)->find();
        $parent = $parentRow ? $parentRow->toArray() : null;
        if (!$parent) {
            $record['note'] = $note !== '' ? $note : '推广人不存在，需人工核销';
            $id = Db::name('shop_commission_reversal')->insertGetId($record);
            return Db::name('shop_commission_reversal')->field(self::FIELDS)->where('id', $id)->find();
        }
        // 唯一索引兜底并发：同订单第二个请求插入失败即视为已处理，不重复登记。
        $id = Db::name('shop_commission_reversal')->insertGetId($record);
        if ($note === '') {
            // 凭证正常的路径在持会员锁时立刻尝试扣款；余额不足只挂账，不回滚外部退款。
            self::settleLocked($id, $amountFen, $parent, (string)$order['trade_no'], $orderId, $adminId, $source);
        }
        return Db::name('shop_commission_reversal')->field(self::FIELDS)->where('id', $id)->find();
    }

    /**
     * 后台重试待追偿的冲销记录：余额已足够时扣回，否则继续挂账。
     * 锁序与退款链路一致：先锁会员钱包行，再在锁内复核冲销记录状态。
     * @param int $id 冲销记录ID
     * @param int $adminId 操作管理员ID
     * @return string 处理结果提示
     * @throws \DomainException 记录不存在、不在待追偿状态或凭证本身待审计
     */
    public static function retry(int $id, int $adminId): string
    {
        // 先不加锁快速校验，避免把无效请求带进事务；真正的状态复核在会员行锁之后。
        $row = Db::name('shop_commission_reversal')->field(self::FIELDS)->where('id', $id)->find();
        if (!$row) {
            throw new \DomainException('佣金冲销记录不存在');
        }
        if (intval($row['status']) !== self::STATUS_PENDING) {
            throw new \DomainException('该佣金冲销记录已处理，无需重试');
        }
        // bill_id=0 表示凭证异常（缺流水或多笔流水），不能凭猜测自动扣款。
        if (intval($row['bill_id']) <= 0) {
            throw new \DomainException('该记录佣金凭证异常，请核对后人工核销');
        }
        return Db::transaction(function () use ($id, $adminId, $row) {
            // 先锁会员钱包行（与提现、余额支付同一把锁），再复核记录状态，杜绝反向等待。
            $parentRow = ShopUser::field('id,status,balance')->where('id', intval($row['parent_id']))->lock(true)->find();
            $parent = $parentRow ? $parentRow->toArray() : null;
            $record = Db::name('shop_commission_reversal')->field('id,status,bill_id,amount')
                ->where('id', $id)->lock(true)->find();
            if (!$record || intval($record['status']) !== self::STATUS_PENDING || intval($record['bill_id']) <= 0) {
                return '该佣金冲销记录已处理或凭证状态已变化，请刷新查看';
            }
            if (!$parent) {
                Db::name('shop_commission_reversal')->where('id', $id)->update([
                    'note' => '推广人不存在，需人工核销',
                    'update_time' => time(),
                ]);
                return '推广人不存在，已转为待人工核销';
            }
            $done = self::settleLocked(
                $id,
                ShopService::toFen($record['amount']),
                $parent,
                (string)$row['trade_no'],
                (int)$row['order_id'],
                $adminId,
                intval($row['source'])
            );
            return $done ? '佣金已成功冲销' : '推广人余额仍不足，继续保持待追偿';
        });
    }

    /**
     * 后台人工核销待追偿记录：确属无法追回时按审计口径销账，不制造负余额。
     * 锁序与全局一致：先锁会员钱包行，再锁冲销记录行。
     * @param int $id 冲销记录ID
     * @param int $adminId 操作管理员ID
     * @param string $note 核销说明（必填，留痕）
     * @return void
     * @throws \DomainException 参数或状态非法
     */
    public static function writeOff(int $id, int $adminId, string $note): void
    {
        $note = trim($note);
        if ($adminId <= 0 || $note === '' || mb_strlen($note) > 200) {
            throw new \DomainException('请填写200字以内的人工核销说明');
        }
        Db::transaction(function () use ($id, $adminId, $note) {
            // 先按记录定位收款会员并锁其钱包行；会员缺失时跳过钱包锁直接锁记录。
            $record = Db::name('shop_commission_reversal')->field('id,parent_id,status')->where('id', $id)->find();
            if (!$record) {
                throw new \DomainException('佣金冲销记录不存在');
            }
            if (intval($record['parent_id']) > 0) {
                ShopUser::field('id')->where('id', intval($record['parent_id']))->lock(true)->find();
            }
            $locked = Db::name('shop_commission_reversal')->field('id,status')->where('id', $id)->lock(true)->find();
            if (!$locked || intval($locked['status']) !== self::STATUS_PENDING) {
                throw new \DomainException('该佣金冲销记录已处理，无需核销');
            }
            $now = time();
            Db::name('shop_commission_reversal')->where('id', $id)->update([
                'status' => self::STATUS_WRITTEN_OFF,
                'admin_id' => $adminId,
                'handled_at' => $now,
                'note' => $note,
                'update_time' => $now,
            ]);
        });
    }

    /**
     * 是否存在待追偿/待审计的佣金冲销记录（提现前置校验用）
     * 用普通当前读即可：待追偿记录只在持会员锁的事务里创建，并发事务不可能先于
     * 当前持锁者提交，因此读到的计数不会遗漏"即将出现"的记录，无需 lock 查。
     * @param int $userId 会员ID
     * @return int 待处理记录数
     */
    public static function pendingCountOf(int $userId): int
    {
        return intval(Db::name('shop_commission_reversal')->where('parent_id', $userId)
            ->where('status', self::STATUS_PENDING)->count());
    }

    /**
     * 在已持有会员钱包行锁的前提下扣款并落定冲销结果（供 reverse/retry 复用）。
     * 余额不足只更新说明、保持待追偿，不抛异常、不回滚外部退款。
     * @param int $id 冲销记录ID
     * @param int $amountFen 冲销金额（分）
     * @param array $parent 已加锁的会员行（id/status/balance）
     * @param string $tradeNo 订单号（流水说明用）
     * @param int $orderId 订单ID（流水关联用）
     * @param int $adminId 操作管理员ID
     * @param int $source 触发点
     * @return bool 是否已扣回
     */
    private static function settleLocked(int $id, int $amountFen, array $parent, string $tradeNo, int $orderId, int $adminId, int $source): bool
    {
        if (intval($parent['status']) !== 1) {
            Db::name('shop_commission_reversal')->where('id', $id)->update([
                'note' => '推广人已禁用，需人工核销',
                'update_time' => time(),
            ]);
            return false;
        }
        if (ShopService::toFen($parent['balance']) < $amountFen) {
            Db::name('shop_commission_reversal')->where('id', $id)->update([
                'note' => '推广人余额不足，待追偿',
                'update_time' => time(),
            ]);
            return false;
        }
        // 已持锁且余额充足，changeBalance 复用同一写入口，不会再触发余额不足分支。
        ShopUserService::changeBalance(
            intval($parent['id']),
            $amountFen,
            0,
            'commission_reversal',
            '订单退款冲销佣金[' . $tradeNo . ']',
            $orderId
        );
        Db::name('shop_commission_reversal')->where('id', $id)->update([
            'status' => self::STATUS_DONE,
            'admin_id' => $adminId > 0 ? $adminId : 0,
            'handled_at' => time(),
            'note' => $source === self::SOURCE_BALANCE ? '余额退款时自动冲销' : '平台退款确认时自动冲销',
            'update_time' => time(),
        ]);
        return true;
    }
}
