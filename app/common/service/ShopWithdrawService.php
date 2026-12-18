<?php

namespace app\common\service;

use app\common\model\ShopUser;
use app\common\model\ShopWithdraw;
use think\facade\Db;

/**
 * 店铺提现服务：申请时扣除余额，驳回时原路退回。
 * 扣款、申请和流水始终在同一事务，避免余额和单据不一致。
 */
class ShopWithdrawService
{
    /** 收款方式：0支付宝 1微信 2USDT */
    const TYPE_ALIPAY = 0;
    const TYPE_WECHAT = 1;
    const TYPE_USDT = 2;

    /** 复核登录密码及已绑定的动态码，再按整数分扣款和建单。 */
    public static function apply(array $user, float $amount, int $type, string $account, string $password, string $totpCode = ''): array
    {
        if ((int)get_setting('shop_withdraw_enable') !== 1) throw new \DomainException('当前站点未开放提现');
        $allowedTypes = array_map('trim', explode(',', (string)get_setting('shop_withdraw_types')));
        if (!in_array((string)$type, $allowedTypes, true)) throw new \DomainException('该收款方式未开放');
        if (!is_finite($amount) || $amount <= 0) throw new \DomainException('请输入正确的提现金额');
        $min = (float)get_setting('shop_withdraw_min');
        if ($amount < $min) throw new \DomainException('单笔提现最低' . $min . '元');
        $account = trim($account);
        if ($account === '' || mb_strlen($account) > 128) throw new \DomainException('请填写有效的收款账号');
        $amountFen = ShopService::toFen($amount);
        $feeFen = (int)round($amountFen * (float)get_setting('shop_withdraw_fee') / 100);
        $realFen = $amountFen - $feeFen;
        if ($realFen <= 0) throw new \DomainException('提现金额过低，扣除手续费后不足0.01元');

        $userId = (int)$user['id'];
        $result = Db::transaction(function () use ($userId, $password, $totpCode, $amountFen, $feeFen, $realFen, $type, $account) {
            // 先锁会员，再复核会话及凭据，防止并发撤销、改密和提现交错。
            $lockedUser = ShopUser::field('password,status,balance,withdraw_pwd_fail_count,withdraw_pwd_lock_until')
                ->where('id', $userId)->lock(true)->find();
            if (!$lockedUser || (int)$lockedUser['status'] !== 1) throw new \DomainException('会员状态异常');
            ShopSessionService::requireActiveLocked($userId);
            $now = time();
            $lockedUntil = (int)$lockedUser['withdraw_pwd_lock_until'];
            if ($lockedUntil > $now) throw new \DomainException('密码验证次数过多，请稍后再试');
            if ($password === '' || !password_verify($password, $lockedUser['password'])) {
                $failCount = $lockedUntil > 0 ? 1 : (int)$lockedUser['withdraw_pwd_fail_count'] + 1;
                ShopUser::where('id', $userId)->update([
                    'withdraw_pwd_fail_count' => $failCount,
                    'withdraw_pwd_lock_until' => $failCount >= 5 ? $now + 600 : 0,
                ]);
                return ['password_error' => true];
            }
            ShopUser::where('id', $userId)->update(['withdraw_pwd_fail_count' => 0, 'withdraw_pwd_lock_until' => 0]);
            $verification = ShopTotpService::checkLocked($userId, $totpCode);
            if ($verification !== 0) return ['verification' => $verification];

            // 消费动态码、待审检查、建单和扣款一起提交；资金失败会回滚动态码消费。
            if (ShopWithdraw::field('id')->where('user_id', $userId)->where('status', 0)->lock(true)->find()) {
                throw new \DomainException('您有处理中的提现申请，请等待审核完成');
            }
            // 有未冲销佣金（退款后余额不足挂账）时先禁止提现，避免"该扣的佣金被提走"。
            // 本检查只读且已在会员行锁内，锁序仍为 会员 -> 提现单，与佣金冲销一致，不引入反向锁。
            // TODO 待追偿超过约定期限仍无法扣回的，需运维按后台佣金冲销列表统一复核后人工核销。
            if (ShopCommissionReversalService::pendingCountOf($userId) > 0) {
                throw new \DomainException('您有退款后待冲销的推广佣金，暂不能提现，请联系客服处理');
            }
            if ($amountFen > ShopService::toFen($lockedUser['balance'])) throw new \DomainException('余额不足');
            $tradeNo = ShopService::withdrawNo();
            $withdraw = ShopWithdraw::create([
                'trade_no' => $tradeNo, 'user_id' => $userId,
                'amount' => ShopService::fenToYuan($amountFen), 'fee' => ShopService::fenToYuan($feeFen),
                'real_amount' => ShopService::fenToYuan($realFen), 'type' => $type, 'account' => $account,
                'status' => 0, 'create_time' => $now, 'update_time' => $now,
            ]);
            ShopUserService::changeBalance($userId, $amountFen, 0, 'withdraw', '提现申请[' . $tradeNo . ']', (int)$withdraw['id']);
            return ['withdraw' => $withdraw->toArray()];
        });
        // 提交事务后才报告凭据失败，保证失败计数真实生效。
        if (!empty($result['password_error'])) throw new \DomainException('当前密码错误');
        ShopTotpService::reject($result['verification'] ?? 0);
        return $result['withdraw'];
    }

    /** 后台确认打款，避免已退款的申请被覆盖为已打款。 */
    public static function approve(int $id, string $message = ''): void
    {
        $changed = ShopWithdraw::where('id', $id)->where('status', 0)->update([
            'status' => 1,
            'message' => mb_substr($message, 0, 128),
            'update_time' => time(),
        ]);
        if (!$changed) {
            throw new \Exception('该提现单不是处理中状态');
        }
    }

    /** 后台驳回与余额原路退回共用事务，避免退款和单据状态不一致。 */
    public static function reject(int $id, string $message = ''): void
    {
        Db::startTrans();
        try {
            $row = ShopWithdraw::field('id,user_id,status,amount,trade_no')->where('id', $id)->lock(true)->find();
            if (!$row || intval($row['status']) !== 0) {
                throw new \Exception('该提现单不是处理中状态');
            }
            ShopWithdraw::where('id', $id)->update([
                'status' => 2,
                'message' => mb_substr($message ?: '不符合提现要求', 0, 128),
                'update_time' => time(),
            ]);
            ShopUserService::changeBalance(
                intval($row['user_id']),
                ShopService::toFen($row['amount']),
                1,
                'withdraw_refund',
                '提现驳回退回[' . $row['trade_no'] . ']',
                intval($row['id'])
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new \Exception($e->getMessage());
        }
    }

    /** 使用同一收款方式名称映射，保证后台和会员端口径一致。 */
    public static function typeName(int $type): string
    {
        return [self::TYPE_ALIPAY => '支付宝', self::TYPE_WECHAT => '微信', self::TYPE_USDT => 'USDT'][$type] ?? '未知';
    }
}
