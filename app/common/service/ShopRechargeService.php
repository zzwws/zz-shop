<?php

namespace app\common\service;

use app\common\model\ShopUserRecharge;
use think\facade\Db;

/**
 * 店铺余额充值服务：建充值单 -> 在线支付 -> 回调入账
 * 到账金额 = 充值本金 + 充值赠送（手续费不进余额）；充值本金与赠送均计入成长值驱动升级
 */
class ShopRechargeService
{
    /**
     * 创建充值单并返回支付跳转地址（仅在线支付）
     * @param array $user 会员行
     * @param float $amount 充值金额（元）
     * @param int $payId 支付方式ID（必须为在线支付）
     * @return array ['recharge'=>充值单行, 'pay'=>['type'=>'url','url'=>...]]
     * @throws \Exception
     */
    public static function create(array $user, float $amount, int $payId): array
    {
        $min = floatval(get_setting('shop_recharge_min'));
        $max = floatval(get_setting('shop_recharge_max'));
        if ($amount <= 0) {
            throw new \Exception('请输入正确的充值金额');
        }
        if ($min > 0 && $amount < $min) {
            throw new \Exception('单笔充值最低' . $min . '元');
        }
        if ($max > 0 && $amount > $max) {
            throw new \Exception('单笔充值最高' . $max . '元');
        }
        $pay = ShopPayService::payOf($payId);
        if (intval($pay['type']) !== 1) {
            throw new \Exception('充值仅支持在线支付');
        }

        $amountFen = ShopService::toFen($amount);
        $feeFen = ShopPayService::feeFen($pay, $amountFen);
        $recharge = ShopUserRecharge::create([
            'trade_no' => self::uniqueTradeNo(),
            'user_id' => intval($user['id']),
            'amount' => ShopService::fenToYuan($amountFen),
            'pay_id' => intval($pay['id']),
            'pay_name' => $pay['name'],
            'pay_cost' => ShopService::fenToYuan($feeFen),
            'pay_amount' => ShopService::fenToYuan($amountFen + $feeFen),
            'status' => 0,
            'ip' => get_real_ip(true),
            'create_time' => time(),
            'update_time' => time(),
        ]);
        $payResult = ShopPayService::submit($pay, $recharge->toArray(), $user);
        return ['recharge' => $recharge->toArray(), 'pay' => $payResult];
    }

    /**
     * 【充值回调入账】幂等：状态非未支付直接返回
     * 行锁内复核关键快照（渠道、平台流水、应付金额），不信任验签前的读快照：
     * 支付方式被改绑、充值单被并发处理时，以锁内数据为准，避免把余额记到错误渠道。
     * @param array $recharge 充值单行（需含 id/pay_id/pay_amount）
     * @param string $payTradeNo 支付平台流水号
     * @throws \Exception
     */
    public static function markPaid(array $recharge, string $payTradeNo = ''): void
    {
        // 与网关入口同一归一化规则：只去首尾空白并校验长度，超长拒绝而不是截断后入账。
        $payTradeNo = ShopPayService::normalizeTradeNo($payTradeNo);
        Db::startTrans();
        try {
            $row = ShopUserRecharge::field('id,user_id,trade_no,amount,pay_id,pay_amount,pay_trade_no,status')
                ->lock(true)->find($recharge['id']);
            if (!$row) {
                throw new \Exception('充值单不存在');
            }
            // 锁内复核：回调渠道必须等于建单绑定的渠道，金额必须等于锁内快照。
            if (intval($row['pay_id']) !== intval($recharge['pay_id'] ?? $row['pay_id'])) {
                throw new \Exception('回调渠道与充值单不符');
            }
            if (ShopService::toFen($row['pay_amount']) !== ShopService::toFen($recharge['pay_amount'] ?? $row['pay_amount'])) {
                throw new \Exception('回调金额与充值单不符');
            }
            if (intval($row['status']) !== 0) {
                // 已入账：只接受同一笔平台流水的重复通知，其他情况说明存在异常到账。
                if (trim((string)$row['pay_trade_no']) !== $payTradeNo) {
                    throw new \Exception('充值单已支付且平台流水不一致，请人工核对');
                }
                Db::commit();
                return;
            }
            $amountFen = ShopService::toFen($row['amount']);
            $giftFen = self::giftFen($amountFen);
            ShopUserRecharge::where('id', $row['id'])->update([
                'status' => 1,
                'gift' => ShopService::fenToYuan($giftFen),
                'pay_time' => time(),
                'pay_trade_no' => $payTradeNo,
                'update_time' => time(),
            ]);
            // 本金与赠送分两笔流水入账，审计口径与参考实现一致；手续费不进余额
            ShopUserService::changeBalance(intval($row['user_id']), $amountFen, 1, 'recharge', '充值[' . $row['trade_no'] . ']', intval($row['id']));
            if ($giftFen > 0) {
                ShopUserService::changeBalance(intval($row['user_id']), $giftFen, 1, 'gift', '充值赠送[' . $row['trade_no'] . ']', intval($row['id']));
            }
            // 成长值=本金+赠送（与消费共同驱动会员等级）
            ShopUserService::addTotalRecharge(intval($row['user_id']), $amountFen + $giftFen);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new \Exception('充值入账失败：' . $e->getMessage());
        }
    }

    /**
     * 充值赠送金额（分）：后台多行配置 "充值金额-赠送金额"，每行一档，取满足的最高档
     * 配置示例：100-10（充100送10元）、500-60
     * @param int $amountFen 充值本金（分）
     * @return int
     */
    protected static function giftFen(int $amountFen): int
    {
        $config = trim((string)get_setting('shop_recharge_welfare'));
        if ($config === '') {
            return 0;
        }
        $best = 0;
        foreach (preg_split('/[\r\n]+/', $config) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '-') === false) {
                continue;
            }
            [$amount, $gift] = array_map('trim', explode('-', $line, 2));
            $amountFenTier = ShopService::toFen($amount);
            $giftFenTier = ShopService::toFen($gift);
            if ($amountFenTier > 0 && $giftFenTier > 0 && $amountFen >= $amountFenTier && $giftFenTier > $best) {
                $best = $giftFenTier;
            }
        }
        return $best;
    }

    /**
     * 不重复的充值单号（撞号重试，唯一索引兜底）
     * @return string
     */
    protected static function uniqueTradeNo(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $no = ShopService::tradeNo();
            if (!ShopUserRecharge::where('trade_no', $no)->count()) {
                return $no;
            }
        }
        throw new \Exception('充值单号生成失败，请重试');
    }
}
