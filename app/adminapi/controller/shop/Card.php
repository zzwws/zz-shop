<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\model\ShopCard;
use app\common\model\ShopCommodity;
use app\common\model\ShopCommoditySku;
use app\common\model\ShopOrder;
use app\common\service\ShopCardFileService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use think\facade\Db;

/**
 * @ControllerAnnotation(title="卡密管理")
 */
class Card extends CommonController
{
    /** 初始化业务模型。 */
    public function __construct()
    {
        $this->model = new ShopCard();
    }

    /**
     * 卡密列表
     
     * @NodeAnotation(title="列表", auth=true)
     */
    public function index()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $param['page'] = max(1, intval($param['page'] ?? 1));
            $param['limit'] = max(1, min(100, intval($param['pageSize'] ?? $param['limit'] ?? 20)));
            $where = [];
            if (!empty($param['search']['commodity_id'])) {
                $where[] = ['c.commodity_id', '=', intval($param['search']['commodity_id'])];
            }
            if (isset($param['search']['status']) && $param['search']['status'] !== '') {
                $where[] = ['c.status', '=', intval($param['search']['status'])];
            }
            if (!empty($param['search']['secret'])) {
                $where[] = ['c.secret', 'like', '%' . $param['search']['secret'] . '%'];
            }
            if (!empty($param['search']['note'])) {
                $where[] = ['c.note', 'like', '%' . $param['search']['note'] . '%'];
            }
            if (isset($param['search']['sku_id']) && $param['search']['sku_id'] !== '') {
                // 规格筛选：0=无规格旧卡（进入规格模式后不会再被售出），>0=指定规格
                $where[] = ['c.sku_id', '=', intval($param['search']['sku_id'])];
            }

            $param['sortField'] = 'c.id';
            $param['sortType'] = 'desc';
            // 列表只返回展示字段；订单号、规格名另按当前页行 ID 批量读取。
            $fields = 'c.id,c.commodity_id,c.sku_id,c.file_id,c.secret,c.status,c.order_id,c.purchase_time,c.note,c.create_time,m.name as m_name';
            $data = $this->model->buildTableParames($param, $where, 'c', ['zz_shop_commodity m', 'm.id = c.commodity_id', 'LEFT'], ['field', $fields]);
            $orderIds = array_unique(array_filter(array_column($data['data'], 'order_id')));
            $orderNumbers = $orderIds ? ShopOrder::where('id', 'in', $orderIds)->column('trade_no', 'id') : [];
            $skuIds = array_unique(array_filter(array_column($data['data'], 'sku_id'), function ($v) {
                return intval($v) > 0;
            }));
            $skuNames = $skuIds ? ShopCommoditySku::where('id', 'in', $skuIds)->column('name', 'id') : [];
            $fileIds = array_filter(array_column($data['data'], 'file_id'));
            $fileNames = $fileIds ? Db::name('shop_card_file')->where('id', 'in', $fileIds)->column('name', 'id') : [];
            $list = [];
            foreach ($data['data'] as $row) {
                $row['trade_no'] = $orderNumbers[$row['order_id']] ?? '';
                // 售出时间与后台其他时间列保持同一完整格式，避免只显示到分钟。
                $row['purchase_time_text'] = $row['purchase_time'] ? date('Y-m-d H:i:s', intval($row['purchase_time'])) : '-';
                // sku_id=0 统一展示"无规格"，与规格模式下不再混卖的提示口径一致
                $row['sku_name'] = $skuNames[$row['sku_id']] ?? '无规格';
                if (intval($row['file_id']) > 0) $row['secret'] = $fileNames[$row['file_id']] ?? '文件缺失';
                $list[] = $row;
            }
            $data['data'] = $list;
            $this->ok(['items' => $data['data'], 'total' => $data['count']]);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 添加单条卡密
     
     * @NodeAnotation(title="添加卡密", auth=true)
     */
    public function add()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $data = $this->assertCardData($param);
            if ($data['secret'] === '' || mb_strlen($data['secret']) > 1000) {
                $this->fail('请填写卡密内容（1000字以内）');
            }
            Db::startTrans();
            try {
                // 商品行锁后复核发货方式与规格归属：与商品编辑、规格配置串行，防止并发错配
                $commodity = (new ShopCommodity())->field('id,delivery_way')->lock(true)->find($data['commodity_id']);
                if (!$commodity || intval($commodity['delivery_way']) !== 0) {
                    throw new \DomainException('该商品不存在或为手动发货商品，无需卡密');
                }
                $skuId = $this->assertCardSku($data['commodity_id'], intval($param['sku_id'] ?? 0));
                $res = $this->model->save([
                    'commodity_id' => $data['commodity_id'],
                    'sku_id' => $skuId,
                    'secret' => $data['secret'],
                    'note' => $data['note'],
                ]);
                if (!$res) {
                    throw new \DomainException('添加失败');
                }
                Db::commit();
            } catch (\DomainException $e) {
                Db::rollback();
                $this->fail($e->getMessage());
            } catch (\Throwable $e) {
                Db::rollback();
                $this->fail('添加失败：' . $e->getMessage());
            }
            add_log('添加卡密，商品ID：' . $data['commodity_id'] . '，规格ID：' . $skuId . '，共1条');
            $this->ok(null, '添加成功');
        }
        // 卡密只属于自动发货商品，表单只列自动发货商品（与导入口径一致）
        $this->fail('请求方法不受支持');
    }

    /**
     * 批量导入（文本域每行一条；开启查重时跳过该商品已存在的同内容卡密）
     
     * @NodeAnotation(title="批量导入", auth=true)
     */
    public function import()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $data = $this->assertCardData($param);
            $lines = preg_split('/[\r\n]+/', trim((string)($param['cards'] ?? '')));
            $lines = array_values(array_filter(array_map('trim', $lines), function ($v) {
                return $v !== '';
            }));
            if (!$lines) {
                $this->fail('请粘贴卡密内容（每行一条）');
            }
            if (count($lines) > 10000) {
                $this->fail('单次最多导入10000条');
            }
            $unique = !empty($param['unique_check']) || !empty($param['unique']);
            $success = 0;
            $skip = 0;
            $skuId = 0;
            Db::startTrans();
            try {
                // 商品行先锁：与商品编辑（禁切手动发货）、规格配置串行，防止卡密错挂规格
                $commodity = (new ShopCommodity())->field('id,delivery_way')->lock(true)->find($data['commodity_id']);
                if (!$commodity || intval($commodity['delivery_way']) !== 0) {
                    throw new \DomainException('该商品不存在或为手动发货商品，无需卡密');
                }
                // 规格归属在锁内核验：规格模式下必须归属到启用的具体规格
                $skuId = $this->assertCardSku($data['commodity_id'], intval($param['sku_id'] ?? 0));
                foreach ($lines as $secret) {
                    if (mb_strlen($secret) > 1000) {
                        $skip++;
                        continue;
                    }
                    if ($unique && $this->model->where('commodity_id', $data['commodity_id'])->where('secret', $secret)->count()) {
                        $skip++;
                        continue;
                    }
                    $this->model->insert([
                        'commodity_id' => $data['commodity_id'],
                        'sku_id' => $skuId,
                        'secret' => $secret,
                        'note' => $data['note'],
                        'create_time' => time(),
                        'update_time' => time(),
                    ]);
                    $success++;
                }
                Db::commit();
            } catch (\DomainException $e) {
                Db::rollback();
                $this->fail($e->getMessage());
            } catch (\Throwable $e) {
                Db::rollback();
                $this->fail('导入失败：' . $e->getMessage());
            }
            add_log('批量导入卡密，商品ID：' . $data['commodity_id'] . '，规格ID：' . $skuId . '，成功' . $success . '条，跳过' . $skip . '条');
            $this->ok(null, '导入完成：成功 ' . $success . ' 条，跳过 ' . $skip . ' 条');
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 上传文件卡：一个文件入库为一张卡，压缩包等原样交付；买家付款后在订单页鉴权下载
     * @NodeAnotation(title="导入文件卡")
     */
    public function file()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $data = $this->assertCardData($param);
            $uploaded = request()->file('file');
            if (!$uploaded) {
                $this->fail('请选择要上传的文件');
            }
            $stored = [];
            Db::startTrans();
            try {
                // 商品行锁后复核发货方式与规格归属：与商品编辑、规格配置串行，防止并发错配
                $commodity = (new ShopCommodity())->field('id,delivery_way')->lock(true)->find($data['commodity_id']);
                if (!$commodity || intval($commodity['delivery_way']) !== 0) {
                    throw new \DomainException('该商品不存在或为手动发货商品，无需卡密');
                }
                $skuId = $this->assertCardSku($data['commodity_id'], intval($param['sku_id'] ?? 0));
                // 落盘在先：格式/大小校验失败即中断，事务内已写的卡行一并回滚
                $stored = ShopCardFileService::store($uploaded);
                $fileId = Db::name('shop_card_file')->insertGetId([
                    'name' => $stored['name'],
                    'size' => $stored['size'],
                    'path' => $stored['path'],
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
                $this->model->insert([
                    'commodity_id' => $data['commodity_id'],
                    'sku_id' => $skuId,
                    'file_id' => $fileId,
                    // 文件名仅保存在私有文件记录，文本卡密字段不存文件名或路径。
                    'secret' => '',
                    'note' => mb_substr(trim((string)($param['note'] ?? '')), 0, 64),
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                if ($stored !== []) {
                    ShopCardFileService::remove($stored['path']);
                }
                $this->fail($e instanceof \DomainException ? $e->getMessage() : '导入失败，请重试');
            }
            add_log('导入文件卡，商品ID：' . $data['commodity_id'] . '，文件：' . $stored['name'] . '（' . $stored['size'] . '字节）');
            $this->ok(null, '文件卡导入成功：' . $stored['name']);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 导出卡密（按筛选条件，txt每行一条；可选导出后锁定）
     
     * @NodeAnotation(title="导出", auth=true)
     */
    public function export()
    {
        // 浏览器以原生表单 POST 下载附件，不会携带 AJAX 请求头。
        if (request()->isPost()) {
            $param = input('post.');
            $where = [];
            if (!empty($param['commodity_id'])) {
                $where[] = ['commodity_id', '=', intval($param['commodity_id'])];
            }
            if (isset($param['sku_id']) && $param['sku_id'] !== '') {
                // 规格筛选：0=无规格旧卡（进入规格模式后不会再被售出，便于清理盘库），>0=指定规格
                $where[] = ['sku_id', '=', intval($param['sku_id'])];
            }
            if (isset($param['status']) && $param['status'] !== '') {
                $where[] = ['status', '=', intval($param['status'])];
            }
            // TXT 不能交付文件本体，避免把文件名当卡密导出并误锁库存。
            $where[] = ['file_id', '=', 0];
            $limit = min(5000, max(1, intval($param['limit'] ?? 500)));
            $lock = intval($param['lock'] ?? 0) === 1;
            try {
                $rows = Db::transaction(function () use ($where, $limit, $lock) {
                    // 导出并锁定与发卡共用卡密行锁，避免读到未售卡后又被并发售出。
                    $rows = $this->model->field('id,secret')->where($where)->order('id', 'asc')
                        ->limit($limit)->lock($lock)->select()->toArray();
                    if ($lock && $rows) {
                        $this->model->where('id', 'in', array_column($rows, 'id'))->where('status', 0)
                            ->update(['status' => 2, 'update_time' => time()]);
                    }
                    return $rows;
                });
            } catch (\Throwable $e) {
                $this->fail('导出卡密失败，请重试');
            }
            if (!$rows) {
                $this->fail('筛选条件下没有可导出的卡密');
            }
            add_log('导出卡密 ' . count($rows) . ' 条' . ($lock ? '（锁定其中未售卡密）' : ''));
            return response(implode("\n", array_column($rows, 'secret')), 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="cards_' . date('YmdHis') . '.txt"',
                'Cache-Control' => 'no-store',
            ]);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 删除卡密（已售卡密不可删：其内容已绑定订单，删除影响售后核对）
     * TODO 已售且订单已关闭的卡密可放行删除，后续按订单状态细分
     
     * @NodeAnotation(title="删除", auth=true)
     */
    public function del()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            try {
                // 与发卡、预选共用卡行锁：已售和已被订单占用的卡不能删。
                [$res, $files] = Db::transaction(function () use ($ids) {
                    $rows = $this->model->field('id,status,order_id,file_id')->where('id', 'in', $ids)->lock(true)->select()->toArray();
                    foreach ($rows as $row) {
                        if (intval($row['status']) === 1 || intval($row['order_id']) > 0) {
                            throw new \DomainException('已售或被订单占用的卡密不可删除');
                        }
                    }
                    $fileIds = array_values(array_filter(array_column($rows, 'file_id')));
                    $files = $fileIds ? Db::name('shop_card_file')->field('id,path')->where('id', 'in', $fileIds)->select()->toArray() : [];
                    $res = $rows ? $this->model->where('id', 'in', array_column($rows, 'id'))->delete() : 0;
                    if ($fileIds) Db::name('shop_card_file')->where('id', 'in', $fileIds)->delete();
                    return [$res, $files];
                });
            } catch (\Throwable $e) {
                $this->fail($e instanceof \DomainException ? $e->getMessage() : '删除失败，请重试');
            }
            if (!$res) $this->fail('删除失败');
            // 数据库提交后再删除文件；TODO 增加失败文件的异步清理与告警。
            foreach ($files as $file) ShopCardFileService::remove($file['path']);
            add_log('删除卡密，ID：' . implode(',', $ids));
            $this->ok(null, '删除成功');
        }
    }

    /**
     * 锁定/解锁（锁定=暂不出售，0未售↔2锁定互转）
     
     * @NodeAnotation(title="锁定", auth=true)
     */
    public function lock()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            $lock = intval($param['lock'] ?? 1);
            // 仅未售可锁、仅锁定可解锁，已售卡密状态不可手动干预
            $where = $lock === 1 ? ['status' => 0] : ['status' => 2];
            // 订单占用的预选卡不可手动解锁，否则可能被其他买家购走。
            $res = $this->model->where('id', 'in', $ids)->where($where)->where('order_id', 0)
                ->update(['status' => $lock === 1 ? 2 : 0, 'update_time' => time()]);
            add_log(($lock === 1 ? '锁定' : '解锁') . '卡密，ID：' . implode(',', $ids) . '，影响' . $res . '条');
            $this->ok(null, '操作成功，影响 ' . $res . ' 条');
        }
    }

    /**
     * 卡密表单数据校验
     * @param array $param
     * @return array
     */
    protected function assertCardData(array $param): array
    {
        $commodityId = intval($param['commodity_id'] ?? 0);
        $commodity = (new ShopCommodity())->field('id,delivery_way')->find($commodityId);
        if (!$commodity) {
            $this->fail('请选择商品');
        }
        if (intval($commodity['delivery_way']) !== 0) {
            $this->fail('该商品为手动发货商品，无需卡密');
        }
        return [
            'commodity_id' => $commodityId,
            'secret' => trim((string)($param['secret'] ?? '')),
            'note' => mb_substr(trim((string)($param['note'] ?? '')), 0, 64),
        ];
    }

    /**
     * 校验卡密归属规格并返回落库的sku_id（须在商品行锁内调用，与规格配置串行）
     * 规则：
     *  - 商品未配规格：不接受规格归属（防误传其他商品的规格ID），落sku_id=0；
     *  - 商品已配规格：必须归属到该商品下启用的具体规格——无规格旧卡（sku_id=0）不会再被
     *    规格订单取卡，禁止再产生，避免积压不可售库存；
     *  - 规格必须属于该商品且为启用状态，防跨商品错挂或挂到停用规格上。
     * @param int $commodityId 商品ID
     * @param int $skuId 提交的规格ID（0=无规格）
     * @return int
     */
    protected function assertCardSku(int $commodityId, int $skuId): int
    {
        $hasSku = ShopCommoditySku::where('commodity_id', $commodityId)->count() > 0;
        if (!$hasSku) {
            if ($skuId > 0) {
                throw new \DomainException('该商品未配置规格，不能选择规格');
            }
            return 0;
        }
        if ($skuId <= 0) {
            throw new \DomainException('该商品已启用规格模式，请选择具体规格（无规格旧卡不会再被售出）');
        }
        $sku = ShopCommoditySku::field('id,name,status')->where('commodity_id', $commodityId)->where('id', $skuId)->find();
        if (!$sku) {
            throw new \DomainException('规格不存在或不属于该商品');
        }
        if (intval($sku['status']) !== 1) {
            throw new \DomainException('规格「' . $sku['name'] . '」已停用，请先启用或改选其他规格');
        }
        return intval($sku['id']);
    }

    /**
     * 规格下拉数据JSON（commodity_id => [{id,name,status}]）
     * 直接随页面下发，卡密表单/筛选随商品联动渲染规格选项，无需为下拉数据单独开权限节点
     * @param array $commodityIds 商品ID集
     * @return string JSON对象字符串
     */
    protected function skuMapJson(array $commodityIds): string
    {
        if (!$commodityIds) {
            return '{}';
        }
        $rows = ShopCommoditySku::field('id,commodity_id,name,status')
            ->where('commodity_id', 'in', $commodityIds)
            ->order('sort', 'desc')->order('id', 'asc')
            ->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[$row['commodity_id']][] = ['id' => intval($row['id']), 'name' => $row['name'], 'status' => intval($row['status'])];
        }
        // 空数组返回"{}"而非"[]"，保证前端按对象取键
        // 内联到 script 中，转义 HTML 分隔符，不能让规格名结束脚本标签。
        return json_encode($map ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    }
}
