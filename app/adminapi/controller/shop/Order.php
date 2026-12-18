<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\model\ShopCommodity;
use app\common\model\ShopOrder;
use app\common\model\ShopOrderRefund;
use app\common\model\ShopUser;
use app\common\service\ShopCommissionReversalService;
use app\common\service\ShopLatePayService;
use app\common\service\ShopOrderRefundService;
use app\common\service\ShopOrderService;
use app\common\service\ShopPurchaseFields;
use app\common\service\ShopService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/**
 * @ControllerAnnotation(title="订单管理")
 */
class Order extends CommonController
{
    /** 初始化业务模型。 */
    public function __construct()
    {
        $this->model = new ShopOrder();
    }

    /**
     * 订单列表
     
     * @NodeAnotation(title="列表", auth=true)
     */
    public function index()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $param['page'] = max(1, intval($param['page'] ?? 1));
            $param['limit'] = max(1, min(100, intval($param['pageSize'] ?? $param['limit'] ?? 20)));
            try {
                $where = $this->orderFilters($param);
            } catch (\InvalidArgumentException $e) {
                $this->fail($e->getMessage());
            }

            // 卡密内容和查询密码只在对应详情中使用，不随列表返回。
            $fields = 'id,trade_no,commodity_name,sku_name,card_id,card_num,pay_amount,amount,pay_cost,pay_name,contact,user_id,status,create_time,pay_time';
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields]);
            // 仅批量查询当前页会员，保留游客和已删除会员的订单。
            $userIds = array_values(array_unique(array_filter(array_column($data['data'], 'user_id'))));
            $usernames = $userIds ? ShopUser::where('id', 'in', $userIds)->column('username', 'id') : [];
            $list = [];
            foreach ($data['data'] as $row) {
                $row['username'] = $usernames[$row['user_id']] ?? '';
                $row['create_time_text'] = (string)$row['create_time'];
                $row['pay_time_text'] = $row['pay_time'] ? date('Y-m-d H:i:s', intval($row['pay_time'])) : '-';
                $list[] = $row;
            }
            $data['data'] = $list;
            $this->ok(['items' => $data['data'], 'total' => $data['count']]);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 订单详情（弹窗）
     
     * @NodeAnotation(title="详情", auth=true)
     */
    public function detail()
    {
        $row = $this->model->field('id,trade_no,user_id,commodity_id,commodity_name,commodity_cover,sku_id,sku_name,card_id,card_num,unit_price,amount,coupon_id,coupon_money,pay_id,pay_name,pay_cost,pay_amount,pay_trade_no,status,secret,contact,`from`,rebate,ip,device,create_time,update_time,pay_time,delivery_time')->find(input('id'));
        if (!$row) {
            $this->fail('订单不存在');
        }
        $purchaseData = [];
        if (ShopPurchaseFields::supported()) {
            $purchaseData = ShopPurchaseFields::display(ShopOrder::where('id', $row['id'])->value('purchase_data'));
        }
        $user = $row['user_id'] > 0 ? ShopUser::field('id,username,email')->find($row['user_id']) : null;
        $commodity = ShopCommodity::field('id,name,delivery_way')->find($row['commodity_id']);
        $refund = ShopOrderRefund::field('order_id,amount,method,reason,gateway_no,admin_id,confirm_admin_id,refunded_at,create_time')
            ->where('order_id', $row['id'])->find();
        $payment = $row['pay_time'] && ShopService::toFen($row['pay_amount']) > 0
            ? ShopOrderRefundService::paymentEvidence($row->toArray()) : ['method' => null, 'text' => '无实付凭证'];
        // API 应用路径与旧后台别名不同，直接按共享权限节点判断。
        $canRefund = \app\common\service\RoleService::auth('shop.order/refund') === true;
        $canLatePay = \app\common\service\RoleService::auth('shop.order/latepay') === true;
        $this->ok([
            'row' => $row, 'user' => $user, 'commodity' => $commodity, 'refund' => $refund,
            'purchase_data' => $purchaseData,
            'payment' => $payment,
            'refundEvidence' => $refund ? ShopOrderRefundService::refundEvidence($refund->toArray(), $row->toArray()) : '',
            'showStartRefund' => $canRefund && $payment['method'] !== null && in_array(intval($row['status']), [1, 2], true),
            'showConfirmRefund' => $canRefund && $refund && intval($row['status']) === ShopOrderService::STATUS_REFUND_PENDING,
            // 迟到支付与佣金冲销只对有对应权限的管理员展示，金额与流水均为服务端快照。
            'latepay' => $canLatePay ? ShopLatePayService::listOfOrder(intval($row['id'])) : [],
            'commission_reversal' => $canRefund || $canLatePay
                ? ShopCommissionReversalService::ofOrder(intval($row['id'])) : null,
        ]);
    }

    /**
     * 迟到支付待对账列表：订单关闭/退款后仍到账的成功支付，资金已到账但未发货。
     * @NodeAnotation(title="迟到支付对账")
     */
    public function latepay()
    {
        if (!request()->isPost()) {
            $this->fail('请求方法不受支持');
        }
        $param = input('post.');
        $search = $param['search'] ?? [];
        if (!is_array($search)) {
            $this->fail('筛选条件格式错误');
        }
        $where = [];
        if (!empty($search['trade_no'])) {
            $where[] = ['trade_no', 'like', '%' . trim((string)$search['trade_no']) . '%'];
        }
        if (!empty($search['pay_trade_no'])) {
            $where[] = ['pay_trade_no', 'like', '%' . trim((string)$search['pay_trade_no']) . '%'];
        }
        if (isset($search['status']) && $search['status'] !== '') {
            if (!in_array((string)$search['status'], ['0', '1', '2'], true)) {
                $this->fail('筛选状态不正确');
            }
            $where[] = ['status', '=', intval($search['status'])];
        }
        if (!empty($search['time'])) {
            $range = explode(' - ', (string)$search['time'], 2);
            $start = strtotime($range[0]);
            $end = strtotime($range[1] ?? '');
            if ($start === false || $end === false || $end < $start) {
                $this->fail('请选择有效的到账时间范围');
            }
            $where[] = ['notify_time', 'between', [$start, $end]];
        }
        $fields = 'id,order_id,trade_no,user_id,origin_status,pay_id,pay_name,order_amount,notify_amount,pay_trade_no,notify_time,status,refund_no,handled_at,note,create_time';
        $data = (new \app\common\model\ShopOrderLatePay())->buildTableParames($param, $where, '', [], ['field', $fields]);
        $this->ok(['items' => $data['data'], 'total' => $data['count']]);
    }

    /**
     * 登记迟到支付已在平台原路退款（金额必须等于到账金额）。
     * @NodeAnotation(title="确认迟到支付已退款")
     */
    public function latepayconfirm()
    {
        if (!request()->isPost()) {
            $this->fail('请从迟到支付对账列表操作');
        }
        $id = intval(input('post.id'));
        $adminId = intval(request()->userInfo['id']);
        try {
            ShopLatePayService::confirm($id, $adminId, (string)input('post.refund_no/s', ''), (string)input('post.amount/s', ''));
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            trace('迟到支付退款登记失败，记录ID：' . $id . '，' . $e->getMessage(), 'error');
            $this->fail('登记失败，请刷新后核对当前处理状态');
        }
        add_log('迟到支付登记原路退款，记录ID：' . $id);
        $this->ok(null, '已记录平台退款结果');
    }

    /**
     * 核销迟到支付（确属无需退款），必须填写说明。
     * @NodeAnotation(title="核销迟到支付")
     */
    public function latepaywriteoff()
    {
        if (!request()->isPost()) {
            $this->fail('请从迟到支付对账列表操作');
        }
        $id = intval(input('post.id'));
        $adminId = intval(request()->userInfo['id']);
        try {
            ShopLatePayService::writeOff($id, $adminId, (string)input('post.note/s', ''));
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            trace('迟到支付核销失败，记录ID：' . $id . '，' . $e->getMessage(), 'error');
            $this->fail('核销失败，请刷新后核对当前处理状态');
        }
        add_log('核销迟到支付，记录ID：' . $id);
        $this->ok(null, '已核销该笔到账');
    }

    /**
     * 佣金冲销记录列表：退款时余额不足导致待追偿的记录在此重试或人工核销。
     * @NodeAnotation(title="佣金冲销")
     */
    public function commissionreversal()
    {
        if (!request()->isPost()) {
            $this->fail('请求方法不受支持');
        }
        $param = input('post.');
        $search = $param['search'] ?? [];
        if (!is_array($search)) {
            $this->fail('筛选条件格式错误');
        }
        $where = [];
        if (!empty($search['trade_no'])) {
            $where[] = ['trade_no', 'like', '%' . trim((string)$search['trade_no']) . '%'];
        }
        if (!empty($search['parent_id'])) {
            $where[] = ['parent_id', '=', intval($search['parent_id'])];
        }
        if (isset($search['status']) && $search['status'] !== '') {
            if (!in_array((string)$search['status'], ['0', '1', '2'], true)) {
                $this->fail('筛选状态不正确');
            }
            $where[] = ['status', '=', intval($search['status'])];
        }
        $fields = 'id,order_id,trade_no,buyer_id,parent_id,bill_id,amount,source,status,admin_id,handled_at,note,create_time';
        $data = (new \app\common\model\ShopCommissionReversal())->buildTableParames($param, $where, '', [], ['field', $fields]);
        $this->ok(['items' => $data['data'], 'total' => $data['count']]);
    }

    /**
     * 重试待追偿的佣金冲销：推广人余额补足后扣回。
     * @NodeAnotation(title="重试佣金冲销")
     */
    public function commissionreversalretry()
    {
        if (!request()->isPost()) {
            $this->fail('请从佣金冲销列表操作');
        }
        $id = intval(input('post.id'));
        $adminId = intval(request()->userInfo['id']);
        try {
            $message = ShopCommissionReversalService::retry($id, $adminId);
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            trace('佣金冲销重试失败，记录ID：' . $id . '，' . $e->getMessage(), 'error');
            $this->fail('冲销失败，请刷新后核对当前处理状态');
        }
        add_log('重试佣金冲销，记录ID：' . $id . '，' . $message);
        $this->ok(null, $message);
    }

    /**
     * 人工核销待追偿的佣金冲销记录，必须填写说明。
     * @NodeAnotation(title="人工核销佣金")
     */
    public function commissionreversalwriteoff()
    {
        if (!request()->isPost()) {
            $this->fail('请从佣金冲销列表操作');
        }
        $id = intval(input('post.id'));
        $adminId = intval(request()->userInfo['id']);
        try {
            ShopCommissionReversalService::writeOff($id, $adminId, (string)input('post.note/s', ''));
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            trace('佣金冲销人工核销失败，记录ID：' . $id . '，' . $e->getMessage(), 'error');
            $this->fail('核销失败，请刷新后核对当前处理状态');
        }
        add_log('人工核销佣金冲销，记录ID：' . $id);
        $this->ok(null, '已记录人工核销');
    }

    /**
     * 登记整单退款或确认平台已退款；只接受后台 POST，金额与渠道在服务端复核。
     * @NodeAnotation(title="整单退款")
     */
    public function refund()
    {
        if (!request()->isPost()) {
            $this->fail('请从订单详情操作');
        }
        $id = intval(input('post.id'));
        $adminId = intval(request()->userInfo['id']);
        $action = input('post.action/s');
        try {
            if ($action === 'start') {
                $done = ShopOrderRefundService::start($id, $adminId, input('post.reason/s'));
                $message = $done ? '退款已退回会员余额' : '已登记，请在支付平台完成退款后确认';
            } elseif ($action === 'confirm') {
                ShopOrderRefundService::confirm($id, $adminId, input('post.gateway_no/s'), input('post.amount/s'));
                $message = '已记录平台退款结果';
            } else {
                throw new \DomainException('退款操作无效');
            }
        } catch (\DomainException $e) {
            $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            trace('订单退款失败，订单ID：' . $id . '，' . $e->getMessage(), 'error');
            $this->fail('退款处理失败，请刷新并核对当前退款状态');
        }
        add_log('订单退款操作：' . $action . '，订单ID：' . $id . '，' . $message);
        $this->ok(null, $message);
    }

    /**
     * 发货页（手动填发货内容 / 自动商品重试发卡）
     
     * @NodeAnotation(title="发货", auth=true)
     */
    public function deliver()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $row = $this->model->field('id,trade_no,status')->find(intval($param['id']));
            if (!$row) {
                $this->fail('订单不存在');
            }
            try {
                if (intval($param['mode'] ?? 0) === 1) {
                    // 自动商品重试发卡
                    $ok = ShopOrderService::adminRetryDeliver($row->toArray());
                    add_log('重试发卡，订单：' . $row['trade_no'] . '，结果：' . ($ok ? '成功' : '卡密不足'));
                } else {
                    ShopOrderService::adminDeliver($row->toArray(), (string)($param['secret'] ?? ''));
                    $ok = true;
                }
            } catch (\Throwable $e) {
                $this->fail($e->getMessage());
            }
            // 响应会中断请求，避免被业务异常处理误捕获。
            if (!$ok) {
                $this->fail('卡密库存不足，请先补卡');
            }
            add_log('订单发货成功：' . $row['trade_no']);
            $this->ok(null, '发货成功');
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 关闭订单（仅待支付）
     
     * @NodeAnotation(title="关闭订单", auth=true)
     */
    public function close()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $row = $this->model->field('id,trade_no,status')->find(intval($param['id']));
            if (!$row) {
                $this->fail('订单不存在');
            }
            if (!ShopOrderService::closeOrder($row->toArray())) $this->fail('订单状态已变化，请刷新后重试');
            add_log('关闭订单：' . $row['trade_no']);
            $this->ok(null, '订单已关闭');
        }
    }

    /**
     * 仅删除已关闭订单；待支付订单须先走关单流程归还优惠券。
     
     * @NodeAnotation(title="删除", auth=true)
     */
    public function del()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            $notClosed = $this->model->where('id', 'in', $ids)->where('status', '<>', ShopOrderService::STATUS_CLOSED)->count();
            if ($notClosed > 0) {
                $this->fail('仅已关闭订单可删除，请检查选中的订单');
            }
            $res = $this->model->where('id', 'in', $ids)->where('status', ShopOrderService::STATUS_CLOSED)->delete();
            if ($res) {
                add_log('删除订单，ID：' . implode(',', $ids));
                $this->ok(null, '删除成功');
            }
            $this->fail('删除失败');
        }
    }

    /**
     * 导出筛选命中的订单（不跟随分页）；多读一条检测超限，避免静默漏单。
     * @NodeAnotation(title="导出")
     */
    public function export()
    {
        if (!request()->isPost()) {
            $this->fail('请从订单列表提交导出请求');
        }
        try {
            $where = $this->orderFilters(input('post.'));
        } catch (\InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }
        $limit = 5000;
        $fields = 'id,trade_no,commodity_name,sku_name,card_id,card_num,unit_price,amount,coupon_money,pay_cost,pay_amount,pay_name,pay_trade_no,status,contact,user_id,create_time,pay_time';
        $rows = $this->model->field($fields)->where($where)->order('id', 'desc')->limit($limit + 1)->select();
        if ($rows->isEmpty()) {
            $this->fail('当前筛选条件下没有可导出的订单');
        }
        if ($rows->count() > $limit) {
            $this->fail('单次最多导出5000条订单，请缩小筛选范围后重试');
        }

        $statusText = [0 => '待支付', 1 => '已支付待发货', 2 => '已发货', 3 => '已关闭', 4 => '待确认退款', 5 => '已退款'];
        $refunds = array_column(ShopOrderRefund::field('order_id,amount,method,gateway_no,refunded_at')
            ->where('order_id', 'in', $rows->column('id'))->select()->toArray(), null, 'order_id');
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['订单号', '商品', '规格', '预选卡密', '数量', '单价', '商品金额', '优惠', '支付手续费', '实付', '支付方式', '状态', '联系方式', '会员ID', '下单时间', '支付时间', '平台支付流水', '退款金额', '退款方式', '平台退款流水', '退款确认时间'], ',', '"', '');
        foreach ($rows as $row) {
            $refund = $refunds[$row['id']] ?? null;
            fputcsv($stream, [
                $this->csvText((string)$row['trade_no']),
                $this->csvText((string)$row['commodity_name']),
                $this->csvText((string)$row['sku_name']),
                intval($row['card_id'] ?? 0) ?: '',
                $row['card_num'],
                $row['unit_price'],
                $row['amount'],
                $row['coupon_money'],
                $row['pay_cost'],
                $row['pay_amount'],
                $this->csvText((string)$row['pay_name']),
                $statusText[intval($row['status'])] ?? '未知',
                $this->csvText((string)$row['contact']),
                intval($row['user_id']) ?: '游客',
                $row['create_time'],
                $row['pay_time'] ? date('Y-m-d H:i:s', intval($row['pay_time'])) : '',
                $this->csvText((string)$row['pay_trade_no']),
                !empty($refund['refunded_at']) ? $refund['amount'] : '',
                $refund ? (intval($refund['method']) === ShopOrderRefundService::BALANCE ? '余额退回' : '平台原路退款') : '',
                $this->csvText((string)($refund['gateway_no'] ?? '')),
                !empty($refund['refunded_at']) ? date('Y-m-d H:i:s', intval($refund['refunded_at'])) : '',
            ], ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="orders_' . date('YmdHis') . '.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** 列表与导出共用筛选；无效的非空条件直接提示，避免因参数写错而导出全量。 */
    protected function orderFilters(array $param): array
    {
        $search = $param['search'] ?? [];
        if (!is_array($search)) {
            throw new \InvalidArgumentException('筛选条件格式错误');
        }
        $where = [];
        foreach (['trade_no', 'contact', 'commodity_id', 'status', 'user_id', 'time'] as $field) {
            $value = $search[$field] ?? '';
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException('筛选条件格式错误');
            }
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            if ($field === 'trade_no' || $field === 'contact') {
                $where[] = [$field, 'like', '%' . $value . '%'];
            } elseif ($field === 'time') {
                $range = explode(' - ', $value, 2);
                $start = strtotime($range[0]);
                $end = strtotime($range[1] ?? '');
                if ($start === false || $end === false || $end < $start) {
                    throw new \InvalidArgumentException('请选择有效的下单时间范围');
                }
                $where[] = ['create_time', 'between', [$start, $end]];
            } else {
                if (!ctype_digit($value) || ($field === 'status' && !in_array($value, ['0', '1', '2', '3', '4', '5'], true))) {
                    throw new \InvalidArgumentException('筛选条件格式错误');
                }
                $where[] = [$field, '=', intval($value)];
            }
        }
        return $where;
    }

    /** 保护可编辑文本列，避免表格软件把导出的内容当公式执行。 */
    protected function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|[\s\x00-\x1F]*[=+@-])/u', $value) === 1 ? "'" . $value : $value;
    }
}
