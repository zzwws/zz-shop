<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopWithdraw;
use app\common\model\ShopUser;
use app\common\service\ShopWithdrawService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/** @ControllerAnnotation(title="提现管理") */
class Withdraw extends CommonController
{
    /** 初始化提现模型。 */
    public function __construct()
    {
        $this->model = new ShopWithdraw();
    }

    /** 提现列表只返回脱敏账号，避免完整收款信息泄露。 @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $search = $param['search'] ?? [];
        $where = [];
        if (!empty($search['trade_no'])) $where[] = ['trade_no', 'like', '%' . trim($search['trade_no']) . '%'];
        if (!empty($search['user_id'])) $where[] = ['user_id', '=', intval($search['user_id'])];
        if (isset($search['status']) && $search['status'] !== '') $where[] = ['status', '=', intval($search['status'])];
        $fields = 'id,trade_no,user_id,amount,fee,real_amount,type,account,status,message,create_time,update_time';
        $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields]);
        // 分页后批量读取会员，历史记录仍保留原会员 ID。
        $userIds = array_values(array_unique(array_filter(array_column($data['data'], 'user_id'))));
        $usernames = $userIds ? ShopUser::where('id', 'in', $userIds)->column('username', 'id') : [];
        foreach ($data['data'] as &$row) {
            $row['username'] = $usernames[$row['user_id']] ?? '';
            $row['type_name'] = ShopWithdrawService::typeName(intval($row['type']));
            $row['status_name'] = [0 => '处理中', 1 => '已打款', 2 => '已驳回'][$row['status']] ?? $row['status'];
            $row['create_time_text'] = (string)$row['create_time'];
            $row['account_mask'] = $row['account'] ? (mb_strlen($row['account']) <= 6 ? '****' : mb_substr($row['account'], 0, 3) . '****' . mb_substr($row['account'], -3)) : '-';
            unset($row['account']);
        }
        unset($row);
        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /** 确认线下打款，事务和状态校验交由公共服务处理。 @NodeAnotation(title="打款") */
    public function approve()
    {
        $param = input('post.');
        try {
            ShopWithdrawService::approve(intval($param['id'] ?? 0), (string)($param['message'] ?? ''));
            $error = '';
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== '') $this->fail($error);
        add_log('提现打款，单号：' . (ShopWithdraw::where('id', intval($param['id']))->value('trade_no') ?: $param['id']));
        $this->ok('', '已标记为打款完成');
    }

    /** 驳回并通过公共服务退回余额。 @NodeAnotation(title="驳回") */
    public function reject()
    {
        $param = input('post.');
        try {
            ShopWithdrawService::reject(intval($param['id'] ?? 0), (string)($param['message'] ?? ''));
            $error = '';
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== '') $this->fail($error);
        add_log('提现驳回，单号：' . (ShopWithdraw::where('id', intval($param['id']))->value('trade_no') ?: $param['id']));
        $this->ok('', '已驳回，余额已退回会员账户');
    }

    /** 删除已完成的提现记录，处理中的申请不得删除。 @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
        $pending = $this->model->where('id', 'in', $ids)->where('status', 0)->count();
        if ($pending) $this->fail('选中记录中有 ' . $pending . ' 条处理中的申请，请先打款或驳回');
        $res = $this->model->where('id', 'in', $ids)->where('status', '<>', 0)->delete();
        if (!$res) $this->fail('删除失败');
        add_log('删除提现记录，ID：' . implode(',', $ids));
        $this->ok('', '删除成功');
    }
}
