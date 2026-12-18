<?php

namespace app\common\model;

/**
 * 店铺ShopCommissionReversal 模型：订单实退完成后的推广佣金冲销记录
 * 每笔订单最多一条，字段定义见 update.sql / install/install.sql
 */
class ShopCommissionReversal extends CommonModel
{
    /**
     * 数据表名（不含前缀，前缀由数据库配置自动拼接）
     */
    protected $name = 'shop_commission_reversal';
}
