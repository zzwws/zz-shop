<?php

namespace app\common\model;

/**
 * 店铺ShopUserCoupon 模型（会员个人优惠券：共享券的定向授权层）
 * 核销仍走 zz_shop_coupon 的次数模型；本表只记录"谁被授权、是否已用"。
 */
class ShopUserCoupon extends CommonModel
{
    /** 数据表名（不含前缀，前缀由数据库配置自动拼接） */
    protected $name = 'shop_user_coupon';
}
