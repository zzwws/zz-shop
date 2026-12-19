<?php

namespace app\api\controller;

use app\common\model\ShopOrder;
use app\common\service\ShopCardFileService;
use app\common\service\ShopOrderCaptchaService;
use app\common\service\ShopOrderService;
use app\common\service\ShopPayService;
use app\common\service\ShopPurchaseFields;

/**
 * 订单接口：下单/继续支付/游客查询/我的订单/取消
 */
class Order extends Base
{
    /** 根据当前登录态和购买条件返回只读报价；优惠码走请求体，不放在 URL 中。 */
    public function quote()
    {
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        try {
            $quote = ShopOrderService::quote($this->params(), $this->user());
        } catch (\DomainException $e) {
            $this->apiError($e);
        }
        $this->ok($quote);
    }

    /** 仅返回图片和短期令牌，不返回答案；关闭开关后旧页面也能恢复购买。 */
    public function captcha()
    {
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        if (!ShopOrderCaptchaService::enabled()) {
            $this->fail('未启用下单图形验证码', null, ShopOrderCaptchaService::DISABLED);
        }
        try {
            $challenge = ShopOrderCaptchaService::issue($this->user());
        } catch (\DomainException $e) {
            $this->apiError($e);
        }
        $this->ok($challenge, 'ok', ['Cache-Control' => 'no-store']);
    }

    /**
     * 下单（游客或会员通用）
     * 参数：commodity_id/num/contact/password(查询密码,商品开启自定义时必填)/coupon_code/pay_id/request_no
     * 返回：order订单行 + pay.type = free(0元直发) / balance(余额已支付) / url(需跳转收银台)
     */
    public function create()
    {
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        $param = $this->params();
        // 自定义购买信息可能包含个人资料，不接受 URL 参数，避免落入访问日志。
        if (array_key_exists('purchase_data', $_GET) || array_key_exists('purchase_version', $_GET)) {
            $this->fail('购买信息请通过请求体提交');
        }
        $user = $this->user();
        try {
            if (ShopOrderCaptchaService::enabled()) {
                ShopOrderCaptchaService::assertValid($param, $user);
            }
            $result = ShopOrderService::createOrder($param, $user);
        } catch (\DomainException $e) {
            $code = in_array($e->getCode(), [ShopOrderService::QUOTE_CHANGED, ShopOrderCaptchaService::REQUIRED], true) ? $e->getCode() : -1;
            $this->fail($e->getMessage(), null, $code, $code === ShopOrderService::QUOTE_CHANGED ? 409 : 200);
        } catch (\Throwable $e) {
            // 购买信息可能包含个人资料，数据库异常不得回显参数或 SQL。
            trace('订单创建失败：' . get_class($e), 'error');
            $this->fail('下单暂时不可用，请稍后重试');
        }
        $this->ok([
            'order' => $this->sanitize($result['order']),
            'pay' => $result['pay'],
            // 兼容旧客户端下单响应；联系方式模式下该字段为空。
            'query_password' => (string)$result['order']['query_password'],
        ], '下单成功', ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 继续支付：未支付订单重新获取支付地址（游客凭订单号或联系方式，会员凭归属）
     * 参数：identify、password（自设密码的订单必填），只接受请求体，避免凭证落入URL与访问日志
     */
    public function pay()
    {
        $param = $this->credentialBody();
        $order = $this->findOrder(
            $this->queryIdentify($param),
            $this->bodyString($param, 'password'),
            $this->bodyString($param, 'trade_no')
        );
        if (intval($order['status']) !== ShopOrderService::STATUS_UNPAID) {
            $this->fail('订单不是待支付状态');
        }
        try {
            $pay = ShopPayService::submit(ShopPayService::payOf(intval($order['pay_id'])), $order, $this->user());
        } catch (\Throwable $e) {
            $this->apiError($e);
        }
        // 余额支付已当场入账，返回刷新后的订单
        if (($pay['type'] ?? '') === 'balance') {
            $order = ShopOrder::where('id', $order['id'])->find()->toArray();
        }
        $this->ok([
            'order' => $this->sanitize($order),
            'pay' => $pay,
        ], 'ok', ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 订单查询：订单号或联系方式定位订单，自设查询密码的订单再补填密码。
     * 只取请求体：URL 传参不再生效，避免联系方式与密码落入浏览器历史与访问日志。
     */
    public function query()
    {
        $param = $this->credentialBody();
        $identify = $this->queryIdentify($param);
        $user = $this->user();
        // 已登录会员按归属直接查看自己的订单，不要求再填凭证。
        if ($user && $identify !== '') {
            $own = ShopOrder::where('trade_no', trim($identify))->where('user_id', $user['id'])->find();
            if ($own) {
                $this->ok($this->sanitize($own->toArray()), 'ok', ['Cache-Control' => 'private, no-store']);
            }
        }
        $result = $this->queryGuarded($identify, $this->bodyString($param, 'password'));
        if (!empty($result['need_password'])) {
            $this->fail('该订单需要查询密码', null, ShopOrderService::QUERY_NEED_PASSWORD);
        }
        if (empty($result['order'])) {
            $this->fail('订单不存在或凭证不正确');
        }
        $this->ok($this->sanitize($result['order']), 'ok', ['Cache-Control' => 'private, no-store']);
    }

    /** 已发生支付的状态既是导出白名单，也是 CSV 状态文案的唯一来源。 */
    private const PURCHASE_STATUSES = [
        ShopOrderService::STATUS_PAID => '已支付待发货',
        ShopOrderService::STATUS_DELIVERED => '已完成',
        ShopOrderService::STATUS_REFUND_PENDING => '退款处理中',
        ShopOrderService::STATUS_REFUNDED => '已退款',
    ];

    /** 只接受站点时区的自然日，避免 PHP 自动把 2 月 30 日等无效日期滚到次月。 */
    private function orderDate(mixed $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            $this->fail('下单日期格式应为 YYYY-MM-DD');
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$day || $day->format('Y-m-d') !== $value || $day->format('Y') === '0000') {
            $this->fail('下单日期无效');
        }
        return $day;
    }

    /** 列表与导出共用会员归属、订单号和下单日期条件；指定状态时绝不回退到全部成交记录。 */
    private function memberOrderWhere(int $userId, array $filters, bool $forExport = false): array
    {
        $filters += ['status' => -1, 'trade_no' => '', 'start_date' => '', 'end_date' => ''];
        $where = [['user_id', '=', $userId]];
        $status = $filters['status'];
        $allowed = self::PURCHASE_STATUSES + [ShopOrderService::STATUS_UNPAID => '待支付', ShopOrderService::STATUS_CLOSED => '已关闭'];
        if ((!is_string($status) && !is_int($status)) || ((string)$status !== '-1' && !isset($allowed[$status]))) {
            $this->fail('订单状态无效');
        }
        if ((int)$status !== -1) {
            if ($forExport && !isset(self::PURCHASE_STATUSES[$status])) {
                $this->fail('待支付和已关闭订单不属于购买记录，无法导出');
            }
            $where[] = ['status', '=', (int)$status];
        } elseif ($forExport) {
            $where[] = ['status', 'in', array_keys(self::PURCHASE_STATUSES)];
        }

        if (!is_string($filters['trade_no'])) {
            $this->fail('订单号格式不正确');
        }
        $tradeNo = trim($filters['trade_no']);
        if ($tradeNo !== '') {
            if (!preg_match('/^[0-9]{1,18}$/D', $tradeNo)) {
                $this->fail('请输入不超过18位的数字订单号');
            }
            // 完整单号走唯一索引；只记得部分数字时也能在自己的订单内查找。
            $where[] = strlen($tradeNo) === 18 ? ['trade_no', '=', $tradeNo] : ['trade_no', 'like', '%' . $tradeNo . '%'];
        }

        $start = $this->orderDate($filters['start_date']);
        $end = $this->orderDate($filters['end_date']);
        if ($start && $end && $start > $end) {
            $this->fail('开始日期不能晚于结束日期');
        }
        if ($start) {
            $where[] = ['create_time', '>=', $start->getTimestamp()];
        }
        if ($end) {
            // 上界用次日零点，包含结束当天的全部订单，不按固定 86400 秒推算自然日。
            $where[] = ['create_time', '<', $end->modify('+1 day')->getTimestamp()];
        }
        return $where;
    }

    /** 我的订单：筛选后再分页，只读取脱敏展示和关联交付文件所需字段。 */
    public function mine()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 10)));
        $query = (new ShopOrder())->where($this->memberOrderWhere((int)$user['id'], $param));
        $count = $query->count();
        $rows = $query->field('id,trade_no,commodity_id,commodity_name,commodity_cover,sku_id,sku_name,card_id,card_num,'
            . 'unit_price,amount,coupon_money,pay_name,pay_cost,pay_amount,status,secret,contact,create_time,pay_time,delivery_time')
            ->order('id', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $delivered = array_filter($rows, static fn (array $row) => intval($row['status']) === ShopOrderService::STATUS_DELIVERED);
        $filesByOrder = $this->deliveryFiles(array_column($delivered, 'id'));
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->sanitize($row, $filesByOrder[$row['id']] ?? []);
        }
        $this->ok(['list' => $list, 'count' => $count], 'ok', ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 订单详情（会员自己的订单）
     * 参数：trade_no
     */
    public function detail()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $order = ShopOrder::where('trade_no', trim((string)($param['trade_no'] ?? '')))->where('user_id', $user['id'])->find();
        if (!$order) {
            $this->fail('订单不存在');
        }
        $this->ok($this->sanitize($order->toArray()), 'ok', ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 取消订单（会员自己的待支付订单）
     */
    public function cancel()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $order = ShopOrder::where('trade_no', trim((string)($param['trade_no'] ?? '')))->where('user_id', $user['id'])->find();
        if (!$order) {
            $this->fail('订单不存在');
        }
        if (!ShopOrderService::closeOrder($order->toArray())) $this->fail('订单状态已变化，请刷新后重试');
        $this->ok(null, '订单已关闭');
    }

    /** 导出本人已筛选的购买记录，跨分页但不含未成交订单、卡密、联系方式或查询密码。 */
    public function export()
    {
        $user = $this->requireUser();
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        $where = $this->memberOrderWhere((int)$user['id'], $this->params(), true);
        $limit = 5000;
        $rows = (new ShopOrder())->field('trade_no,commodity_name,sku_name,card_num,unit_price,amount,coupon_money,pay_amount,pay_name,status,create_time,pay_time')
            ->where($where)->order('id', 'desc')->limit($limit + 1)->select()->toArray();
        if (!$rows) {
            $this->fail('没有可导出的购买记录');
        }
        if (count($rows) > $limit) {
            $this->fail('每次最多导出5000条购买记录，请按下单日期或状态缩小范围');
        }
        $stream = fopen('php://temp', 'w+');
        // BOM 让 Excel 正确识别 UTF-8；fputcsv 统一转义防止公式注入与逗号破列。
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['订单号', '商品', '规格', '数量', '单价', '商品金额', '优惠', '实付', '支付方式', '状态', '下单时间', '支付时间'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, [
                $row['trade_no'],
                $this->csvText((string)$row['commodity_name']),
                $this->csvText((string)($row['sku_name'] ?? '')),
                intval($row['card_num']),
                $row['unit_price'],
                $row['amount'],
                $row['coupon_money'],
                $row['pay_amount'],
                $this->csvText((string)$row['pay_name']),
                self::PURCHASE_STATUSES[(int)$row['status']],
                (string)$row['create_time'],
                !empty($row['pay_time']) ? date('Y-m-d H:i:s', intval($row['pay_time'])) : '',
            ], ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="purchases_' . date('YmdHis') . '.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** 保护文本列，避免表格软件把导出内容当公式执行（与后台导出同一规则）。 */
    protected function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|[\s\x00-\x1F]*[=+@-])/u', $value) === 1 ? "'" . $value : $value;
    }

    /** 已发货订单的文件卡下载；凭会员归属或订单号与查单凭证验证，不向客户端暴露存储路径。 */
    public function file()
    {
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        // 查单凭证只取请求体：兼容旧客户端的表单提交，但不接受URL传参
        $param = $this->credentialBody();
        $password = $this->bodyString($param, 'password');
        // 查单页即便已有会员登录态，也允许凭订单号和查单凭证下载对应游客订单。
        $order = $this->findOrder($this->queryIdentify($param), $password, $this->bodyString($param, 'trade_no'));
        if (intval($order['status']) !== ShopOrderService::STATUS_DELIVERED) {
            $this->fail('文件不可下载');
        }
        $file = \think\facade\Db::name('shop_card')->alias('c')
            ->join('shop_card_file f', 'f.id = c.file_id')
            ->field('f.name,f.path,f.size')->where('c.id', intval($param['card_id'] ?? 0))
            ->where('c.order_id', intval($order['id']))->where('c.status', 1)->find();
        if (!$file) {
            $this->fail('文件不存在或不属于该订单');
        }
        try {
            $path = ShopCardFileService::absolute($file['path']);
            if (!is_file($path) || !is_readable($path)) {
                throw new \RuntimeException('文件缺失');
            }
            // 框架文件响应会完整读入内存，上传限制20MB，并明确禁止缓存交付内容。
            $content = file_get_contents($path);
            if ($content === false) {
                throw new \RuntimeException('文件读取失败');
            }
        } catch (\Throwable $e) {
            $this->fail('文件暂不可用，请联系商家');
        }
        $name = rawurlencode((string)$file['name']);
        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"download.bin\"; filename*=UTF-8''" . $name,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * 查单输入（订单号或联系方式）：新客户端提交 identify；
     * 已发布页面缓存仍提交 trade_no / contact，按同一输入框兼容读取。
     * @param array $param 请求体
     * @return string
     */
    protected function queryIdentify(array $param): string
    {
        foreach (['identify', 'trade_no', 'contact'] as $key) {
            $value = $this->bodyString($param, $key);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * 订单归属校验（会员=自己的订单；游客=订单号或联系方式，自设密码的订单再校验密码）
     * @param string $identify 订单号或下单时填写的联系方式
     * @param string $password 查询密码（自设密码的订单必填）
     * @param string $tradeNo 联系方式输入下要操作的具体订单号（续付/下载绑定结果卡片）
     * @return array 订单行（校验失败直接中断响应）
     */
    protected function findOrder(string $identify, string $password = '', string $tradeNo = ''): array
    {
        $input = is_string($identify) ? trim($identify) : '';
        $user = $this->user();
        if ($user && $input !== '') {
            $order = ShopOrder::where('trade_no', $input)->where('user_id', $user['id'])->find();
            if ($order) {
                return $order->toArray();
            }
        }
        $result = $this->queryGuarded($input, $password, $tradeNo);
        if (!empty($result['need_password'])) {
            $this->fail('请输入该订单的查询密码', null, ShopOrderService::QUERY_NEED_PASSWORD);
        }
        if (empty($result['order'])) {
            $this->fail('订单不存在或凭证不正确');
        }
        return $result['order'];
    }

    /**
     * 查单统一入口：把限流组件异常转成统一的不可用提示
     * （fail-closed：限流不可用时凭据端点不放行，且不回显底层错误细节）
     * @param string $identify 订单号或联系方式
     * @param string $password 查询密码
     * @param string $tradeNo 联系方式输入下要操作的具体订单号
     * @return array 空数组或 ['need_password'=>true] 或 ['order'=>订单行]
     */
    protected function queryGuarded(string $identify, string $password, string $tradeNo = ''): array
    {
        try {
            return ShopOrderService::queryGuest($identify, $password, $tradeNo);
        } catch (\Throwable $e) {
            // 只记录异常类型，订单号与凭证不落日志。
            trace('游客查单失败：' . get_class($e), 'error');
            $this->fail('查询暂时不可用，请稍后再试', null, -1, 503);
        }
    }

    /** 按订单批量读取已售文件的公开名称，不返回私有存储路径。 */
    protected function deliveryFiles(array $orderIds): array
    {
        if (!$orderIds) return [];
        $rows = \think\facade\Db::name('shop_card')->alias('c')
            ->join('shop_card_file f', 'f.id = c.file_id')
            ->field('c.id,c.order_id,f.name,f.size')->where('c.order_id', 'in', $orderIds)->where('c.status', 1)
            ->order('c.id', 'asc')->select()->toArray();
        $files = [];
        foreach ($rows as $row) {
            $files[$row['order_id']][] = ['id' => intval($row['id']), 'name' => $row['name'], 'size' => intval($row['size'])];
        }
        return $files;
    }

    /**
     * 订单行脱敏（对外字段白名单：卡密仅在已发货时给出）
     * @param array $row 订单行
     * @return array
     */
    protected function sanitize(array $row, ?array $files = null): array
    {
        if (intval($row['status']) !== ShopOrderService::STATUS_DELIVERED) {
            $files = [];
        } elseif ($files === null) {
            $files = $this->deliveryFiles([intval($row['id'])])[$row['id']] ?? [];
        }
        $result = [
            'files' => $files,
            'trade_no' => $row['trade_no'],
            'commodity_id' => intval($row['commodity_id']),
            'commodity_name' => $row['commodity_name'],
            'sku_id' => intval($row['sku_id'] ?? 0),
            'sku_name' => (string)($row['sku_name'] ?? ''),
            'card_id' => intval($row['card_id'] ?? 0),
            'commodity_cover' => $row['commodity_cover'] ? zz_file_url($row['commodity_cover']) : '',
            'card_num' => intval($row['card_num']),
            'unit_price' => floatval($row['unit_price']),
            'amount' => floatval($row['amount']),
            'coupon_money' => floatval($row['coupon_money']),
            'pay_name' => $row['pay_name'],
            'pay_cost' => floatval($row['pay_cost']),
            'pay_amount' => floatval($row['pay_amount']),
            'status' => intval($row['status']),
            // 查单方式只随包含订单快照的响应返回，不额外查询会员订单列表。
            ...(!isset($row['query_mode']) ? [] : ['query_mode' => (int)$row['query_mode']]),
            'secret' => intval($row['status']) === ShopOrderService::STATUS_DELIVERED ? (string)$row['secret'] : '',
            'contact' => $row['contact'],
            // 时间字段透传模型格式化值（本项目模型时间戳读取即字符串）
            'create_time' => (string)$row['create_time'],
            'pay_time' => !empty($row['pay_time']) ? date('Y-m-d H:i:s', intval($row['pay_time'])) : '',
            'delivery_time' => !empty($row['delivery_time']) ? date('Y-m-d H:i:s', intval($row['delivery_time'])) : '',
        ];
        // 列表未读取该列，只有已鉴权的单笔订单详情才返回快照；历史快照补齐字段类型后输出。
        if (array_key_exists('purchase_data', $row)) {
            $result['purchase_data'] = ShopPurchaseFields::display($row['purchase_data'] ?? null);
        }
        return $result;
    }
}
