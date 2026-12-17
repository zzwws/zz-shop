<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopUserRecharge;
use app\common\model\ShopUser;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/** @ControllerAnnotation(title="充值记录") */
class Recharge extends CommonController
{
    /** 初始化充值模型。 */
    public function __construct()
    {
        $this->model = new ShopUserRecharge();
    }

    /** 充值记录列表。 @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $search = $param['search'] ?? [];
        $where = [];
        if (!empty($search['trade_no'])) $where[] = ['trade_no', 'like', '%' . trim($search['trade_no']) . '%'];
        if (!empty($search['user_id'])) $where[] = ['user_id', '=', intval($search['user_id'])];
        if (isset($search['status']) && $search['status'] !== '') $where[] = ['status', '=', intval($search['status'])];
        if (!empty($search['time'])) {
            $time = explode(' - ', $search['time']);
            if (count($time) !== 2 || strtotime($time[0]) === false || strtotime($time[1]) === false) $this->fail('时间范围不正确');
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }
        $fields = 'id,trade_no,user_id,amount,gift,pay_id,pay_name,pay_cost,pay_amount,pay_trade_no,status,ip,create_time,update_time,pay_time';
        $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields]);
        // 分页后批量读取会员，避免关联表影响原有筛选和排序。
        $userIds = array_values(array_unique(array_filter(array_column($data['data'], 'user_id'))));
        $usernames = $userIds ? ShopUser::where('id', 'in', $userIds)->column('username', 'id') : [];
        foreach ($data['data'] as &$row) {
            $row['username'] = $usernames[$row['user_id']] ?? '';
            $row['create_time_text'] = (string)$row['create_time'];
        }
        unset($row);
        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /** 删除未支付充值记录，已支付资金凭证必须保留。 @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
        $paid = $this->model->where('id', 'in', $ids)->where('status', 1)->count();
        if ($paid) $this->fail('选中记录中有 ' . $paid . ' 条已支付充值单，不可删除');
        $res = $this->model->where('id', 'in', $ids)->where('status', '<>', 1)->delete();
        if (!$res) $this->fail('删除失败');
        add_log('删除充值记录，ID：' . implode(',', $ids));
        $this->ok('', '删除成功');
    }
}
