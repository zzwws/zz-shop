<?php

namespace app\common\model;

/**
 * 店铺ShopUserRecharge 模型
 * 前台API（app/api）与后台管理（shop.*控制器）共用，字段定义见 update.sql / install/install.sql
 */
class ShopUserRecharge extends CommonModel
{
    /**
     * 数据表名（不含前缀，前缀由数据库配置自动拼接）
     */
    protected $name = 'shop_user_recharge';
}
