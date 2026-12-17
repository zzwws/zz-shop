<?php

namespace app\common\model;

/**
 * 店铺ShopCommodity 模型
 * 前台API（app/api）与后台管理（shop.*控制器）共用，字段定义见 update.sql / install/install.sql
 */
class ShopCommodity extends CommonModel
{
    /**
     * 数据表名（不含前缀，前缀由数据库配置自动拼接）
     */
    protected $name = 'shop_commodity';

    /**
     * JSON字段自动编解码
     */
    protected $json = ['level_price', 'wholesale', 'tags'];

    /**
     * JSON解码为PHP数组（而非stdClass）
     */
    protected $jsonAssoc = true;
}
