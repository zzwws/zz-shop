<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopUserLevel;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/**
 * @ControllerAnnotation(title="会员等级")
 */
class Level extends CommonController
{
    public function __construct()
    {
        $this->model = new ShopUserLevel();
    }

    /**
     * 等级列表
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
            $param = input('post.');
            $where = [];
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', 'id,name,recharge,discount,commission,sort,status,create_time,update_time']);
            $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
        
    }

    /**
     * 添加等级
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
            $param = input('post.');
            $data = $this->buildData($param);
            $res = $this->model->save($data);
            if ($res) {
                add_log('添加会员等级：' . $data['name']);
                $this->ok('', '添加成功');
            }
            $this->fail('添加失败');
        
    }

    /**
     * 编辑等级
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $row = $this->model->field('id,name,recharge,discount,commission,sort,status,create_time,update_time')->find(intval($param['id']));
            if (!$row) {
                $this->fail('等级不存在');
            }
            $data = $this->buildData($param, intval($row['id']));
            $res = $row->save($data);
            if ($res !== false) {
                // 等级规则变更后全量重算（门槛调整可能引起升降级），分批处理防大表超时
                \app\common\model\ShopUser::field('id')->chunk(500, function ($users) {
                    foreach ($users as $user) {
                        \app\common\service\ShopUserService::syncLevel(intval($user['id']));
                    }
                });
                add_log('编辑会员等级：' . $data['name']);
                $this->ok('', '修改成功');
            }
            $this->fail('修改失败');
        }
        $row = $this->model->field('id,name,recharge,discount,commission,sort,status,create_time,update_time')->find(input('id'));
        if (!$row) {
            $this->fail('等级不存在');
        }
        $this->ok(['row' => $row]);
    }

    /**
     * 删除等级（其下会员自动回落为默认等级）
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            $res = $this->model->where('id', 'in', $ids)->delete();
            if ($res) {
                // 归属被删等级的会员重算等级（0=默认）
                $users = \app\common\model\ShopUser::field('id')->where('level_id', 'in', $ids)->select();
                foreach ($users as $user) {
                    \app\common\service\ShopUserService::syncLevel(intval($user['id']));
                }
                add_log('删除会员等级，ID：' . implode(',', $ids));
                $this->ok('', '删除成功');
            }
            $this->fail('删除失败');
        
    }

    /**
     * 启用/停用
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
            $param = input('post.');
            $res = $this->model->where('id', intval($param['id']))->save(['status' => intval($param['status'])]);
            if ($res !== false) {
                $this->ok('', '修改成功');
            }
            $this->fail('修改失败');
        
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
     * 表单数据组装（等级互斥校验：同一成长值门槛只允许一个等级）
     * @param array $param
     * @return array
     */
    protected function buildData(array $param, int $excludeId = 0): array
    {
        $name = trim((string)($param['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 32) {
            $this->fail('请填写等级名称（32字以内）');
        }
        $recharge = sprintf('%.2f', floatval($param['recharge'] ?? 0));
        $discount = floatval($param['discount'] ?? 100);
        if ($discount <= 0 || $discount > 100) {
            $this->fail('折扣须在 0-100 之间（100为不打折）');
        }
        $commission = floatval($param['commission'] ?? 0);
        if ($commission < 0 || $commission > 100) {
            $this->fail('佣金比例须在 0-100 之间');
        }
        // 门槛查重（排除自身），保证"按成长值取最高档"逻辑无歧义
        $dup = $this->model->where('recharge', $recharge);
        if ($excludeId > 0) {
            $dup = $dup->where('id', '<>', $excludeId);
        }
        if ($dup->count()) {
            $this->fail('已存在相同成长值门槛的等级');
        }
        return [
            'name' => $name,
            'recharge' => $recharge,
            'discount' => sprintf('%.2f', $discount),
            'commission' => sprintf('%.2f', $commission),
            'sort' => intval($param['sort'] ?? 0),
            'status' => intval($param['status'] ?? 1),
        ];
    }
}
