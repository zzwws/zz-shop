<?php

namespace app\common\model;

/**
 * 店铺商品规格（SKU）模型
 * price 语义：-1 跟随商品价格链；>=0 规格一口价（仍吃会员等级折扣，秒杀价保持最高优先）
 */
class ShopCommoditySku extends CommonModel
{
    protected $name = 'shop_commodity_sku';
}
