<?php

namespace app\common\service;

use app\common\model\ShopCoupon;
use app\common\model\ShopUser;
use app\common\model\ShopUserCoupon;
use think\facade\Db;

/** 专属券归属由券表标志决定，不因持有记录缺失而回退成共享券。 */
class ShopUserCouponService
{
    /** 存量库未追加字段时只支持共享券；结构查询失败不能当成旧库。 */
    public static function supported(): bool
    {
        // 必须直接读取当前结构；常驻进程/缓存不能长期记住迁移前的缺列状态。
        $table = Db::name('shop_coupon')->getTable();
        $rows = Db::query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . "` WHERE Field = 'is_personal'", [], true);
        return count($rows) === 1;
    }

    /** 只控制新发券；关闭后已有专属券仍必须验证归属。 */
    public static function grantEnabled(): bool
    {
        // 默认不发新券；运维完成全节点更新与验收后才显式开启。
        return filter_var(env('zz.personal_coupon_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** 发券与下单共用券行锁；有未归还用量的共享券不能改成专属券。 */
    public static function grant(int $couponId, array $usernames): array
    {
        // 部署前必须确认所有节点均已升级；只在操作员显式开启后允许发券。
        if (!self::grantEnabled()) {
            throw new \DomainException('会员专属优惠券功能尚未开放');
        }
        if (!self::supported()) throw new \DomainException('请先完成会员专属优惠券数据库升级');
        return self::grantLocked($couponId, $usernames);
    }

    /** 券行锁内提交授权；供发券入口复用，事务失败则用途标志和全部授权一起回滚。 */
    private static function grantLocked(int $couponId, array $usernames): array
    {
        return Db::transaction(function () use ($couponId, $usernames) {
            $coupon = ShopCoupon::field('id,status,expire_time,is_personal,life,use_life')->where('id', $couponId)->lock(true)->find();
            if (!$coupon) throw new \DomainException('优惠券不存在');
            if ((int)$coupon['status'] !== 1 || ($coupon['expire_time'] && (int)$coupon['expire_time'] <= time())
                || (int)$coupon['use_life'] >= (int)$coupon['life']) {
                throw new \DomainException('停用、过期或用尽的优惠券不能发放');
            }
            // 已占用的共享券不能转换，防止待支付订单关单时错误释放专属券。
            if (!(int)$coupon['is_personal'] && (int)$coupon['use_life'] > 0) {
                throw new \DomainException('已有订单使用的共享券不能转为专属券，请生成新券');
            }
            // 管理员传入同一会员的不同大小写时只发一次，避免批量插入唯一键冲突。
            $usernames = array_values(array_unique(array_map(static fn($name) => strtolower(trim($name)), $usernames)));
            $members = ShopUser::field('id,username')->where('username', 'in', $usernames)->where('status', 1)->select();
            $memberIds = [];
            foreach ($members as $member) $memberIds[strtolower($member['username'])] = (int)$member['id'];
            $result = ['granted' => [], 'skipped' => [], 'missing' => []];
            $inserts = [];
            $now = time();
            foreach ($usernames as $name) {
                $userId = $memberIds[$name] ?? 0;
                if (!$userId) {
                    $result['missing'][] = $name;
                } elseif (ShopUserCoupon::field('id')->where('coupon_id', $couponId)->where('user_id', $userId)->lock(true)->find()) {
                    $result['skipped'][] = $name;
                } else {
                    $inserts[] = ['coupon_id' => $couponId, 'user_id' => $userId, 'create_time' => $now, 'update_time' => $now];
                    $result['granted'][] = $name;
                }
            }
            // 没有成功发放时不改变券的用途，避免输错用户名导致旧券停用。
            if ($inserts) {
                ShopCoupon::where('id', $couponId)->update(['is_personal' => 1, 'update_time' => $now]);
                (new ShopUserCoupon())->insertAll($inserts);
            }
            return $result;
        });
    }

    /** 更新券时持有与发放、核销共用的行锁；已占用次数不得被编辑覆盖。 */
    public static function updateCoupon(int $couponId, array $data): void
    {
        Db::transaction(function () use ($couponId, $data) {
            $coupon = ShopCoupon::field('id,use_life')->where('id', $couponId)->lock(true)->find();
            if (!$coupon) throw new \DomainException('优惠券不存在');
            if ($data['life'] < (int)$coupon['use_life']) throw new \DomainException('总次数不能小于已使用次数');
            $coupon->save($data);
        });
    }

    /** 删除未占用的券及授权；先锁券再操作授权，顺序和发券相同。 */
    public static function deleteCoupons(array $ids): int
    {
        return Db::transaction(function () use ($ids) {
            $coupons = ShopCoupon::field('id,use_life')->where('id', 'in', $ids)->order('id', 'asc')->lock(true)->select();
            foreach ($coupons as $coupon) {
                if ((int)$coupon['use_life'] > 0) throw new \DomainException('已被订单使用的优惠券不能删除');
            }
            $lockedIds = array_column($coupons->toArray(), 'id');
            if (!$lockedIds) return 0;
            if (self::supported()) {
                ShopUserCoupon::where('coupon_id', 'in', $lockedIds)->delete();
            }
            return (int)ShopCoupon::where('id', 'in', $lockedIds)->delete();
        });
    }

    /** 正式下单必须使用当前读，避免事务较早建立的快照遗漏最新授权。 */
    public static function requireHolder(int $couponId, int $userId, bool $lock): int
    {
        $holder = $userId > 0 ? ShopUserCoupon::field('id,status')->where('coupon_id', $couponId)
            ->where('user_id', $userId)->lock($lock)->find() : null;
        if (!$holder) throw new \DomainException('该优惠券为定向发放，仅持有人可使用');
        if ((int)$holder['status'] !== 0) throw new \DomainException('你已使用过该优惠券');
        return (int)$holder['id'];
    }

    /** 券次数和个人券占用在同一建单事务提交；状态意外变更则撤销整单。 */
    public static function reserve(int $holderId, int $orderId): void
    {
        $now = time();
        if (!ShopUserCoupon::where('id', $holderId)->where('status', 0)
            ->update(['status' => 1, 'order_id' => $orderId, 'use_time' => $now, 'update_time' => $now])) {
            throw new \DomainException('该优惠券已被使用');
        }
    }

    /** 只归还本次关闭的待支付订单所占的券，历史订单不能释放其他订单。 */
    public static function release(int $couponId, int $userId, int $orderId): void
    {
        $updated = ShopUserCoupon::where('coupon_id', $couponId)->where('user_id', $userId)->where('order_id', $orderId)->where('status', 1)
            ->update(['status' => 0, 'order_id' => 0, 'use_time' => null, 'update_time' => time()]);
        if (!$updated) throw new \RuntimeException('个人券占用记录异常，关单已回滚');
    }
}
