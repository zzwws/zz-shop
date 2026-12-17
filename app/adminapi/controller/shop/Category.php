<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use app\common\model\ShopCategory;
use app\common\model\ShopCommodity;
use app\common\service\ShopCategoryService;
use think\facade\Db;

/** @ControllerAnnotation(title="商品分类") */
class Category extends CommonController
{
    /**
     * 先保留完整的上级选项再过滤，搜索子分类时即使上级未命中也不能丢行。
     * @NodeAnotation(title="列表")
     */
    public function index()
    {
        $search = input('post.')['search'] ?? [];
        $name = trim((string)($search['name'] ?? ''));
        $supportsHidden = ShopCategoryService::supportsHidden();
        $fields = 'id,pid,name,icon,sort,status,create_time' . ($supportsHidden ? ',hidden' : '');
        $rows = ShopCategory::field($fields)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        $tops = [];
        $children = [];
        foreach ($rows as $row) {
            if ((int)$row['pid'] === 0) {
                $tops[$row['id']] = $row;
            } else {
                $children[$row['pid']][] = $row;
            }
        }
        $ordered = [];
        foreach ($tops as $id => $top) {
            $ordered[] = $top;
            array_push($ordered, ...($children[$id] ?? []));
            unset($children[$id]);
        }
        // 历史异常层级也应能在后台找到并修正，但不向商城发布。
        foreach ($children as $group) {
            array_push($ordered, ...$group);
        }
        $list = [];
        foreach ($ordered as $row) {
            $parent = $tops[$row['pid']] ?? null;
            $row['hidden'] = (int)($row['hidden'] ?? 0);
            $row['available'] = (bool)$row['status'] && (!$row['pid'] || !empty($parent['status']));
            $row['parent_hidden'] = !empty($parent['hidden']);
            if (($name !== '' && mb_stripos($row['name'], $name) === false)
                || (isset($search['status']) && $search['status'] !== '' && (int)$row['status'] !== (int)$search['status'])
                || (isset($search['hidden']) && $search['hidden'] !== '' && $row['hidden'] !== (int)$search['hidden'])) {
                continue;
            }
            $list[] = $row;
        }
        $this->ok(ApiResponse::page($list, count($list)) + [
            'tops' => array_map(static fn (array $row) => ['id' => (int)$row['id'], 'name' => $row['name']], array_values($tops)),
            'supports_hidden' => $supportsHidden,
            // 开发代理和后台自定义目录均不影响商城入口，使用服务端商城所在域名。
            'shop_url' => request()->domain() . '/#/',
        ]);
    }

    /**
     * 新建和编辑共用层级校验，防止以不同入口把分类挂到第三级。
     * @NodeAnotation(title="添加")
     */
    public function add()
    {
        $this->saveCategory(input('post.'), 0);
    }

    /**
     * 回显只读表单字段；隐藏跟随编辑权限，不增加越权的通用字段更新接口。
     * @NodeAnotation(title="编辑")
     */
    public function edit()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $this->saveCategory($param, $this->categoryId($param['id'] ?? null));
            return;
        }
        $fields = 'id,pid,name,icon,sort,status' . (ShopCategoryService::supportsHidden() ? ',hidden' : '');
        $row = ShopCategory::field($fields)->find($this->categoryId(input('id')));
        if (!$row) {
            $this->fail('分类不存在');
        }
        $this->ok(['row' => $row]);
    }

    /** 编辑时不接受非法 ID 或隐式截断的数值，避免错误请求落到其他分类。 */
    private function categoryId(mixed $value, bool $allowRoot = false): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string)$value)
            || (int)$value > 4294967295 || (!$allowRoot && (int)$value === 0)) {
            $this->fail('分类 ID 无效');
        }
        return (int)$value;
    }

    /** 只接受明确的开关值，避免缺失参数被转换为停用。 */
    private function flag(mixed $value): int
    {
        if (!in_array($value, [0, 1, '0', '1'], true)) {
            $this->fail('分类开关参数无效');
        }
        return (int)$value;
    }

    /** 父子关联写入与删除共用分类行锁，校验和保存之间不允许上级消失或变为子级。 */
    private function saveCategory(array $param, int $id): void
    {
        $name = is_string($param['name'] ?? null) ? trim($param['name']) : '';
        if ($name === '' || mb_strlen($name) > 60) {
            $this->fail('请填写分类名称（60字以内）');
        }
        $pid = $this->categoryId($param['pid'] ?? 0, true);
        if ($pid && $pid === $id) {
            $this->fail('上级分类不能选择自己');
        }
        $data = [
            'name' => $name, 'pid' => $pid, 'icon' => (string)($param['icon'] ?? ''),
            'sort' => (int)($param['sort'] ?? 0), 'status' => $this->flag($param['status'] ?? 1),
        ];
        if (array_key_exists('hidden', $param)) {
            $hidden = $this->flag($param['hidden']);
            if (ShopCategoryService::supportsHidden()) {
                $data['hidden'] = $hidden;
            } elseif ($hidden) {
                $this->fail('请先执行 update.sql 第 28 段再设置隐藏分类');
            }
        }
        try {
            Db::transaction(function () use ($id, $pid, $data) {
                $ids = array_filter([$id, $pid]);
                $locked = $ids ? Db::name('shop_category')->field('id,pid')->whereIn('id', $ids)
                    ->order('id')->lock(true)->select()->column('pid', 'id') : [];
                if ($id && !isset($locked[$id])) {
                    throw new \DomainException('分类不存在');
                }
                if ($pid && (!isset($locked[$pid]) || (int)$locked[$pid] !== 0)) {
                    throw new \DomainException('上级分类不存在或不是顶级分类');
                }
                if ($id && $pid && ShopCategory::field('id')->where('pid', $id)->find()) {
                    throw new \DomainException('该分类仍有下级，请先移走下级分类');
                }
                if ($id) {
                    ShopCategory::where('id', $id)->update($data + ['update_time' => time()]);
                } elseif (!(new ShopCategory())->save($data)) {
                    throw new \DomainException('添加分类失败');
                }
            });
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        add_log(($id ? '编辑' : '添加') . '商品分类：' . $name);
        $this->ok('', '保存成功');
    }

    /** 单行与批量共用参数，去重后按 ID 加锁，不能跳过失效项只提交半批。 */
    private function selectedIds(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        if (!$values || !array_is_list($values)) {
            $this->fail('请先选择分类');
        }
        $ids = [];
        foreach ($values as $value) {
            $id = $this->categoryId($value);
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** 确认整批仍存在后再写入，失败由外层事务统一回滚。 */
    private function lockSelected(array $ids): void
    {
        $rows = ShopCategory::field('id')->whereIn('id', $ids)->order('id')->lock(true)->select();
        if (count($rows) !== count($ids)) {
            throw new \DomainException('所选分类已发生变化，请刷新后重试');
        }
    }

    /**
     * 只有显式勾选全部下级且所有选中分类均无商品时，才允许整组删除。
     * @NodeAnotation(title="删除")
     */
    public function del()
    {
        $ids = $this->selectedIds(input('post.')['id'] ?? null);
        try {
            Db::transaction(function () use ($ids) {
                $this->lockSelected($ids);
                $child = ShopCategory::field('pid')->whereIn('pid', $ids)->whereNotIn('id', $ids)->find();
                if ($child) {
                    throw new \DomainException('分类（ID:' . $child['pid'] . '）仍有未选中的下级分类，本次未删除');
                }
                $product = ShopCommodity::field('category_id')->whereIn('category_id', $ids)->find();
                if ($product) {
                    throw new \DomainException('分类（ID:' . $product['category_id'] . '）下存在商品，请先移除或转移商品，本次未删除');
                }
                if (ShopCategory::whereIn('id', $ids)->delete() !== count($ids)) {
                    throw new \DomainException('删除失败，请刷新后重试');
                }
            });
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        // 日志标题限 100 字；完整 ID 列表写入正文，避免多选时已提交却因日志过长报错。
        add_log('删除商品分类，ID：' . implode(',', $ids), 0, '删除商品分类（' . count($ids) . ' 项）');
        $this->ok('', '删除成功');
    }

    /**
     * 只改勾选行，不覆盖未勾选下级的状态和隐藏配置。
     * @NodeAnotation(title="状态")
     */
    public function status()
    {
        $param = input('post.');
        $ids = $this->selectedIds($param['id'] ?? null);
        $status = $this->flag($param['status'] ?? null);
        try {
            Db::transaction(function () use ($ids, $status) {
                $this->lockSelected($ids);
                ShopCategory::whereIn('id', $ids)->where('status', '<>', $status)
                    ->update(['status' => $status, 'update_time' => time()]);
            });
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        }
        $action = $status ? '启用商品分类' : '停用商品分类';
        add_log($action . '，ID：' . implode(',', $ids), 0, $action . '（' . count($ids) . ' 项）');
        $this->ok('', '修改成功');
    }

    /** @NodeAnotation(title="排序") */
    public function sort()
    {
        $param = input('post.');
        $id = $this->categoryId($param['id'] ?? null);
        if (ShopCategory::where('id', $id)->save(['sort' => (int)$param['value']]) === false) {
            $this->fail('修改失败');
        }
        $this->ok('', '修改成功');
    }
}
