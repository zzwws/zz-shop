<?php

namespace app\common\model;

/**
 * 店铺ShopTicketMessage 模型
 * 前台API（app/api）与后台管理（shop.*控制器）共用，字段定义见 update.sql / install/install.sql
 * 本表只有 create_time 列，CommonModel 的自动时间戳会同时写 update_time 而表无此列，
 * 故只启用 createTime 禁用 updateTime，避免写入时 "Unknown column 'update_time'" 失败
 */
class ShopTicketMessage extends CommonModel
{
    /**
     * 数据表名（不含前缀，前缀由数据库配置自动拼接）
     */
    protected $name = 'shop_ticket_message';

    /**
     * 本表无 update_time 列，禁用自动更新时间戳（只保留 create_time 自动写入）
     */
    protected $updateTime = false;
}
