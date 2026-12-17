<?php

namespace app\api\controller;

use app\common\service\ShopCategoryService;
use app\common\model\ShopCommodity;
use app\common\model\ShopCommoditySku;
use app\common\service\ShopOrderService;
use app\common\service\ShopPurchaseFields;
use app\common\service\ShopService;
use app\common\support\HtmlSanitizer;

/**
 * 商品接口：列表/详情（含当前会员价格口径与库存）
 */
class Shop extends Base
{
    private const PRODUCT_FIELDS = 'id,name,cover,tags,price,user_price,seckill_status,seckill_start_time,seckill_end_time,seckill_price,'
        . 'level_price,level_disable,wholesale,stock,inventory_hidden,delivery_way,sales,recommend,contact_type,password_status,coupon,'
        . 'draft_status,draft_premium,only_user,purchase_count,minimum,maximum';
    /**
     * 商品列表
     * 参数：category_id 分类（含子级）、keyword 名称关键词、recommend 1仅推荐、page、limit
     */
    public function list()
    {
        $user = $this->user();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(60, max(1, intval($param['limit'] ?? 20)));

        $categoryId = filter_var($param['category_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($categoryId === false) {
            $this->fail('分类参数无效');
        }
        $categories = ShopCategoryService::catalog($categoryId);
        if ($categoryId && !isset($categories[$categoryId])) {
            $this->fail('分类不存在或已停用');
        }
        // 无分类的旧商品只放在全店范围；空分类不能因没有 ID 而退回全店。
        $categoryIds = array_keys($categories);
        if (!$categoryId) {
            $categoryIds[] = 0;
        }
        $where = [['status', '=', 1], ['category_id', 'in', $categoryIds]];
        $keyword = trim((string)($param['keyword'] ?? ''));
        if ($keyword !== '') {
            $where[] = ['name', 'like', '%' . $keyword . '%'];
        }
        if (!empty($param['recommend'])) {
            $where[] = ['recommend', '=', 1];
        }

        $query = (new ShopCommodity())->where($where);
        $count = $query->count();
        $rows = $query->field(self::PRODUCT_FIELDS)->order('sort', 'desc')->order('id', 'desc')
            ->limit(($page - 1) * $limit, $limit)
            ->select()->toArray();

        $this->ok([
            'list' => $this->formatCommodities($rows, $user),
            'count' => $count,
            'category_name' => $categories[$categoryId]['name'] ?? '',
        ]);
    }

    /**
     * 商品详情（含完整信息、当前会员成交价、秒杀信息）
     */
    public function detail()
    {
        $user = $this->user();
        $param = $this->params();
        $formSupported = ShopPurchaseFields::supported();
        $row = ShopCommodity::field(self::PRODUCT_FIELDS . ',category_id,description,delivery_auto,delivery_message' . ($formSupported ? ',purchase_fields' : ''))
            ->where('status', 1)->find(intval($param['id'] ?? 0));
        if (!$row || !ShopCategoryService::allowsPurchase((int)$row['category_id'])) {
            $this->fail('商品不存在或已下架');
        }
        $this->ok($this->formatCommodities([$row->toArray()], $user, true)[0]);
    }

    /** 批量加载规格与库存，避免列表逐个商品、逐个规格查询。 */
    protected function formatCommodities(array $rows, ?array $user, bool $detail = false): array
    {
        $autoIds = array_column(array_filter($rows, static fn (array $row) => intval($row['delivery_way']) === 0), 'id');
        $skuMap = [];
        if ($autoIds) {
            $skus = ShopCommoditySku::field('id,commodity_id,name,price,status')->where('commodity_id', 'in', $autoIds)
                ->order('sort', 'desc')->order('id', 'asc')->select()->toArray();
            foreach ($skus as $sku) {
                $skuMap[$sku['commodity_id']][] = $sku;
            }
        }
        $stockMap = ShopOrderService::cardStockBySku($autoIds);
        return array_map(fn (array $row) => $this->formatCommodity(
            $row, $user, $detail, $skuMap[$row['id']] ?? [], $stockMap[$row['id']] ?? []
        ), $rows);
    }

    /** 规格模式仅销售启用规格的卡；旧池保留给已经建单的订单。 */
    protected function formatCommodity(array $row, ?array $user, bool $detail, array $skuRows, array $cardStock): array
    {
        $skuMode = (bool)$skuRows;
        $hidden = intval($row['inventory_hidden']) === 1;
        $automatic = intval($row['delivery_way']) === 0;
        $enabledSkuIds = [];
        $stock = $automatic ? ($skuMode ? 0 : ($cardStock[0] ?? 0)) : ShopOrderService::stockOf($row);
        $price = $skuMode ? null : ShopOrderService::displayPrice($row, $user);
        $skus = [];
        $hasSellablePrice = false;
        foreach ($skuRows as $sku) {
            if (intval($sku['status']) !== 1) {
                continue;
            }
            $skuStock = $cardStock[$sku['id']] ?? 0;
            $stock += $skuStock;
            $skuPrice = ShopOrderService::displayPrice($row, $user, $sku);
            // 公开库存时优先用可买规格的最低价；隐藏库存时不通过展示价泄露售罄状态。
            $sellable = !$hidden && $skuStock >= max(1, intval($row['minimum']));
            if ($price === null || ($sellable && !$hasSellablePrice)
                || ($sellable === $hasSellablePrice && $skuPrice['price'] < $price['price'])) {
                $price = $skuPrice;
                $hasSellablePrice = $sellable;
            }
            $enabledSkuIds[] = intval($sku['id']);
            if ($detail) {
                $skus[] = [
                    'id' => intval($sku['id']),
                    'name' => (string)$sku['name'],
                    'price' => round($skuPrice['price'] / 100, 2),
                    'origin_price' => round($skuPrice['origin'] / 100, 2),
                    'stock' => $hidden ? null : $skuStock,
                    'fixed_price' => ShopOrderService::hasFixedSkuPrice($sku),
                ];
            }
        }
        $tags = is_array($row['tags'] ?? null) ? $row['tags'] : (array)json_decode((string)($row['tags'] ?? ''), true);
        $data = [
            'id' => intval($row['id']),
            'name' => $row['name'],
            'cover' => $row['cover'] ? zz_file_url($row['cover']) : '',
            'tags' => array_slice(is_array($tags) ? $tags : [], 0, 5),
            'price' => $price === null ? null : round($price['price'] / 100, 2),
            'origin_price' => round(($price['origin'] ?? 0) / 100, 2),
            'seckill' => $price['seckill'] ?? false,
            'stock' => $hidden ? null : $stock,
            'stock_hidden' => $hidden,
            'sku_mode' => $skuMode,
            'delivery_way' => intval($row['delivery_way']),
            'sales' => intval($row['sales']),
            'recommend' => intval($row['recommend']) === 1,
            'contact_type' => intval($row['contact_type']),
            'password_status' => intval($row['password_status']),
            'coupon' => intval($row['coupon']) === 1,
            'only_user' => intval($row['only_user']) === 1 || intval($row['purchase_count']) > 0,
            'minimum' => max(1, intval($row['minimum'])),
            'maximum' => intval($row['maximum']),
        ];
        if ($detail) {
            // 出站净化：存量未清洗数据也在此兜底，保证 v-html 渲染前内容始终在白名单内
            $data['description'] = HtmlSanitizer::clean((string)$row['description']);
            $fields = ShopPurchaseFields::decode($row['purchase_fields'] ?? null);
            $data['purchase_fields'] = $fields;
            $data['purchase_version'] = ShopPurchaseFields::version($fields);
            // 只公开批发起购数量，实际单价以会员身份和最新报价为准。
            $tiers = is_array($row['wholesale']) ? $row['wholesale'] : (array)json_decode((string)$row['wholesale'], true);
            $data['wholesale_quantities'] = array_values(array_unique(array_filter(array_map(
                static fn ($tier) => intval($tier['num'] ?? 0),
                $tiers
            ), static fn (int $num) => $num > 1 && $num <= 9999)));
            // 手动发货商品对外展示发货提示（"付款即发货"内容即买家所见，直接给前端）
            $message = trim((string)($row['delivery_message'] ?? ''));
            if (intval($row['delivery_way']) === 1 && intval($row['delivery_auto']) === 1 && $message !== '') {
                $data['delivery_message'] = $message;
            }
            $data['skus'] = $skus;
            // 卡密预选：仅自动发货商品开放；只列编号与备注，卡密正文仍付款后交付。
            // 规格模式全停用时无可用卡池，不再回退旧卡列表。
            $data['draft_status'] = $automatic && intval($row['draft_status']) === 1 && (!$skuMode || $enabledSkuIds);
            $data['draft_premium'] = round(ShopService::toFen($row['draft_premium']) / 100, 2);
            $data['drafts'] = $data['draft_status'] ? array_map(static fn (array $card) => [
                'id' => intval($card['id']),
                'sku_id' => intval($card['sku_id']),
                // 文件卡的备注仅供后台运营，不在付款前公开。
                'note' => intval($card['file_id']) > 0 ? '' : (string)$card['note'],
                'type' => intval($card['file_id']) > 0 ? 'file' : 'text',
            ], ShopOrderService::draftListOf(intval($row['id']), $enabledSkuIds)) : [];
        }
        return $data;
    }
}
