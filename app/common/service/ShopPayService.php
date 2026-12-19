<?php

namespace app\common\service;

use app\common\model\ShopOrder;
use app\common\model\ShopPay;
use app\common\model\ShopUserRecharge;
use think\facade\Db;

/**
 * 店铺支付服务：支付方式管理、余额支付、易支付(Epay)协议提交与回调
 * 易支付协议（社区通用标准）：提交参数 pid/type/out_trade_no/notify_url/return_url/name/money，
 * 签名=剔除sign/sign_type与空值后按键名ASCII升序拼 a=b&c=d...，直接拼接商户密钥（无&分隔符）取MD5；
 * 回调多出 trade_no(平台流水) 与 trade_status=TRADE_SUCCESS，验签通过且金额一致才入账，响应纯文本 success
 */
class ShopPayService
{
    /**
     * 可用支付方式列表（对外，剔除config敏感字段）
     * @param string $scene order下单 / recharge充值（充值仅返回在线支付，余额充余额无意义）
     * @return array
     */
    public static function payList(string $scene = 'order'): array
    {
        $rows = ShopPay::field('id,name,code,type,icon,channel,cost,cost_type,sort,status')
            ->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        // 图标转可访问地址：前台支付选项用图标替代文字标识，余额支付无图标时前台回退文字
        foreach ($rows as &$row) {
            $row['icon_url'] = $row['icon'] ? zz_file_url($row['icon']) : '';
        }
        unset($row);
        if ($scene === 'recharge') {
            // 充值不允许用余额支付：余额支付通道充值余额是死循环
            $rows = array_values(array_filter($rows, function ($row) {
                return intval($row['type']) === 1;
            }));
        }
        return $rows;
    }

    /**
     * 按ID取支付方式（停用/不存在抛异常）
     * @param int $id 支付方式ID
     * @return array
     * @throws \Exception
     */
    public static function payOf(int $id): array
    {
        $pay = ShopPay::field('id,name,type,config,channel,cost,cost_type,min_amount,max_amount,status')->find($id);
        if (!$pay || intval($pay['status']) !== 1) {
            throw new \DomainException('支付方式不可用，请更换');
        }
        return $pay->toArray();
    }

    /**
     * 支付手续费（分）：0每笔固定(元)，1按金额百分比
     * @param array $pay 支付方式行
     * @param int $amountFen 商品金额（分）
     * @return int
     */
    public static function feeFen(array $pay, int $amountFen): int
    {
        if (intval($pay['cost_type']) === 1) {
            return intval(round($amountFen * floatval($pay['cost']) / 100));
        }
        return ShopService::toFen($pay['cost']);
    }

    /**
     * 提交支付
     * @param array $pay 支付方式行
     * @param array $order 订单行（含pay_amount）
     * @param array|null $user 会员行（余额支付必填）
     * @return array balance=['type'=>'balance']；易支付=['type'=>'url','url'=>收银台地址]
     * @throws \Exception
     */
    public static function submit(array $pay, array $order, ?array $user): array
    {
        self::assertOrderChannel($pay, ShopService::toFen($order['pay_amount']), $user);
        if (intval($pay['type']) === 0) {
            self::submitBalance($pay, $order, $user);
            return ['type' => 'balance'];
        }
        return self::submitEpay($pay, $order);
    }

    /** 校验需支付订单的渠道登录要求与单笔限额，报价和提交保持同一口径。 */
    public static function assertOrderChannel(array $pay, int $amountFen, ?array $user): void
    {
        if (intval($pay['type']) === 0) {
            if ($user === null) {
                throw new \DomainException('余额支付需先登录');
            }
            return;
        }
        $min = ShopService::toFen($pay['min_amount']);
        $max = ShopService::toFen($pay['max_amount']);
        if ($min > 0 && $amountFen < $min) {
            throw new \DomainException('该支付方式单笔最低支付' . $pay['min_amount'] . '元');
        }
        if ($max > 0 && $amountFen > $max) {
            throw new \DomainException('该支付方式单笔最高支付' . $pay['max_amount'] . '元');
        }
    }

    /**
     * 余额支付：锁行扣款 -> 订单入账发货（同一事务链，任一失败整体回滚，
     * 严防"扣了余额订单没入账"的资金事故）
     * TODO 余额支付暂未接入验证器动态码：已绑定会员的会话被盗时余额仍可被消费。
     * 登录/提现/改密等敏感操作已覆盖，余额支付是否叠加二次确认需结合体验另行设计。
     * @param array $pay 支付方式行
     * @param array $order 订单行
     * @param array $user 会员行
     * @throws \Exception
     */
    protected static function submitBalance(array $pay, array $order, array $user): void
    {
        Db::startTrans();
        try {
            // 与退款共用订单行锁：先复核待支付状态，再扣余额，不能用旧快照重复扣款。
            $fresh = ShopOrder::field('id,user_id,pay_id,pay_amount,trade_no,status')->lock(true)->find($order['id']);
            if (!$fresh || intval($fresh['status']) !== ShopOrderService::STATUS_UNPAID
                || intval($fresh['user_id']) !== intval($user['id']) || intval($fresh['pay_id']) !== intval($pay['id'])) {
                throw new \DomainException('订单状态或支付方式已变更，请刷新后重试');
            }
            $order = $fresh->toArray();
            ShopUserService::changeBalance(
                intval($user['id']),
                ShopService::toFen($order['pay_amount']),
                0,
                'order',
                '购买商品[' . $order['trade_no'] . ']',
                intval($order['id'])
            );
            ShopOrderService::markPaid($order);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            // 只透传明确的余额业务提示，数据库异常可能包含敏感数据，不能向买家返回。
            if ($e instanceof \DomainException || in_array($e->getMessage(), ['余额不足', '会员不存在'], true)) {
                throw new \DomainException($e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * 易支付协议提交：拼参数+MD5签名，返回收银台跳转地址
     * @param array $pay 支付方式行（config含api_url/pid/key）
     * @param array $order 订单行
     * @return array ['type'=>'url','url'=>...]
     * @throws \Exception 配置缺失
     */
    protected static function submitEpay(array $pay, array $order): array
    {
        $config = is_array($pay['config'] ?? null) ? $pay['config'] : (array)json_decode((string)($pay['config'] ?? ''), true);
        $apiUrl = rtrim(trim((string)($config['api_url'] ?? '')), '/');
        $pid = trim((string)($config['pid'] ?? ''));
        $key = trim((string)($config['key'] ?? ''));
        if ($apiUrl === '' || $pid === '' || $key === '') {
            throw new \Exception('支付渠道配置不完整，请联系管理员');
        }
        $params = [
            'pid' => $pid,
            'type' => $pay['channel'] ?: 'alipay',
            'out_trade_no' => $order['trade_no'],
            'notify_url' => request()->domain() . '/api/pay/notify?id=' . intval($pay['id']),
            // 订单回支付结果页，充值单回会员中心充值页（充值单无商品名，标题回退"余额充值"）。
            // 结果页订单号参数必须避开易支付回调字段（money/name/out_trade_no/pid/trade_no/
            // trade_status/type/sign/sign_type）：网关回跳时会把这一整套参数追加到 return_url，
            // 若本系统也用 trade_no（网关的 trade_no 是平台流水号）或 out_trade_no，重复键在
            // vue-router 里会变成数组，结果页拼接后拿去查单必然提示“订单不存在或未支付”。
            // 因而统一改用网关不会回传的 order_no。
            'return_url' => isset($order['commodity_id'])
                ? request()->domain() . '/#/order/result?order_no=' . rawurlencode((string)$order['trade_no'])
                : request()->domain() . '/#/user/recharge',
            'name' => mb_substr((string)($order['commodity_name'] ?? '余额充值'), 0, 100),
            'money' => ShopService::fenToYuan(ShopService::toFen($order['pay_amount'])),
            'sitename' => mb_substr((string)get_setting('shop_name'), 0, 30),
        ];
        $params['sign'] = self::epaySign($params, $key);
        $params['sign_type'] = 'MD5';
        return ['type' => 'url', 'url' => $apiUrl . '/submit.php?' . http_build_query($params)];
    }

    /** 平台流水号字段长度上限，与 pay_trade_no / refund_no / latepay.pay_trade_no 一致。 */
    const TRADE_NO_MAX = 64;

    /**
     * 归一化网关平台流水号：只去首尾空白，不改写内容，避免同一笔流水因空白产生两条对账记录。
     * 不做 mb_substr 截断——截断会让不同流水落到同一键上，属于静默的数据错误。
     * @param string $tradeNo 原始流水号
     * @param bool $allowEmpty 是否允许为空（迟到支付登记时允许，正式入账时不允许）
     * @return string
     * @throws \Exception 超长时抛出，由调用方决定响应 fail 让网关重试并留日志
     */
    public static function normalizeTradeNo(string $tradeNo, bool $allowEmpty = false): string
    {
        $tradeNo = trim($tradeNo);
        if ($tradeNo === '') {
            if ($allowEmpty) {
                return '';
            }
            throw new \Exception('缺少支付平台流水号');
        }
        if (mb_strlen($tradeNo) > self::TRADE_NO_MAX) {
            throw new \Exception('支付平台流水号长度异常');
        }
        return $tradeNo;
    }

    /** 金额字段的数据库上限（decimal(10,2) 无符号），回调超过即视为异常报文。 */
    const MONEY_MAX_FEN = 9999999999;

    /**
     * 解析网关回调金额：必须是纯数字的元字符串，最多两位小数、大于 0 且在字段范围内。
     * 不能先 floatval 再比较——"1e3"、"1.005"、"0x10" 之类会被静默折算成同一金额。
     * @param string $money 回调 money 原始值
     * @return int 金额（分）
     * @throws \Exception 格式或范围非法
     */
    public static function parseNotifyMoney(string $money): int
    {
        $money = trim($money);
        if (!preg_match('/\A(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?\z/', $money)) {
            throw new \Exception('回调金额格式非法');
        }
        $fen = ShopService::toFen($money);
        if ($fen <= 0 || $fen > self::MONEY_MAX_FEN) {
            throw new \Exception('回调金额超出允许范围');
        }
        return $fen;
    }

    /**
     * 易支付签名（社区通用标准，与彩虹易支付等网关一致）：
     * 剔除sign/sign_type与空值 -> 按键名ASCII升序拼 a=b&c=d -> 直接拼接KEY（无&分隔符）-> 取MD5
     * 注意：KEY前不能加"&"，否则与外部网关验签必然失败（此前自查自验一致故未暴露）
     * @param array $params 待签名参数
     * @param string $key 商户密钥
     * @return string
     */
    public static function epaySign(array $params, string $key): string
    {
        unset($params['sign'], $params['sign_type']);
        $pairs = [];
        ksort($params, SORT_STRING);
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $pairs[] = $k . '=' . $v;
        }
        return md5(implode('&', $pairs) . $key);
    }

    /**
     * 支付回调处理（订单与充值单共用）：验签 -> 状态位 -> 金额比对 -> 幂等入账
     * 五道防线：验签 / 订单号比对 / 状态位 / 金额快照比对 / status!=0拒重复
     * @param int $payId 支付方式ID（回调URL携带）
     * @param array $params 网关回调参数
     * @return void 抛异常时调用方响应fail（网关会重试）
     * @throws \Exception
     */
    public static function handleNotify(int $payId, array $params): void
    {
        // 回调URL自带的定位参数（id）不是网关签名字段，验签前必须剔除，否则验签恒失败
        unset($params['id']);
        $pay = ShopPay::find($payId);
        if (!$pay || intval($pay['type']) !== 1) {
            throw new \Exception('支付方式不存在');
        }
        $config = is_array($pay['config'] ?? null) ? $pay['config'] : (array)json_decode((string)($pay['config'] ?? ''), true);
        $key = trim((string)($config['key'] ?? ''));
        // 验签：密钥未配置时直接拒绝（fail closed），不回退任何宽松分支
        if ($key === '') {
            throw new \Exception('支付渠道密钥未配置');
        }
        if (!hash_equals(self::epaySign($params, $key), (string)($params['sign'] ?? ''))) {
            throw new \Exception('签名校验失败');
        }
        if (($params['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            throw new \Exception('交易状态非成功');
        }
        $tradeNo = trim((string)($params['out_trade_no'] ?? ''));
        if ($tradeNo === '') {
            throw new \Exception('缺少订单号');
        }
        // 金额与平台流水都在入口统一校验，订单与充值两条分支共用同一口径：
        // 金额必须是合法元字符串；流水号非空、只去首尾空白、不截断。
        $notifyFen = self::parseNotifyMoney((string)($params['money'] ?? ''));
        $payTradeNo = self::normalizeTradeNo((string)($params['trade_no'] ?? ''));

        // 订单与充值单共用18位数字单号段，逐类查找比对（单号位数相同不会跨类冲突，顺序无影响）
        $order = ShopOrder::field('id,pay_id,pay_amount')->where('trade_no', $tradeNo)->find();
        if ($order) {
            // 只接受该订单绑定渠道的支付流水，退款和对账沿用原渠道。
            if (intval($order['pay_id']) !== $payId) {
                throw new \Exception('回调渠道或支付流水与订单不符');
            }
            if (ShopService::toFen($order['pay_amount']) !== $notifyFen) {
                throw new \Exception('回调金额与订单不符');
            }
            ShopOrderService::markPaid($order->toArray(), $payTradeNo);
            return;
        }
        $recharge = ShopUserRecharge::field('id,pay_id,pay_amount')->where('trade_no', $tradeNo)->find();
        if ($recharge) {
            // 充值单同样只接受建单时绑定的渠道与真实平台流水，避免跨渠道回调把余额记到错误网关。
            if (intval($recharge['pay_id']) !== $payId) {
                throw new \Exception('回调渠道或支付流水与充值单不符');
            }
            if (ShopService::toFen($recharge['pay_amount']) !== $notifyFen) {
                throw new \Exception('回调金额与充值单不符');
            }
            ShopRechargeService::markPaid($recharge->toArray(), $payTradeNo);
            return;
        }
        throw new \Exception('订单不存在');
    }
}
