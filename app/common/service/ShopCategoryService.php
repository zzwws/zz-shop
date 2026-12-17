<?php

namespace app\common\service;

use app\common\model\ShopCategory;
use think\facade\Db;

/** 两级目录的显示范围与可售范围分开：隐藏只影响发现入口，停用同时禁止直达和新购。 */
class ShopCategoryService
{
    /** 存量站可先部署代码；旧表仍可使用批量操作，但不能假装已保存隐藏设置。 */
    public static function supportsHidden(): bool
    {
        $table = Db::name('shop_category')->getTable();
        // 同步读取真实结构和刷新 ORM 字段清单。仅探测列而不刷新时，迁移前的旧连接会静默丢弃新字段。
        $schema = Db::connect()->getSchemaInfo($table, true);
        return isset($schema['type']['hidden']);
    }

    /**
     * 首页只列公开分类。明确指定分类时只放行该分类及其未单独隐藏的子级，
     * 不把其他隐藏分类带进响应。先排除停用或缺失的上级，避免子级绕过上级状态。
     */
    public static function catalog(int $categoryId = 0): array
    {
        $hasHidden = self::supportsHidden();
        $fields = $categoryId ? 'id,pid,name' : 'id,pid,name,icon,sort';
        $rows = ShopCategory::field($fields . ($hasHidden ? ',hidden' : ''))->where('status', 1)
            ->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        $tops = [];
        foreach ($rows as $row) {
            if ((int)$row['pid'] === 0) {
                $tops[(int)$row['id']] = $row;
            }
        }
        $visible = [];
        foreach ($rows as $row) {
            $pid = (int)$row['pid'];
            $id = (int)$row['id'];
            if ($pid && !isset($tops[$pid])) {
                continue;
            }
            if ($categoryId === 0) {
                if (!empty($row['hidden']) || !empty($tops[$pid]['hidden'])) {
                    continue;
                }
            } elseif ($id !== $categoryId && ($pid !== $categoryId || !empty($row['hidden']))) {
                continue;
            }
            unset($row['hidden']);
            $visible[$id] = $row;
        }
        return $visible;
    }

    /** 商品详情、报价、建单共用。旧的无分类商品仍可售，建单事务用共享锁复核分类状态。 */
    public static function allowsPurchase(int $categoryId, bool $lock = false): bool
    {
        if ($categoryId === 0) {
            return true;
        }
        $query = Db::name('shop_category')->alias('c')
            ->leftJoin('shop_category p', 'p.id = c.pid')
            ->field('c.pid,p.status AS parent_status,p.pid AS parent_pid')
            ->where('c.id', $categoryId)->where('c.status', 1);
        if ($lock) {
            $query->lock('LOCK IN SHARE MODE');
        }
        $row = $query->find();
        return $row && (!(int)$row['pid'] || ((int)$row['parent_status'] === 1 && (int)$row['parent_pid'] === 0));
    }

    /** 新增商品和变更分类必须先锁定目标分类，防止批量删除与商品归类交错后留下孤儿商品。 */
    public static function lockForCommodity(int $categoryId): void
    {
        if (!ShopCategory::field('id')->lock('LOCK IN SHARE MODE')->find($categoryId)) {
            throw new \DomainException('所选分类不存在，请刷新后重新选择');
        }
    }
}
