<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopOrder;
use app\common\model\ShopUser;
use app\common\model\ShopUserLevel;
use app\common\service\ShopOrderService;
use app\common\service\ShopService;
use app\common\service\ShopUserService;
use app\common\service\ShopSessionService;
use think\facade\Db;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/** @ControllerAnnotation(title="会员列表") */
class User extends CommonController
{
    /** 初始化会员模型。 */
    public function __construct()
    {
        $this->model = new ShopUser();
    }

    /** 查询会员列表，不返回密码及收款账号。 @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $search = $param['search'] ?? [];
        $where = [];
        foreach (['username', 'email'] as $key) {
            if (!empty($search[$key])) $where[] = [$key, 'like', '%' . trim($search[$key]) . '%'];
        }
        if (!empty($search['id'])) $where[] = ['id', '=', intval($search['id'])];
        if (isset($search['status']) && $search['status'] !== '') $where[] = ['status', '=', intval($search['status'])];
        $fields = 'id,username,email,phone,avatar,balance,total_recharge,level_id,pid,invite_code,status,login_time,login_ip,create_time,update_time';
        $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields]);
        $levels = array_format_key(ShopUserLevel::field('id,name')->select()->toArray(), 'id');
        foreach ($data['data'] as &$row) {
            $row['level_name'] = $levels[$row['level_id']]['name'] ?? '普通会员';
            $row['create_time_text'] = (string)$row['create_time'];
            $row['login_time_text'] = $row['login_time'] ? date('Y-m-d H:i:s', intval($row['login_time'])) : '-';
        }
        unset($row);
        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /** 编辑会员资料，密码重置时吊销前台登录态。 @NodeAnotation(title="编辑") */
    public function edit()
    {
        $id = intval(input('id'));
        $row = $this->model->field('id,username,email,phone,level_id,alipay,wechat')->find($id);
        if (!$row) $this->fail('会员不存在');
        if (request()->isGet()) {
            $levels = ShopUserLevel::field('id,name')->where('status', 1)->order('sort', 'asc')->select()->toArray();
            $this->ok(['row' => $row->toArray(), 'levels' => $levels]);
        }
        $param = input('post.');
        $email = trim((string)($param['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $this->fail('邮箱格式不正确');
        if ($email !== '' && $this->model->where('email', $email)->where('id', '<>', $id)->count()) $this->fail('邮箱已被其他会员占用');
        $levelId = intval($param['level_id'] ?? 0);
        if ($levelId > 0 && !(new ShopUserLevel())->field('id')->find($levelId)) $this->fail('会员等级不存在');
        $password = (string)($param['password'] ?? '');
        $data = ['email' => $email, 'phone' => trim((string)($param['phone'] ?? '')), 'level_id' => $levelId,
            'alipay' => trim((string)($param['alipay'] ?? '')), 'wechat' => trim((string)($param['wechat'] ?? ''))];
        if ($password !== '') {
            if (strlen($password) < 6 || strlen($password) > 20) $this->fail('新密码长度为6-20位');
            $data['password'] = password_hash($password, PASSWORD_BCRYPT);
            $data['withdraw_pwd_fail_count'] = 0;
            $data['withdraw_pwd_lock_until'] = 0;
        }
        $saved = Db::transaction(function () use ($data, $id) {
            // 持锁读取当前完整编辑字段，避免基于旧快照误判字段未变化。
            $locked = $this->model->field('id,email,phone,level_id,alipay,wechat,password,withdraw_pwd_fail_count,withdraw_pwd_lock_until')->where('id', $id)->lock(true)->findOrFail();
            if ($locked->save($data) === false) return false;
            if (isset($data['password'])) ShopSessionService::revokeAll($id);
            return true;
        });
        if (!$saved) $this->fail('修改失败');
        add_log('编辑会员：' . $row['username'] . ($password !== '' ? '（重置了密码）' : ''));
        $this->ok('', '修改成功');
    }

    /** 余额调整统一走流水服务，保证资金变动可审计。 @NodeAnotation(title="余额调整") */
    public function adjust()
    {
        $param = input('post.');
        $row = $this->model->field('id,username')->find(intval($param['id'] ?? 0));
        if (!$row) $this->fail('会员不存在');
        $type = intval($param['type'] ?? 1) === 1 ? 1 : 0;
        $amount = floatval($param['amount'] ?? 0);
        $log = trim((string)($param['log'] ?? ''));
        if ($amount <= 0) $this->fail('请填写调整金额');
        if ($log === '') $this->fail('请填写调整原因（写入流水备注）');
        try {
            ShopUserService::changeBalance(intval($row['id']), ShopService::toFen($amount), $type, 'adjust', $log . '（后台调整）');
            $error = '';
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== '') $this->fail($error);
        add_log('调整会员余额：' . $row['username'] . '，' . ($type === 1 ? '收入' : '支出') . ' ¥' . $amount . '，原因：' . $log);
        $this->ok('', '调整成功');
    }

    /** 禁止删除有已支付订单或余额的会员。 @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
        $hasOrder = (new ShopOrder())->where('user_id', 'in', $ids)->where('status', 'in', [ShopOrderService::STATUS_PAID, ShopOrderService::STATUS_DELIVERED, ShopOrderService::STATUS_REFUND_PENDING, ShopOrderService::STATUS_REFUNDED])->count();
        if ($hasOrder) $this->fail('选中会员存在已支付订单，不可删除（可改为封禁）');
        if ($this->model->where('id', 'in', $ids)->where('balance', '>', 0)->count()) $this->fail('选中会员中存在余额不为0的账号，请先调整余额为0再删除');
        if (!$this->model->where('id', 'in', $ids)->where('balance', '=', 0)->delete()) $this->fail('删除失败');
        add_log('删除会员，ID：' . implode(',', $ids));
        $this->ok('', '删除成功');
    }

    /** 封禁会员时吊销其前台登录态。 @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $id = intval($param['id'] ?? 0);
        $status = intval($param['status'] ?? 0);
        $saved = Db::transaction(function () use ($id, $status) {
            $row = $this->model->field('id,status')->where('id', $id)->lock(true)->find();
            if (!$row || $row->save(['status' => $status]) === false) return false;
            if ($status !== 1) ShopSessionService::revokeAll($id);
            return true;
        });
        if (!$saved) $this->fail('修改失败');
        add_log('修改会员状态，ID：' . $id);
        $this->ok('', '修改成功');
    }
}
