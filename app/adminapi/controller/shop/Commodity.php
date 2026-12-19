<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\HtmlSanitizer;
use app\common\support\ApiResponse;
use app\common\model\ShopCard;
use app\common\model\ShopCategory;
use app\common\model\ShopCommodity;
use app\common\model\ShopCommoditySku;
use app\common\service\ShopCategoryService;
use app\common\service\ShopOrderService;
use app\common\service\ShopPurchaseFields;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use think\facade\Db;

/**
 * @ControllerAnnotation(title="商品管理")
 */
class Commodity extends CommonController
{
    // 仅包含互相独立的本店开关；上下架、排序和规格各自有权限节点，不接受从批量编辑写入。
    private const BATCH_SWITCHES = [
        'password_status' => '自设查询密码',
        'coupon' => '允许优惠券',
        'inventory_hidden' => '隐藏库存',
        'recommend' => '推荐商品',
    ];

    /** 单件表单与商品列表共用现有模型。 */
    public function __construct()
    {
        $this->model = new ShopCommodity();
    }

    /**
     * 商品列表
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
            $param = input('post.');
            $where = [];
            if (!empty($param['search']['name'])) {
                $where[] = ['name', 'like', '%' . $param['search']['name'] . '%'];
            }
            if (!empty($param['search']['category_id'])) {
                $where[] = ['category_id', '=', intval($param['search']['category_id'])];
            }
            if (isset($param['search']['status']) && $param['search']['status'] !== '') {
                $where[] = ['status', '=', intval($param['search']['status'])];
            }
            if (!empty($param['search']['delivery_way'])) {
                $where[] = ['delivery_way', '=', intval($param['search']['delivery_way']) - 1];
            }
            if (in_array((string)($param['search']['recommend'] ?? ''), ['0', '1'], true)) {
                $where[] = ['recommend', '=', intval($param['search']['recommend'])];
            }

            $fields = 'id,name,category_id,cover,price,user_price,delivery_way,stock,sales,seckill_status,sort,status,recommend,password_status,coupon,inventory_hidden';
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields]);
            $categoryNames = array_format_key(ShopCategory::field('id,name')->select()->toArray(), 'id');
            $sales = $this->salesByCommodity(array_column($data['data'], 'id'));
            $autoIds = array_column(array_filter($data['data'], static fn (array $row) => intval($row['delivery_way']) === 0), 'id');
            $cardStock = ShopOrderService::cardStockBySku($autoIds);
            $skusByProduct = [];
            if ($autoIds) {
                $skus = ShopCommoditySku::field('id,commodity_id,status')->where('commodity_id', 'in', $autoIds)->select();
                foreach ($skus as $sku) {
                    $skusByProduct[$sku['commodity_id']][$sku['id']] = intval($sku['status']);
                }
            }
            $list = [];
            foreach ($data['data'] as $row) {
                $row['category_name'] = $categoryNames[$row['category_id']]['name'] ?? '-';
                $row['cover_url'] = $row['cover'] ? zz_file_url($row['cover']) : '';
                $automatic = intval($row['delivery_way']) === 0;
                $pools = $cardStock[$row['id']] ?? [];
                $skus = $skusByProduct[$row['id']] ?? [];
                $enabled = array_filter($skus, static fn (int $status) => $status === 1);
                $stock = $automatic
                    ? ($skus ? array_sum(array_intersect_key($pools, $enabled)) : ($pools[0] ?? 0))
                    : ShopOrderService::stockOf($row);
                // 可售库存排除停用规格和旧卡池；未售卡密列保留盘库总数。
                $row['stock_display'] = $stock < 0 ? '不限' : $stock;
                $row['card_count'] = $automatic ? array_sum($pools) : '-';
                $row['sku_count'] = count($skus);
                $row['sku_enabled'] = count($enabled);
                $row['sales_stats'] = $sales[(int)$row['id']] ?? $this->emptySales();
                $row['share_url'] = request()->domain() . '/#/item/' . (int)$row['id'];
                $list[] = $row;
            }
            $data['data'] = $list;
            $this->ok(ApiResponse::page($data['data'], intval($data['count'])) + [
                'purchase_fields_enabled' => ShopPurchaseFields::supported() && ShopPurchaseFields::enabled(),
            ]);
        
    }

    /** 无成交商品返回统一零值，金额保留数据库十进制字符串，避免金额转浮点丢精度。 */
    private function emptySales(): array
    {
        return array_fill_keys(['today', 'yesterday', 'week', 'all'], ['quantity' => 0, 'amount' => '0.00']);
    }

    /**
     * 一次查询聚合当前页商品，不逐行查询。按站点时区的支付时间归属自然日，
     * 已支付、已发货、待确认退款计入，已退款不计入；金额为折后商品金额，不含支付手续费。
     */
    private function salesByCommodity(array $commodityIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $commodityIds)));
        if (!$ids) return [];
        $today = new \DateTimeImmutable('today');
        $boundaries = [
            'today_start' => $today->getTimestamp(),
            'today_end' => $today->modify('+1 day')->getTimestamp(),
            'yesterday_start' => $today->modify('-1 day')->getTimestamp(),
            'yesterday_end' => $today->getTimestamp(),
            'week_start' => $today->modify('monday this week')->getTimestamp(),
            'week_end' => $today->modify('monday next week')->getTimestamp(),
        ];
        $fields = ['commodity_id', 'COALESCE(SUM(card_num),0) AS all_quantity', 'COALESCE(SUM(amount),0) AS all_amount'];
        foreach (['today', 'yesterday', 'week'] as $period) {
            $start = $boundaries[$period . '_start'];
            $end = $boundaries[$period . '_end'];
            // 起止值仅来自服务端时间计算，半开区间防止跨日重复统计。
            $condition = "pay_time >= $start AND pay_time < $end";
            $fields[] = "COALESCE(SUM(CASE WHEN $condition THEN card_num ELSE 0 END),0) AS {$period}_quantity";
            $fields[] = "COALESCE(SUM(CASE WHEN $condition THEN amount ELSE 0 END),0) AS {$period}_amount";
        }
        $rows = Db::name('shop_order')->field(implode(',', $fields))->whereIn('commodity_id', $ids)
            ->whereIn('status', [ShopOrderService::STATUS_PAID, ShopOrderService::STATUS_DELIVERED, ShopOrderService::STATUS_REFUND_PENDING])
            ->group('commodity_id')->select()->toArray();
        $result = [];
        foreach ($rows as $row) {
            foreach (['today', 'yesterday', 'week', 'all'] as $period) {
                $result[(int)$row['commodity_id']][$period] = [
                    'quantity' => (int)$row[$period . '_quantity'],
                    'amount' => (string)$row[$period . '_amount'],
                ];
            }
        }
        return $result;
    }

    /**
     * 添加商品
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $param = input('post.');
        $data = $this->buildData($param);
        if (array_key_exists('purchase_fields', $param)) {
            $data['purchase_fields'] = $this->purchaseFieldsForSave($param['purchase_fields']);
        }
        try {
            Db::transaction(function () use ($data) {
                ShopCategoryService::lockForCommodity($data['category_id']);
                if (!$this->model->save($data)) {
                    throw new \DomainException('添加失败');
                }
            });
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        // 封面等图片标记为已使用，避免被定时任务当未使用文件清理。
        if (!empty($data['cover'])) {
            \app\common\service\UploadService::markUsed($data['cover']);
        }
        add_log('添加商品：' . $data['name']);
        $this->ok('', '添加成功');
    }

    /**
     * 编辑商品
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isPost()) {
            $param = input('post.');
            // 批量表单只传勾选项，不能走完整商品表单的默认值填充，否则会覆盖价格、库存和发货方式。
            if (array_key_exists('changes', $param) || is_array($param['id'] ?? null)) {
                $this->applySwitches($param['id'] ?? null, $param['changes'] ?? null, self::BATCH_SWITCHES);
                return;
            }
            $data = $this->buildData($param);
            if (array_key_exists('purchase_fields', $param)) {
                $data['purchase_fields'] = $this->purchaseFieldsForSave($param['purchase_fields']);
            }
            Db::startTrans();
            try {
                // 先确定目标分类仍然存在，再更新商品，和分类删除共用同一把分类锁。
                ShopCategoryService::lockForCommodity($data['category_id']);
                // 商品行锁后复核：与规格配置、卡密导入串行执行，防止校验与写入之间配置被并发改动造成错配
                $row = $this->model->field('id,category_id,name,description,cover,tags,factory_price,price,user_price,level_price,level_disable,wholesale,stock,inventory_hidden,delivery_way,delivery_auto_mode,delivery_message,delivery_auto,contact_type,password_status,coupon,draft_status,draft_premium,only_user,purchase_count,minimum,maximum,seckill_status,seckill_start_time,seckill_end_time,seckill_price,send_email,recommend,sort,status,sales,create_time,update_time')->lock(true)->find(intval($param['id']));
                if (!$row) {
                    throw new \DomainException('商品不存在');
                }
                // 已配规格的商品禁止切回手动发货：规格订单的取卡链路只存在于自动发货商品
                if (intval($data['delivery_way']) === 1 && intval($row['delivery_way']) === 0
                    && ShopCommoditySku::where('commodity_id', $row['id'])->count() > 0) {
                    throw new \DomainException('该商品已配置规格（SKU），不能切换为手动发货');
                }
                if ($row->save($data) === false) {
                    throw new \DomainException('修改失败');
                }
                Db::commit();
            } catch (\DomainException $e) {
                Db::rollback();
                $this->fail($e->getMessage());
            } catch (\Throwable $e) {
                Db::rollback();
                $this->fail('修改失败：' . $e->getMessage());
            }
            if (!empty($data['cover'])) {
                \app\common\service\UploadService::markUsed($data['cover']);
            }
            add_log('编辑商品：' . $data['name']);
            $this->ok('', '修改成功');
        }
        $row = $this->model->field('id,category_id,name,description,cover,tags,factory_price,price,user_price,level_price,level_disable,wholesale,stock,inventory_hidden,delivery_way,delivery_auto_mode,delivery_message,delivery_auto,contact_type,password_status,coupon,draft_status,draft_premium,only_user,purchase_count,minimum,maximum,seckill_status,seckill_start_time,seckill_end_time,seckill_price,send_email,recommend,sort,status,sales,create_time,update_time')->find(input('id'));
        if (!$row) {
            $this->fail('获取失败');
        }
        // 购买字段独立读取，避免把解码后的数组赋回模型文本字段触发 ORM 类型转换。
        $purchaseFields = ShopPurchaseFields::supported()
            ? ShopPurchaseFields::decode(ShopCommodity::where('id', $row['id'])->value('purchase_fields')) : [];
        // 是否已配规格：视图据此提示"不能切换为手动发货"
        $hasSku = ShopCommoditySku::where('commodity_id', $row['id'])->count() > 0;
        // 响应只组装表单需要的字段；JSON字段解码为文本行格式回显。
        $response = $row->toArray();
        // 商品描述回显同样净化：存量富文本兜底在白名单内，纯文本原样（换行保留），可直接给 Tiptap
        $response['description'] = HtmlSanitizer::clean((string)$response['description']);
        $response['purchase_fields'] = $purchaseFields;
        $response['purchase_fields_enabled'] = ShopPurchaseFields::supported() && ShopPurchaseFields::enabled();
        $response['has_sku'] = $hasSku;
        $response['level_price_text'] = $this->kvLines($row['level_price']);
        $response['wholesale_text'] = $this->kvLines($row['wholesale'], true);
        $response['tags_text'] = $this->tagLines($row['tags']);
        // 秒杀时间格式化为编辑器可回显文本（NULL显示空）
        $response['seckill_start_text'] = $row['seckill_start_time'] ? date('Y-m-d H:i:s', intval($row['seckill_start_time'])) : '';
        $response['seckill_end_text'] = $row['seckill_end_time'] ? date('Y-m-d H:i:s', intval($row['seckill_end_time'])) : '';
        $this->ok(['row' => $response, 'categories' => $this->categoryOptions()]);
    }

    /**
     * 删除商品（存在卡密时禁止删除，防误删库存卡密）
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            foreach ($ids as $id) {
                $id = intval($id);
                if ($id > 0 && (new ShopCard())->where('commodity_id', $id)->count()) {
                    $name = $this->model->where('id', $id)->value('name') ?: ('ID:' . $id);
                    $this->fail('商品「' . $name . '」还有卡密库存，请先在卡密管理中删除或导出');
                }
                // 已配规格的商品同样禁止删除：规格行不提供删除，删商品会遗留孤儿规格、令历史订单的规格快照失指
                if ($id > 0 && ShopCommoditySku::where('commodity_id', $id)->count()) {
                    $name = $this->model->where('id', $id)->value('name') ?: ('ID:' . $id);
                    $this->fail('商品「' . $name . '」已配置规格，规格不支持删除，商品需保留以维持历史订单追溯（可先下架）');
                }
            }
            $res = $this->model->where('id', 'in', $ids)->delete();
            if ($res) {
                add_log('删除商品，ID：' . implode(',', $ids));
                $this->ok('', '删除成功');
            }
            $this->fail('删除失败');
        
    }

    /**
     * 单行开关和批量上下架共用状态权限，不允许此入口修改其他配置。
     * @NodeAnotation(title="状态")
     */
    public function status()
    {
        $param = input('post.');
        $this->applySwitches($param['id'] ?? null, ['status' => $param['status'] ?? null], ['status' => '上架']);
    }

    /** 只接受当前页明确选择的商品 ID，不能把数组、浮点数或带后缀的字符串截断成其他商品。 */
    private function selectedCommodityIds(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        if (!$values || !array_is_list($values) || count($values) > 100) {
            $this->fail('每次请选择 1 至 100 个商品');
        }
        $ids = [];
        foreach ($values as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)
                || (int)$id > 4294967295) {
                $this->fail('商品 ID 无效，请刷新后重新选择');
            }
            $ids[(int)$id] = (int)$id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** 仅更新明确指定的开关；未提交表示保持原值，关闭（0）不能被当成空值过滤。 */
    private function applySwitches(mixed $selection, mixed $changes, array $allowed): void
    {
        $ids = $this->selectedCommodityIds($selection);
        if (!is_array($changes) || !$changes) {
            $this->fail('请至少选择一项需要修改的设置');
        }
        $summary = [];
        foreach ($changes as $key => $value) {
            if (!isset($allowed[$key]) || !in_array($value, [0, 1, '0', '1'], true)) {
                $this->fail('商品设置项或开关值无效');
            }
            $changes[$key] = (int)$value;
            $summary[] = $allowed[$key] . '：' . ($value ? '开启' : '关闭');
        }
        try {
            $updated = Db::transaction(function () use ($ids, $changes, $summary) {
                // 按主键顺序取行锁，与单件编辑、下单复核串行；任何商品已被移除都不提交半批。
                $rows = Db::name('shop_commodity')->field(array_merge(['id'], array_keys($changes)))
                    ->whereIn('id', $ids)->order('id', 'asc')->lock(true)->select()->toArray();
                if (count($rows) !== count($ids)) {
                    throw new \DomainException('所选商品已发生变化，本次未修改，请刷新后重新选择');
                }
                $changedIds = [];
                foreach ($rows as $row) {
                    foreach ($changes as $key => $value) {
                        if ((int)$row[$key] !== $value) {
                            $changedIds[] = (int)$row['id'];
                            break;
                        }
                    }
                }
                // 同值提交不改更新时间，操作结果以实际变化的商品数为准。
                if ($changedIds) {
                    $affected = Db::name('shop_commodity')->whereIn('id', $changedIds)
                        ->update($changes + ['update_time' => time()]);
                    if ($affected !== count($changedIds)) {
                        throw new \DomainException('商品修改失败，本次未修改');
                    }
                }
                $title = isset($changes['status']) ? ($changes['status'] ? '商品上架' : '商品下架') : '商品批量修改';
                add_log($title . '，选中 ID：' . implode(',', $ids) . '，' . implode('，', $summary)
                    . '，实际修改 ' . count($changedIds) . ' 个', 0, $title);
                return count($changedIds);
            });
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        $this->ok(['selected_count' => count($ids), 'updated_count' => $updated], $updated ? '修改成功' : '所选商品无需修改');
    }

    /**
     * 排序
     */
    /** @NodeAnotation(title="排序") */
    public function sort()
    {
            $param = input('post.');
            $res = $this->model->where('id', intval($param['id']))->save(['sort' => intval($param['value'])]);
            if ($res !== false) {
                $this->ok('', '修改成功');
            }
            $this->fail('修改失败');
        
    }

    /**
     * 商品规格（SKU）管理：POST type=list 查询，其余按 action 或 type 分发写操作。
     * 单一入口便于权限收敛（权限节点 shop.commodity/sku）；规格只有新增、编辑与停用，
     * 不提供删除——历史订单的规格快照与卡密归属都依赖规格行保持指向，删除会破坏售后追溯。
     * 存在任意规格行商品即进入规格模式（全部停用也不回退为无规格模式）。
     * @NodeAnotation(title="商品规格")
     */
    public function sku()
    {
        $param = input('post.');
        $action = trim((string)($param['type'] ?? $param['action'] ?? ''));
        $commodityId = intval($param['commodity_id'] ?? 0);
        if ($action !== 'list') {
            switch ($action) {
                case 'add':
                    $this->skuAdd($commodityId, $param);
                    break;
                case 'edit':
                    $this->skuEdit($commodityId, $param);
                    break;
                case 'status':
                    $this->skuStatus($commodityId, $param);
                    break;
                case 'sort':
                    $this->skuSort($commodityId, $param);
                    break;
                default:
                    $this->fail('未知操作类型');
            }
        }
        $commodity = $this->model->field('id,name,delivery_way')->find($commodityId);
        if (!$commodity) {
            $this->fail('商品不存在');
        }
        $skus = ShopCommoditySku::field('id,name,price,status,sort,create_time')->where('commodity_id', $commodity['id'])
            ->order('sort', 'desc')->order('id', 'asc')->select()->toArray();
        $cardCounts = ShopOrderService::cardStockBySku([$commodity['id']])[$commodity['id']] ?? [];
        foreach ($skus as &$sku) {
            $sku['create_time_text'] = $sku['create_time'];
            $sku['card_count'] = $cardCounts[$sku['id']] ?? 0;
        }
        unset($sku);
        // 旧卡不计入规格库存，保留给切换前已经建单的订单。
        $legacyCardCount = $cardCounts[0] ?? 0;
        $this->ok(['row' => $commodity, 'skus' => $skus, 'legacy_card_count' => $legacyCardCount]);
    }

    /**
     * 新增规格：仅自动发货商品可配（手动发货无卡密可归属）
     * @param int $commodityId 商品ID
     * @param array $param 表单参数
     */
    protected function skuAdd(int $commodityId, array $param): void
    {
        Db::startTrans();
        try {
            // 商品行先锁：与商品编辑（禁切手动发货）、卡密导入串行，防止并发错配
            $commodity = $this->model->field('id,category_id,name,description,cover,tags,factory_price,price,user_price,level_price,level_disable,wholesale,stock,inventory_hidden,delivery_way,delivery_auto_mode,delivery_message,delivery_auto,contact_type,password_status,coupon,draft_status,draft_premium,only_user,purchase_count,minimum,maximum,seckill_status,seckill_start_time,seckill_end_time,seckill_price,send_email,recommend,sort,status,sales,create_time,update_time')->lock(true)->find($commodityId);
            if (!$commodity || intval($commodity['delivery_way']) !== 0) {
                throw new \DomainException('商品不存在或为手动发货商品，无法配置规格');
            }
            (new ShopCommoditySku())->save(array_merge($this->assertSkuData($commodityId, $param), [
                'commodity_id' => $commodityId,
            ]));
            Db::commit();
        } catch (\DomainException $e) {
            Db::rollback();
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Db::rollback();
            $this->fail('添加失败：' . $e->getMessage());
        }
        add_log('新增商品规格，商品ID：' . $commodityId);
        $this->ok('', '添加成功');
    }

    /**
     * 编辑规格（名称/价格/排序）：改价直接影响在售价格链，归属须在锁内复核，防跨商品改价
     * @param int $commodityId 商品ID
     * @param array $param 表单参数
     */
    protected function skuEdit(int $commodityId, array $param): void
    {
        Db::startTrans();
        try {
            $this->lockedSku($commodityId, intval($param['id'] ?? 0))
                ->save($this->assertSkuData($commodityId, $param, intval($param['id'] ?? 0)));
            Db::commit();
        } catch (\DomainException $e) {
            Db::rollback();
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Db::rollback();
            $this->fail('修改失败：' . $e->getMessage());
        }
        add_log('修改商品规格，商品ID：' . $commodityId . '，规格ID：' . intval($param['id'] ?? 0));
        $this->ok('', '修改成功');
    }

    /**
     * 规格启用/停用（1启用 0停用）；全部停用不回退无规格模式，该规格随之不可购买
     * @param int $commodityId 商品ID
     * @param array $param 表单参数
     */
    protected function skuStatus(int $commodityId, array $param): void
    {
        $status = intval($param['status'] ?? 1) === 1 ? 1 : 0;
        Db::startTrans();
        try {
            $this->lockedSku($commodityId, intval($param['id'] ?? 0))->save(['status' => $status]);
            Db::commit();
        } catch (\DomainException $e) {
            Db::rollback();
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Db::rollback();
            $this->fail('操作失败：' . $e->getMessage());
        }
        add_log('修改商品规格状态，商品ID：' . $commodityId . '，规格ID：' . intval($param['id'] ?? 0) . '，状态：' . $status);
        $this->ok('', '修改成功');
    }

    /**
     * 规格排序（越大越靠前）
     * @param int $commodityId 商品ID
     * @param array $param 表单参数
     */
    protected function skuSort(int $commodityId, array $param): void
    {
        $sort = intval($param['sort'] ?? 0);
        Db::startTrans();
        try {
            $this->lockedSku($commodityId, intval($param['id'] ?? 0))->save(['sort' => $sort]);
            Db::commit();
        } catch (\DomainException $e) {
            Db::rollback();
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Db::rollback();
            $this->fail('操作失败：' . $e->getMessage());
        }
        add_log('修改商品规格排序，商品ID：' . $commodityId . '，规格ID：' . intval($param['id'] ?? 0));
        $this->ok('', '修改成功');
    }

    /**
     * 规格写操作的公共前置：事务内锁商品行并复核规格归属（调用方写入后自行commit）
     * 先锁商品行再动规格/卡密：让"配置规格、导入卡密、编辑商品"三者串行，杜绝并发错配
     * @param int $commodityId 商品ID
     * @param int $skuId 规格ID
     * @return ShopCommoditySku 已锁定的规格行
     */
    protected function lockedSku(int $commodityId, int $skuId): ShopCommoditySku
    {
        $commodity = $this->model->field('id,category_id,name,description,cover,tags,factory_price,price,user_price,level_price,level_disable,wholesale,stock,inventory_hidden,delivery_way,delivery_auto_mode,delivery_message,delivery_auto,contact_type,password_status,coupon,draft_status,draft_premium,only_user,purchase_count,minimum,maximum,seckill_status,seckill_start_time,seckill_end_time,seckill_price,send_email,recommend,sort,status,sales,create_time,update_time')->lock(true)->find($commodityId);
        if (!$commodity || intval($commodity['delivery_way']) !== 0) {
            throw new \DomainException('商品不存在或为手动发货商品，无法操作规格');
        }
        $sku = ShopCommoditySku::field('id,commodity_id,name,price,sort,status')->where('commodity_id', $commodityId)->lock(true)->find($skuId);
        if (!$sku) {
            throw new \DomainException('规格不存在或不属于该商品');
        }
        return $sku;
    }

    /**
     * 规格表单校验与组装（校验失败抛DomainException，由调用方回滚后提示）
     * price语义与交易链一致：-1跟随商品价格链（会员价/等级价/批发档照常生效）；>=0为规格一口价（仍吃会员等级折扣）
     * @param int $commodityId 商品ID
     * @param array $param 表单参数
     * @param int $exceptId 编辑时排除自身的规格ID（重名校验），新增传0
     * @return array 可落库字段
     */
    protected function assertSkuData(int $commodityId, array $param, int $exceptId = 0): array
    {
        $name = trim((string)($param['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new \DomainException('请填写规格名称（64字以内）');
        }
        // 同商品规格名不可重复：前台按名称展示规格按钮，重名会让买家无法分辨
        $dup = ShopCommoditySku::where('commodity_id', $commodityId)->where('name', $name);
        if ($exceptId > 0) {
            $dup->where('id', '<>', $exceptId);
        }
        if ($dup->count()) {
            throw new \DomainException('该商品下已存在同名规格');
        }
        // 校验 decimal(10,2) 可保存的金额，避免非法字符串被转成零元规格。
        $price = trim((string)($param['price'] ?? '-1'));
        if (!preg_match('/^(?:-1(?:\.0{1,2})?|\d{1,8}(?:\.\d{1,2})?)$/D', $price)) {
            throw new \DomainException('规格价须为 -1（跟随商品价格）或 0–99999999.99 的金额，最多两位小数');
        }
        return [
            'name' => $name,
            'price' => sprintf('%.2f', $price),
            'sort' => intval($param['sort'] ?? 0),
            'status' => intval($param['status'] ?? 1) === 1 ? 1 : 0,
        ];
    }

    /** 校验商家字段配置；后台开关关闭时禁止改动，避免混合节点未完成升级。 */
    private function purchaseFieldsForSave(mixed $fields): string
    {
        if (!ShopPurchaseFields::supported() || !ShopPurchaseFields::enabled()) {
            $this->fail('购买字段未开放，请先在店铺配置的“注册与交易”中开启');
        }
        try {
            $fields = ShopPurchaseFields::definitions($fields);
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        return json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 表单数据组装（含JSON字段行文本解析，校验失败直接error中断）
     * @param array $param
     * @return array
     */
    protected function buildData(array $param): array
    {
        $name = trim((string)($param['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('请填写商品名称（120字以内）');
        }
        $categoryId = intval($param['category_id'] ?? 0);
        if ($categoryId <= 0) {
            $this->fail('请选择商品分类');
        }
        // 封面是前台商品卡片的展示主体，必须上传；路径净化防注入img属性
        $cover = zz_safe_file_path($param['cover'] ?? '');
        if ($cover === '') {
            $this->fail('请上传商品封面');
        }
        $deliveryWay = intval($param['delivery_way'] ?? 0);
        // 手动发货商品"付款即发货"必须填写发货内容（发货动作的发货文案来源）
        $deliveryMessage = trim((string)($param['delivery_message'] ?? ''));
        if ($deliveryWay === 1 && intval($param['delivery_auto'] ?? 0) === 1 && $deliveryMessage === '') {
            $this->fail('开启"付款即发货"必须填写发货内容');
        }
        $minimum = max(1, intval($param['minimum'] ?? 1));
        $maximum = intval($param['maximum'] ?? 0);
        if ($maximum > 0 && $maximum < $minimum) {
            $this->fail('单次最多购买数量不能小于最少数量');
        }
        // 卡密预选仅自动发货商品生效，且必须允许单件购买（预选固定单件成交）
        $draftStatus = $deliveryWay === 0 && intval($param['draft_status'] ?? 0) === 1 ? 1 : 0;
        $draftPremium = trim((string)($param['draft_premium'] ?? '0'));
        if ($draftPremium === '') {
            $draftPremium = '0';
        }
        if ($draftStatus === 1) {
            if ($minimum > 1) {
                $this->fail('开启卡密预选时"单次最少购买"须为1（预选固定单件成交）');
            }
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $draftPremium)) {
                $this->fail('预选加价须为 0–99999999.99 的金额（最多两位小数）');
            }
        }
        // 秒杀开启时起止时间必填且成对
        $seckillStart = !empty($param['seckill_start_time']) ? strtotime((string)$param['seckill_start_time']) : 0;
        $seckillEnd = !empty($param['seckill_end_time']) ? strtotime((string)$param['seckill_end_time']) : 0;
        $seckillStatus = intval($param['seckill_status'] ?? 0);
        if ($seckillStatus === 1 && (!$seckillStart || !$seckillEnd)) {
            $this->fail('开启秒杀必须设置起止时间');
        }

        return [
            'category_id' => $categoryId,
            'name' => $name,
            // 富文本入库前按白名单清洗：商品描述在前台按 HTML 渲染，清洗必须放在写入侧
            'description' => HtmlSanitizer::clean((string)($param['description'] ?? '')),
            'cover' => $cover,
            'tags' => $this->parseTags((string)($param['tags_text'] ?? '')),
            'factory_price' => sprintf('%.2f', floatval($param['factory_price'] ?? 0)),
            'price' => sprintf('%.2f', floatval($param['price'] ?? 0)),
            'user_price' => sprintf('%.2f', floatval($param['user_price'] ?? 0)),
            'level_price' => $this->parseKv((string)($param['level_price_text'] ?? '')),
            'level_disable' => intval($param['level_disable'] ?? 0),
            'wholesale' => $this->parseKv((string)($param['wholesale_text'] ?? ''), true),
            'stock' => intval($param['stock'] ?? 0),
            'inventory_hidden' => intval($param['inventory_hidden'] ?? 0),
            'delivery_way' => $deliveryWay,
            'delivery_auto_mode' => $deliveryWay === 0 ? intval($param['delivery_auto_mode'] ?? 0) : 0,
            'delivery_message' => $deliveryMessage ?: null,
            'delivery_auto' => $deliveryWay === 1 ? intval($param['delivery_auto'] ?? 0) : 0,
            'contact_type' => intval($param['contact_type'] ?? 0),
            'password_status' => intval($param['password_status'] ?? 0),
            'coupon' => intval($param['coupon'] ?? 1),
            'draft_status' => $draftStatus,
            'draft_premium' => sprintf('%.2f', floatval($draftPremium)),
            'only_user' => intval($param['only_user'] ?? 0),
            'purchase_count' => intval($param['purchase_count'] ?? 0),
            'minimum' => $minimum,
            'maximum' => $maximum,
            'seckill_status' => $seckillStatus,
            'seckill_start_time' => $seckillStart ?: null,
            'seckill_end_time' => $seckillEnd ?: null,
            'seckill_price' => sprintf('%.2f', floatval($param['seckill_price'] ?? 0)),
            'send_email' => intval($param['send_email'] ?? 0),
            'recommend' => intval($param['recommend'] ?? 0),
            'sort' => intval($param['sort'] ?? 0),
            'status' => intval($param['status'] ?? 1),
        ];
    }

    /**
     * 分类下拉选项
     * @return array
     */
    protected function categoryOptions(): array
    {
        return ShopCategory::field('id,name,pid')->where('status', 1)->order('pid', 'asc')->order('sort', 'asc')->select()->toArray();
    }

    /**
     * 键值行文本转JSON（每行一档：键:值）
     * @param string $text 行文本
     * @param bool $assocKeyNum 值按数字（批发档键为数量），否则键为等级id值字符串
     * @return string JSON字符串（无内容返回空串）
     */
    protected function parseKv(string $text, bool $assocKeyNum = false): string
    {
        $out = [];
        foreach (preg_split('/[\r\n]+/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $k = intval(trim($k));
            $v = floatval(trim($v));
            if ($k > 0 && $v > 0) {
                if ($assocKeyNum) {
                    $out[] = ['num' => $k, 'price' => sprintf('%.2f', $v)];
                } else {
                    $out[$k] = sprintf('%.2f', $v);
                }
            }
        }
        if ($assocKeyNum) {
            usort($out, function ($a, $b) {
                return $a['num'] <=> $b['num'];
            });
            return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : '';
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : '';
    }

    /**
     * JSON转键值行文本（编辑回显）
     * @param mixed $json
     * @return string
     */
    protected function kvLines($json, bool $wholesale = false): string
    {
        $arr = is_array($json) ? $json : (array)json_decode((string)$json, true);
        $lines = [];
        foreach ($arr as $k => $v) {
            // 防御数组型值：level_price的键应为等级id，值为价格字符串；格式错误时跳过避免Array to string conversion
            if ($wholesale) {
                // wholesale: [{num:10, price:9.9}]
                if (is_array($v)) {
                    $lines[] = ($v['num'] ?? '') . ':' . ($v['price'] ?? '');
                }
            } else {
                // level_price: {等级id:价格}
                if (is_scalar($v)) {
                    $lines[] = $k . ':' . $v;
                }
            }
        }
        return implode("\n", $lines);
    }

    /**
     * 标签行文本转JSON（每行一个：文字|颜色，颜色可空）
     * @param string $text
     * @return string
     */
    protected function parseTags(string $text): string
    {
        $out = [];
        foreach (preg_split('/[\r\n]+/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode('|', $line, 2);
            $label = trim($parts[0]);
            if ($label === '') {
                continue;
            }
            $color = trim($parts[1] ?? '');
            // 颜色只允许十六进制色值，防注入非法内容进style
            if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $color = '';
            }
            $out[] = ['text' => mb_substr($label, 0, 10), 'color' => $color ?: '#8b909e'];
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : '';
    }

    /**
     * 标签JSON转行文本（编辑回显）
     * @param mixed $json
     * @return string
     */
    protected function tagLines($json): string
    {
        $arr = is_array($json) ? $json : (array)json_decode((string)$json, true);
        $lines = [];
        foreach ($arr as $tag) {
            // tag应为对象数组；格式错误时跳过避免Array to string conversion
            if (!is_array($tag)) {
                continue;
            }
            $lines[] = ($tag['text'] ?? '') . '|' . ($tag['color'] ?? '');
        }
        return implode("\n", $lines);
    }
}
