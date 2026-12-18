<?php

namespace app\common\model;

/**
 * 店铺ShopOrderLatePay 模型：订单关闭/退款后仍到账的成功支付对账记录
 * 前台回调（app/api）与后台（shop.order）共用，字段定义见 update.sql / install/install.sql
 */
class ShopOrderLatePay extends CommonModel
{
    /**
     * 数据表名（不含前缀，前缀由数据库配置自动拼接）
     */
    protected $name = 'shop_order_latepay';
}
