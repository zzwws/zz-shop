<?php

namespace app\common\service;

use app\common\model\ShopCard;
use app\common\model\ShopCommodity;
use app\common\model\ShopCommoditySku;
use app\common\model\ShopCoupon;
use app\common\model\ShopOrder;
use app\common\model\ShopUser;
use think\facade\Db;

/**
 * 店铺订单服务：价格计算、下单校验、支付回调入账、自动发卡、关单
 * 并发正确性约定（参考异次元发卡的下单事务设计）：
 *  - 下单：商品行 lock(true) 锁定后复核库存/限购；优惠券行锁后核销；
 *  - 取卡：支付成功事务内锁定候选卡行（未售状态复核）后原子落定，杜绝同卡两卖；
 *  - 卡密在支付时分配（下单只做库存预检，不占卡），关单/超时无需释放卡；
 *    唯一例外是预选卡密：买家指定了具体卡，下单即置锁定态归属本单（否则两笔待支付
 *    订单可同时选中同一张卡，后付者必然发货失败），关单时同步释放回可售池。
 * 内部金额一律整数分运算（见 ShopService::toFen/fenToYuan）。
 */
class ShopOrderService
{
    /** 订单状态：0待支付 1已支付 2已发货 3已关闭 4待确认退款 5已退款 */
    const STATUS_UNPAID = 0;
    const STATUS_PAID = 1;
    const STATUS_DELIVERED = 2;
    const STATUS_CLOSED = 3;
    const STATUS_REFUND_PENDING = 4;
    const STATUS_REFUNDED = 5;

    /** 未支付订单占用的限购额度视同有效的时间窗（秒），与超时自动关闭配置对齐 */
    const HOLD_WINDOW = 1800;

    /** 报价过期使用独立业务码，前台刷新报价后由买家重新确认。 */
    const QUOTE_CHANGED = 409;

    /** 游客查单凭证快照（下单时取自商品 password_status）：0联系方式，1查询密码 */
    const QUERY_BY_CONTACT = 0;
    const QUERY_BY_PASSWORD = 1;

    /** 查单已定位到订单但缺少查询密码：前端据此显示密码框后重试（与下单验证码同码，按接口区分）。 */
    const QUERY_NEED_PASSWORD = 428;

    private const PRICE_FIELDS = 'id,status,category_id,price,user_price,seckill_status,seckill_start_time,seckill_end_time,seckill_price,'
        . 'level_price,level_disable,wholesale,only_user,purchase_count,minimum,maximum,delivery_way,stock,coupon,draft_status,draft_premium';

    /** 预选卡密列表上限：预选面向小库存商品，超大批量请走随机发卡（TODO 分页选择） */
    private const DRAFT_LIST_LIMIT = 200;

    /**
     * 计算成交单价（分）。价格链：秒杀价 > 规格一口价 > 会员价/游客价 > 等级独立价 > 批发档位 > 等级折扣
     * @param array $commodity 商品行
     * @param array|null $user 会员行（null为游客）
     * @param int $num 购买数量（批发档位按数量取档）
     * @param array $sku 规格行（price>=0为一口价模式；空数组=无规格/跟随模式）
     * @return int 单价（分）
     */
    public static function unitPriceFen(array $commodity, ?array $user, int $num, array $sku = []): int
    {
        // 秒杀价是商品级活动价，保持最高优先：秒杀窗内规格一口价同样被覆盖
        if (ShopService::inSeckill($commodity) && ShopService::toFen($commodity['seckill_price']) > 0) {
            return ShopService::toFen($commodity['seckill_price']);
        }
        // 规格一口价（sku.price >= 0）：直接作为基础单价，会员价/等级独立价/批发档不参与，
        // 但仍吃会员等级折扣（与"等级折扣全局生效"语义一致）；sku.price=-1 表示跟随商品完整价格链
        if (self::hasFixedSkuPrice($sku)) {
            $price = ShopService::toFen($sku['price']);
            if ($user !== null && intval($commodity['level_disable'] ?? 0) !== 1) {
                $discount = floatval(ShopUserService::levelOf($user)['discount'] ?? 100);
                if ($discount > 0 && $discount < 100) {
                    $price = intval(round($price * $discount / 100));
                }
            }
            return $price;
        }
        // 基础价：会员价留0时与游客价一致
        if ($user !== null && ShopService::toFen($commodity['user_price']) > 0) {
            $price = ShopService::toFen($commodity['user_price']);
        } else {
            $price = ShopService::toFen($commodity['price']);
        }
        // 会员等级独立一口价：仅当配置了且低于当前价时生效
        $levelPrice = is_array($commodity['level_price'] ?? null) ? $commodity['level_price'] : (array)json_decode((string)($commodity['level_price'] ?? ''), true);
        if ($user !== null && !empty($user['level_id'])) {
            $key = (string)$user['level_id'];
            if (isset($levelPrice[$key]) && ShopService::toFen($levelPrice[$key]) > 0 && ShopService::toFen($levelPrice[$key]) < $price) {
                $price = ShopService::toFen($levelPrice[$key]);
            }
        }
        // 批发价档位：取满足数量的最高档 [{num:10,price:9.5}]，档位价为单价
        $wholesale = is_array($commodity['wholesale'] ?? null) ? $commodity['wholesale'] : (array)json_decode((string)($commodity['wholesale'] ?? ''), true);
        if ($wholesale) {
            $bestQuantity = 0;
            $bestPrice = $price;
            foreach ($wholesale as $tier) {
                $tierNum = intval($tier['num'] ?? 0);
                $tierPrice = ShopService::toFen($tier['price'] ?? 0);
                // 按起购数量取档，不按价格取最大值；同一档重复配置时取较低价。
                if ($tierNum > 0 && $tierNum <= $num && $tierPrice > 0 && $tierPrice < $price
                    && ($tierNum > $bestQuantity || ($tierNum === $bestQuantity && $tierPrice < $bestPrice))) {
                    $bestQuantity = $tierNum;
                    $bestPrice = $tierPrice;
                }
            }
            $price = $bestPrice;
        }
        // 会员等级折扣（百分比，100=不打折），独立价与折扣不叠加
        if ($user !== null && intval($commodity['level_disable'] ?? 0) !== 1) {
            $discount = floatval(ShopUserService::levelOf($user)['discount'] ?? 100);
            if ($discount > 0 && $discount < 100) {
                $price = intval(round($price * $discount / 100));
            }
        }
        return $price;
    }

    /** 根据同一条价格链生成展示单价和划线价（分）；规格一口价的原价不采用商品基价。 */
    public static function displayPrice(array $commodity, ?array $user, array $sku = []): array
    {
        $price = self::unitPriceFen($commodity, $user, 1, $sku);
        $guest = self::hasFixedSkuPrice($sku) ? ShopService::toFen($sku['price']) : ShopService::toFen($commodity['price']);
        return [
            'price' => $price,
            'origin' => $price < $guest ? $guest : 0,
            'seckill' => ShopService::inSeckill($commodity) && ShopService::toFen($commodity['seckill_price']) > 0,
        ];
    }

    /** 非负规格价是独立基础价；-1 与未选择规格都沿用商品价格链。 */
    public static function hasFixedSkuPrice(array $sku): bool
    {
        return isset($sku['price']) && (float)$sku['price'] >= 0;
    }

    /**
     * 解析买家预选的卡密（校验归属与未售；正式下单时由调用方随后占位为锁定态）
     * @param array $commodity 商品行
     * @param array $sku 已解析的规格行（空数组=无规格商品）
     * @param int $cardId 预选卡密ID（0=随机发卡）
     * @param int $num 购买数量
     * @param bool $lock 下单事务内必须锁行，防两单同时选中一张卡
     * @return array 卡密行；未预选返回空数组
     * @throws \DomainException
     */
    protected static function resolveDraft(array $commodity, array $sku, int $cardId, int $num, bool $lock = false): array
    {
        if ($cardId <= 0) {
            return [];
        }
        if (intval($commodity['draft_status']) !== 1 || intval($commodity['delivery_way']) !== 0) {
            throw new \DomainException('该商品不支持预选卡密，请刷新后重试');
        }
        if ($num !== 1) {
            throw new \DomainException('预选卡密仅支持单件购买');
        }
        $query = ShopCard::where('id', $cardId)->where('commodity_id', intval($commodity['id']))
            ->where('sku_id', intval($sku['id'] ?? 0))->where('status', 0);
        $card = $lock ? $query->lock(true)->find() : $query->find();
        if (!$card) {
            throw new \DomainException('预选的卡密不存在、已被购买或不属于所选规格，请重新选择');
        }
        return $card->toArray();
    }

    /** 公开的可预选卡列表：只暴露编号与备注，卡密正文仍付款后交付。 */
    public static function draftListOf(int $commodityId, array $enabledSkuIds): array
    {
        $query = ShopCard::field('id,sku_id,note,file_id')->where('commodity_id', $commodityId)->where('status', 0);
        // 无规格商品仅查询旧卡池；规格模式只查询启用的规格。
        $query->where('sku_id', 'in', $enabledSkuIds ?: [0]);
        return $query->order('id', 'asc')->limit(self::DRAFT_LIST_LIMIT)->select()->toArray();
    }

    /** 单个可购买选项的库存（件）；手动发货 stock=0 为不限量，返回 -1。 */
    public static function stockOf(array $commodity, int $skuId = 0): int
    {
        if (intval($commodity['delivery_way']) === 0) {
            return self::skuStockOf(intval($commodity['id']), $skuId);
        }
        $stock = intval($commodity['stock']);
        return $stock > 0 ? $stock : -1;
    }

    /** 批量统计每个商品各卡池的未售库存；调用方按启用规格决定哪些卡池可售。 */
    public static function cardStockBySku(array $commodityIds): array
    {
        if (!$commodityIds) {
            return [];
        }
        $rows = ShopCard::field('commodity_id,sku_id,COUNT(*) AS stock')->where('commodity_id', 'in', $commodityIds)
            ->where('status', 0)->group('commodity_id,sku_id')->select()->toArray();
        $stock = [];
        foreach ($rows as $row) {
            $stock[$row['commodity_id']][$row['sku_id']] = intval($row['stock']);
        }
        return $stock;
    }

    /** 按规格统计未售卡，sku_id=0 仅代表旧商品卡池。 */
    public static function skuStockOf(int $commodityId, int $skuId): int
    {
        return ShopCard::where('commodity_id', $commodityId)->where('sku_id', $skuId)->where('status', 0)->count();
    }

    /**
     * 解析下单规格：商品存在任意规格行即进入规格模式（全停用不回退），必须带有效启用规格；
     * 无规格商品传sku_id一律拒绝，防旧缓存页面绕过规格直接按商品价下单
     * @param int $commodityId 商品ID
     * @param int $skuId 前端提交的规格ID（0=未选）
     * @param bool $lock 是否锁行（下单事务内必须锁，防止改价瞬间的价格不一致）
     * @return array 规格行；无规格商品返回空数组
     * @throws \DomainException
     */
    protected static function resolveSku(int $commodityId, int $skuId, bool $lock = false): array
    {
        // 包括停用行：全部停用也不能退回旧卡池或商品原价。
        $hasSkus = ShopCommoditySku::where('commodity_id', $commodityId)->count() > 0;
        if (!$hasSkus) {
            if ($skuId > 0) {
                throw new \DomainException('该商品无需选择规格，请刷新后重试');
            }
            return [];
        }
        if ($skuId <= 0) {
            throw new \DomainException('请选择商品规格');
        }
        $query = ShopCommoditySku::where('commodity_id', $commodityId)->where('status', 1)->where('id', $skuId);
        $sku = $lock ? $query->lock(true)->find() : $query->find();
        if (!$sku) {
            throw new \DomainException('商品规格不存在或已停用，请重新选择');
        }
        return $sku->toArray();
    }

    /**
     * 读取当前报价。此处不锁库存、不占优惠券，也不创建订单；提交时仍以事务内的价格为准。
     */
    public static function quote(array $input, ?array $user): array
    {
        $commodity = ShopCommodity::field(self::PRICE_FIELDS)->find(intval($input['commodity_id'] ?? 0));
        $row = $commodity ? $commodity->toArray() : [];
        $num = intval($input['num'] ?? 1);
        self::assertOrderQuantity($row, $user, $num);
        $sku = self::resolveSku(intval($row['id']), intval($input['sku_id'] ?? 0));
        $draft = self::resolveDraft($row, $sku, intval($input['card_id'] ?? 0), $num);
        self::assertOrderStock($row, $user, $num, $sku);
        $pay = ShopPayService::payOf(intval($input['pay_id'] ?? 0));
        $coupon = self::orderCoupon($row, $num, (string)($input['coupon_code'] ?? ''), false, $user);
        $amounts = self::orderAmounts($row, $user, $num, $pay, $coupon, $sku, $draft);
        if ($amounts['pay_amount'] > 0) {
            ShopPayService::assertOrderChannel($pay, $amounts['pay_amount'], $user);
        }

        return array_map([ShopService::class, 'fenToYuan'], $amounts);
    }

    /**
     * 统一判断商品状态、登录要求和单次数量，下单锁行后也要重查这些可变配置。
     */
    protected static function assertOrderQuantity(array $commodity, ?array $user, int $num, bool $lockCategory = false): void
    {
        if (!$commodity || intval($commodity['status']) !== 1
            || !ShopCategoryService::allowsPurchase((int)$commodity['category_id'], $lockCategory)) {
            throw new \DomainException('商品不存在或已下架');
        }
        if ($user === null && (intval(get_setting('shop_guest_buy')) !== 1 || intval($commodity['only_user']) === 1 || intval($commodity['purchase_count']) > 0)) {
            throw new \DomainException('该商品仅限会员购买，请先登录');
        }
        if ($num < 1 || $num > 9999) {
            throw new \DomainException('购买数量不正确');
        }
        $minimum = max(1, intval($commodity['minimum']));
        if ($num < $minimum) {
            throw new \DomainException('该商品单次最少购买' . $minimum . '件');
        }
        $maximum = intval($commodity['maximum']);
        if ($maximum > 0 && $num > $maximum) {
            throw new \DomainException('该商品单次最多购买' . $maximum . '件');
        }
    }

    /** 限购及可售库存统一校验；报价不占用库存。规格模式下按所选规格的卡密池计数。 */
    protected static function assertOrderStock(array $commodity, ?array $user, int $num, array $sku = []): void
    {
        $limit = intval($commodity['purchase_count']);
        if ($limit > 0 && $user !== null) {
            self::assertPurchaseLimit($commodity['id'], $user['id'], $limit, $num);
        }
        $stock = self::stockOf($commodity, intval($sku['id'] ?? 0));
        if ($stock >= 0 && $stock < $num) {
            throw new \DomainException('商品库存不足');
        }
    }

    /** 报价只读优惠券；正式下单必须锁行后再检查和核销，避免重复使用。 */
    protected static function orderCoupon(array $commodity, int $num, string $code, bool $lock, ?array $user): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }
        if (intval($commodity['coupon']) !== 1) {
            throw new \DomainException('该商品不支持使用优惠券');
        }
        if ($num !== 1) {
            throw new \DomainException('优惠券仅限单件订单使用');
        }
        $fields = 'id,commodity_id,category_id,mode,money,life,use_life,expire_time,status';
        if (ShopUserCouponService::supported()) $fields .= ',is_personal';
        $coupon = ShopCoupon::field($fields)->where('code', $code)->lock($lock)->find();
        if (!$coupon) {
            throw new \DomainException('优惠券不存在');
        }
        $row = $coupon->toArray();
        self::assertCoupon($row, $commodity);
        if (!empty($row['is_personal'])) {
            $row['user_coupon_id'] = ShopUserCouponService::requireHolder((int)$row['id'], (int)($user['id'] ?? 0), $lock);
        }
        return $row;
    }

    /** 报价与建单共享金额口径，优惠后再算手续费，所有中间值均为整数分。 */
    protected static function orderAmounts(array $commodity, ?array $user, int $num, array $pay, ?array $coupon, array $sku = [], array $draft = []): array
    {
        $unit = self::unitPriceFen($commodity, $user, $num, $sku);
        // 预选加价按件叠加在最终单价上（参考站同口径）：不参与等级折扣，但随券与手续费自然生效
        $unit += $draft ? ShopService::toFen($commodity['draft_premium'] ?? '0') : 0;
        $subtotal = $unit * $num;
        $discount = $coupon ? self::couponDeductFen($coupon, $unit) : 0;
        $amount = $subtotal - $discount;
        // 明确标为免费的规格才走免费流程；付费规格不能靠商品零元基价或优惠券全额抵扣变成免费。
        $freeGoods = self::hasFixedSkuPrice($sku)
            ? ShopService::toFen($sku['price']) === 0
            : ShopService::toFen($commodity['price']) === 0 && ShopService::toFen($commodity['user_price']) === 0;
        if ($amount <= 0 && !($freeGoods && $subtotal === 0)) {
            throw new \DomainException('订单金额异常，请检查优惠券或联系客服');
        }
        $fee = ShopPayService::feeFen($pay, $amount);
        return [
            'unit_price' => $unit,
            'subtotal' => $subtotal,
            'coupon_money' => $discount,
            'amount' => $amount,
            'pay_cost' => $fee,
            'pay_amount' => $amount + $fee,
        ];
    }

    /** 兼容旧调用；传入报价时只作一致性校验，绝不采用客户端金额。 */
    protected static function assertQuotedAmount(array $input, int $payAmountFen): void
    {
        if (array_key_exists('quoted_pay_amount', $input)
            && $input['quoted_pay_amount'] !== ShopService::fenToYuan($payAmountFen)) {
            throw new \DomainException('应付金额已变更，请确认最新报价后再购买', self::QUOTE_CHANGED);
        }
    }

    /**
     * 下单（含支付提交）：校验 -> 锁行复核 -> 建单 -> 支付方式分发
     * @param array $input commodity_id/num/contact/password/coupon_code/pay_id/request_no/quoted_pay_amount
     * @param array|null $user 会员行（null游客）
     * @return array ['order'=>订单行, 'pay'=>['type'=>balance/url, ...]]
     * @throws \Exception 文案可直接展示
     */
    public static function createOrder(array $input, ?array $user): array
    {
        // 游客购买总开关与商品级强制登录（商品先做一次无锁预读，事务内还会锁行复核）
        $commodityId = intval($input['commodity_id'] ?? 0);
        $commodityPre = ShopCommodity::field('id,status,category_id,only_user,purchase_count,minimum,maximum')->find($commodityId);
        $num = intval($input['num'] ?? 1);
        self::assertOrderQuantity($commodityPre ? $commodityPre->toArray() : [], $user, $num);

        $contact = is_string($input['contact'] ?? null) ? trim($input['contact']) : '';
        $queryPassword = is_string($input['password'] ?? null) ? trim($input['password']) : '';

        $purchaseFormSupported = ShopPurchaseFields::supported();
        if (!$purchaseFormSupported && (!empty($input['purchase_data']) || (!empty($input['purchase_version']) && $input['purchase_version'] !== ShopPurchaseFields::version([])))) {
            throw new \DomainException('购买表单服务尚未完成升级，请稍后重试');
        }
        // 幂等：同一request_no返回原订单（前端重复点击/网络重试不重复扣款）
        $requestNo = trim((string)($input['request_no'] ?? ''));
        if ($requestNo === '') {
            $requestNo = ShopService::tradeNo();
        } else {
            $exists = ShopOrder::field('id,user_id,contact,query_password,query_mode,status,pay_id,card_num,commodity_id,sku_id,card_id,pay_amount,trade_no,commodity_name,commodity_cover,sku_name,unit_price,amount,coupon_money,pay_name,pay_cost,create_time,pay_time,delivery_time'
                . ($purchaseFormSupported ? ',purchase_data' : ''))->where('request_no', $requestNo)->find();
            if ($exists) {
                // 重试认原订单的快照，不能因商品关闭密码而返回原订单的密码。
                if (intval($exists['user_id']) !== intval($user['id'] ?? 0) || (string)$exists['contact'] !== $contact
                    || ((int)$exists['query_mode'] !== self::QUERY_BY_CONTACT
                        && ($queryPassword === '' || !hash_equals((string)$exists['query_password'], $queryPassword)))) {
                    throw new \DomainException('该请求已提交过订单');
                }
                if (intval($exists['status']) !== self::STATUS_UNPAID) {
                    throw new \DomainException('该请求已提交过订单');
                }
                if (intval($exists['pay_id']) !== intval($input['pay_id'] ?? 0) || intval($exists['card_num']) !== $num || intval($exists['commodity_id']) !== $commodityId
                    || intval($exists['sku_id']) !== intval($input['sku_id'] ?? 0) || intval($exists['card_id'] ?? 0) !== intval($input['card_id'] ?? 0)) {
                    throw new \DomainException('已有待支付订单，请在订单查询中继续处理');
                }
                if ($purchaseFormSupported) {
                    ShopPurchaseFields::retrySnapshot($exists['purchase_data'] ?? null, $input['purchase_data'] ?? null, $input['purchase_version'] ?? null);
                }
                self::assertQuotedAmount($input, ShopService::toFen($exists['pay_amount']));
                return ['order' => $exists->toArray(), 'pay' => ShopPayService::submit(ShopPayService::payOf(intval($exists['pay_id'])), $exists->toArray(), $user)];
            }
        }

        Db::startTrans();
        try {
            // 商品行锁后复核：防止"询价后商品被改价/下架/库存被抢"
            $commodity = ShopCommodity::field(self::PRICE_FIELDS . ',name,cover,contact_type,password_status' . ($purchaseFormSupported ? ',purchase_fields' : ''))->lock(true)->find($commodityId);
            $commodityArr = $commodity ? $commodity->toArray() : [];
            // 分类与商品分别维护；建单时锁内复核，停用不会改变已创建订单的支付和交付。
            self::assertOrderQuantity($commodityArr, $user, $num, true);
            self::assertContact($contact, (int)$commodityArr['contact_type']);
            $queryMode = (int)$commodityArr['password_status'] === 1 ? self::QUERY_BY_PASSWORD : self::QUERY_BY_CONTACT;
            if ($queryMode === self::QUERY_BY_PASSWORD && (strlen($queryPassword) < 6 || strlen($queryPassword) > 20)) {
                throw new \DomainException('订单查询密码长度为6-20位');
            }
            $purchaseData = $purchaseFormSupported
                ? ShopPurchaseFields::snapshot(ShopPurchaseFields::decode($commodityArr['purchase_fields']), $input['purchase_data'] ?? null, $input['purchase_version'] ?? null)
                : [];
            // 规格行与商品行同事务加锁：改价/停用规格与取价互斥，避免成交价与买家所见不一致
            $sku = self::resolveSku($commodityId, intval($input['sku_id'] ?? 0), true);
            // 预选卡同事务锁行：两笔订单并发选中同一张卡时，后到者在校验阶段就被挡下
            $draft = self::resolveDraft($commodityArr, $sku, intval($input['card_id'] ?? 0), $num, true);
            self::assertOrderStock($commodityArr, $user, $num, $sku);

            $pay = ShopPayService::payOf(intval($input['pay_id'] ?? 0));
            $coupon = self::orderCoupon($commodityArr, $num, (string)($input['coupon_code'] ?? ''), true, $user);
            $amounts = self::orderAmounts($commodityArr, $user, $num, $pay, $coupon, $sku, $draft);
            $payAmountFen = $amounts['pay_amount'];
            self::assertQuotedAmount($input, $payAmountFen);
            if ($payAmountFen > 0) {
                ShopPayService::assertOrderChannel($pay, $payAmountFen, $user);
            }

            $orderData = [
                'trade_no' => self::uniqueTradeNo(),
                'request_no' => $requestNo,
                'user_id' => $user ? intval($user['id']) : 0,
                'commodity_id' => intval($commodityArr['id']),
                'commodity_name' => $commodityArr['name'],
                'commodity_cover' => $commodityArr['cover'],
                'sku_id' => intval($sku['id'] ?? 0),
                'sku_name' => (string)($sku['name'] ?? ''),
                'card_id' => intval($draft['id'] ?? 0),
                'card_num' => $num,
                'unit_price' => ShopService::fenToYuan($amounts['unit_price']),
                'amount' => ShopService::fenToYuan($amounts['amount']),
                'coupon_id' => intval($coupon['id'] ?? 0),
                'coupon_money' => ShopService::fenToYuan($amounts['coupon_money']),
                'pay_id' => intval($pay['id']),
                'pay_name' => $pay['name'],
                'pay_cost' => ShopService::fenToYuan($amounts['pay_cost']),
                'pay_amount' => ShopService::fenToYuan($payAmountFen),
                'status' => self::STATUS_UNPAID,
                'query_password' => $queryMode === self::QUERY_BY_PASSWORD ? $queryPassword : '',
                // 快照锁内读取的商品开关，商品后续修改不影响已有订单。
                'query_mode' => $queryMode,
                'contact' => mb_substr($contact, 0, 64),
                'ip' => get_real_ip(true),
                'device' => self::deviceType(),
                'from' => $user ? intval($user['pid']) : 0,
                'create_time' => time(),
                'update_time' => time(),
            ];
            if ($purchaseFormSupported) {
                $orderData['purchase_data'] = json_encode($purchaseData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $order = ShopOrder::create($orderData);

            // 预选卡下单即占位（锁定态归属本单）：其他买家的报价/选卡立刻看不到这张卡，
            // 关单（手动关闭/超时/会员取消）时统一释放。行锁仍在手，条件更新作双保险。
            if ($draft) {
                $occupied = ShopCard::where('id', $draft['id'])->where('status', 0)
                    ->update(['status' => 2, 'order_id' => intval($order->id), 'update_time' => time()]);
                if (!$occupied) {
                    throw new \DomainException('预选的卡密刚刚被其他订单选中，请重新选择');
                }
            }

            // 优惠券核销：次数耗尽即不可再用（状态位保留"停用"语义，可用性由use_life/life/expire共同判定）
            if ($coupon) {
                ShopCoupon::where('id', $coupon['id'])->update([
                    'use_life' => intval($coupon['use_life']) + 1,
                    'update_time' => time(),
                ]);
                if (!empty($coupon['user_coupon_id'])) ShopUserCouponService::reserve((int)$coupon['user_coupon_id'], (int)$order->id);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $orderArr = $order->toArray();

        // 0元免费商品：跳过支付直接入账发货
        if ($payAmountFen <= 0) {
            self::markPaid($orderArr);
            $orderArr = ShopOrder::where('id', $orderArr['id'])->find()->toArray();
            return ['order' => $orderArr, 'pay' => ['type' => 'free']];
        }

        // 分发支付：余额支付在 markPaid 内扣款；在线支付返回收银台跳转地址
        $payResult = ShopPayService::submit($pay, $orderArr, $user);
        if (($payResult['type'] ?? '') === 'balance') {
            $orderArr = ShopOrder::where('id', $orderArr['id'])->find()->toArray();
        }
        return ['order' => $orderArr, 'pay' => $payResult];
    }

    /**
     * 校验联系方式格式（游客订单找回订单号依赖联系方式，必须真实有效）
     * @param string $contact 联系方式
     * @param int $type 商品要求：0任意，1手机，2邮箱，3QQ
     * @throws \Exception
     */
    protected static function assertContact(string $contact, int $type): void
    {
        if ($contact === '') {
            throw new \DomainException('请填写联系方式，用于接收发货通知');
        }
        if (mb_strlen($contact) > 64) {
            throw new \DomainException('联系方式过长');
        }
        if ($type === 1 && !preg_match('/^1[3-9]\d{9}$/', $contact)) {
            throw new \DomainException('请填写正确的手机号');
        } else if ($type === 2 && !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('请填写正确的邮箱');
        } else if ($type === 3 && !preg_match('/^[1-9][0-9]{4,10}$/', $contact)) {
            throw new \DomainException('请填写正确的QQ号');
        }
    }

    /**
     * 限购校验：该会员在此商品的已购件数（含30分钟内未支付占额度）+ 本次数量 不得超过限购
     * @param int $commodityId 商品ID
     * @param int $userId 会员ID
     * @param int $limit 限购件数
     * @param int $num 本次数量
     * @throws \Exception
     */
    protected static function assertPurchaseLimit(int $commodityId, int $userId, int $limit, int $num): void
    {
        $holdLine = time() - self::HOLD_WINDOW;
        $sum = intval(ShopOrder::where('commodity_id', $commodityId)
            ->where('user_id', $userId)
            ->where(function ($query) use ($holdLine) {
                // 已支付/已发货全算；未支付仅30分钟内的算占用，超时的不算
                $query->where('status', 'in', [self::STATUS_PAID, self::STATUS_DELIVERED])
                    ->whereOr(function ($q2) use ($holdLine) {
                        $q2->where('status', self::STATUS_UNPAID)->where('create_time', '>=', $holdLine);
                    });
            })
            ->sum('card_num'));
        if ($sum + $num > $limit) {
            throw new \DomainException('该商品限购' . $limit . '件，您已超出限购数量');
        }
    }

    /**
     * 校验优惠券当前可用性；正式下单时由调用方先锁行。
     * @param array $coupon 券行
     * @param array $commodity 商品行
     * @throws \Exception
     */
    protected static function assertCoupon(array $coupon, array $commodity): void
    {
        if (intval($coupon['status']) !== 1) {
            throw new \DomainException('优惠券已停用');
        }
        if (intval($coupon['use_life']) >= intval($coupon['life'])) {
            throw new \DomainException('优惠券已用尽');
        }
        if (!empty($coupon['expire_time']) && intval($coupon['expire_time']) < time()) {
            throw new \DomainException('优惠券已过期');
        }
        // 适用范围：指定商品 > 商品ID为0时按分类限定（category_id=0为全场通用）
        $couponCommodityId = intval($coupon['commodity_id']);
        if ($couponCommodityId > 0) {
            if ($couponCommodityId !== intval($commodity['id'])) {
                throw new \DomainException('该优惠券不适用于此商品');
            }
        } else {
            $couponCategoryId = intval($coupon['category_id']);
            if ($couponCategoryId > 0 && $couponCategoryId !== intval($commodity['category_id'])) {
                throw new \DomainException('该优惠券不适用于此分类');
            }
        }
    }

    /**
     * 优惠券抵扣金额（分）：模式0固定金额；模式1按单价百分比抵扣
     * @param array $coupon 券行
     * @param int $unitFen 单价（分）
     * @return int 抵扣金额（分，不超过单价）
     */
    protected static function couponDeductFen(array $coupon, int $unitFen): int
    {
        if (intval($coupon['mode']) === 1) {
            $fen = intval(round($unitFen * floatval($coupon['money']) / 100));
        } else {
            $fen = ShopService::toFen($coupon['money']);
        }
        return min($fen, $unitFen);
    }

    /**
     * 不重复的订单号（唯一索引兜底，撞号重试）
     * @return string
     */
    protected static function uniqueTradeNo(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $no = ShopService::tradeNo();
            if (!ShopOrder::where('trade_no', $no)->count()) {
                return $no;
            }
        }
        throw new \Exception('订单号生成失败，请重试');
    }

    /**
     * 下单设备类型
     * @return int 0电脑 1手机 2平板
     */
    protected static function deviceType(): int
    {
        $ua = parse_user_agent();
        return $ua['equipment'] === '手机' ? 1 : ($ua['equipment'] === '平板' ? 2 : 0);
    }

    /**
     * 【支付成功入账】订单置已支付 -> 累计成长值 -> 推广佣金 -> 自动发货
     * 幂等：重复回调时订单已非待支付直接返回，不重复入账
     * 迟到支付：订单已关闭/待确认退款/已退款后仍收到成功支付时，不发货、不占库存，
     * 只在同一订单行锁内登记独立对账异常（见 ShopLatePayService），绝不静默当作重复回调。
     * @param array $order 订单行
     * @param string $payTradeNo 支付平台流水号
     * @return void
     * @throws \Exception 入账失败（由调用方决定是否让网关重试）
     */
    public static function markPaid(array $order, string $payTradeNo = ''): void
    {
        Db::startTrans();
        try {
            $row = ShopOrder::field('id,user_id,from,commodity_id,card_num,amount,pay_amount,pay_id,pay_name,pay_trade_no,status,trade_no')
                ->lock(true)->find($order['id']);
            if (!$row) {
                throw new \Exception('订单不存在');
            }
            // 非待支付 = 已被处理过（重复回调/手动关闭），直接返回保证回调幂等；
            // 但若平台流水与订单已记录的不同，说明这是一笔新的到账，必须登记迟到支付异常。
            if (intval($row['status']) !== self::STATUS_UNPAID) {
                ShopLatePayService::recordLocked($row->toArray(), $payTradeNo);
                Db::commit();
                return;
            }
            $amountFen = ShopService::toFen($row['amount']);
            $update = [
                'status' => self::STATUS_PAID,
                'pay_time' => time(),
                // 与回调入口同一归一化规则，不截断流水号；余额支付等无流水场景存空串。
                'pay_trade_no' => ShopPayService::normalizeTradeNo($payTradeNo, true),
                'update_time' => time(),
            ];
            // 推广佣金：按下级的上级（推广人）当前等级佣金比例计，支付即入推广人余额
            if (intval($row['from']) > 0 && intval(get_setting('shop_promote_enable')) === 1 && $amountFen > 0) {
                $parent = ShopUser::find(intval($row['from']));
                if ($parent && intval($parent['status']) === 1) {
                    $rate = floatval(ShopUserService::levelOf($parent->toArray())['commission']);
                    if ($rate > 0) {
                        $rebateFen = intval(round($amountFen * $rate / 100));
                        if ($rebateFen > 0) {
                            ShopUserService::changeBalance(intval($parent['id']), $rebateFen, 1, 'commission', '推广佣金[' . $row['trade_no'] . ']', intval($row['id']));
                            $update['rebate'] = ShopService::fenToYuan($rebateFen);
                        }
                    }
                }
            }
            ShopOrder::where('id', $row['id'])->update($update);
            // 买家消费计入成长值（与充值共同驱动会员升级）
            if (intval($row['user_id']) > 0) {
                ShopUserService::addTotalRecharge(intval($row['user_id']), $amountFen);
            }
            // 销量累计
            Db::name('shop_commodity')->where('id', $row['commodity_id'])->inc('sales', intval($row['card_num']))->update();
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new \Exception('订单入账失败：' . $e->getMessage());
        }

        $fresh = ShopOrder::where('id', $order['id'])->find()->toArray();
        self::deliver($fresh);
    }

    /**
     * 发货：按商品发货方式分发（自动=事务内锁卡分配；手动=付款即发货或等待人工）
     * @param array $order 订单行（已支付）
     * @return void
     */
    public static function deliver(array $order): void
    {
        if (intval($order['status']) !== self::STATUS_PAID) {
            return;
        }
        $commodity = ShopCommodity::find(intval($order['commodity_id']));
        if (!$commodity) {
            return;
        }
        $commodityArr = $commodity->toArray();

        if (intval($commodityArr['delivery_way']) === 0) {
            // 自动发卡：卡不足时不发货（订单保持已支付待发货，补卡后后台可重试）
            self::pullCards($order);
        } else {
            // 手动发货：开启"付款即发货"且配置了发货内容则自动发出，否则等待人工
            $message = trim((string)($commodityArr['delivery_message'] ?? ''));
            if (intval($commodityArr['delivery_auto']) === 1 && $message !== '') {
                ShopOrder::where('id', $order['id'])->where('status', self::STATUS_PAID)->update([
                    'status' => self::STATUS_DELIVERED,
                    'secret' => $message,
                    'delivery_time' => time(),
                    'update_time' => time(),
                ]);
            } else {
                // 已支付待人工发货，前台展示提示语
                ShopOrder::where('id', $order['id'])->where('status', self::STATUS_PAID)->update([
                    'secret' => '付款成功，商品正在发货中，如有疑问请联系客服。',
                    'update_time' => time(),
                ]);
            }
        }

        $fresh = ShopOrder::where('id', $order['id'])->find()->toArray();
        if (intval($fresh['status']) === self::STATUS_DELIVERED) {
            self::sendDeliveryMail($fresh, $commodityArr);
        }
    }

    /**
     * 【自动发卡】事务内锁定候选卡行并落定：
     * 读候选与标记已售必须同事务 + lock(true)——只读不锁会出现并发下单同卡两卖
     * @param array $order 订单行
     * @return bool 是否全部取到并发出
     */
    public static function pullCards(array $order): bool
    {
        Db::startTrans();
        try {
            // 锁内读取真实订单快照，不信任调用方传来的卡池或预选卡。
            $current = ShopOrder::field('id,status,commodity_id,sku_id,card_id,card_num')->lock(true)->find($order['id']);
            if (!$current || intval($current['status']) !== self::STATUS_PAID) {
                Db::rollback();
                return false;
            }
            $order = $current->toArray();
            $num = intval($order['card_num']);
            // 发货顺序：0旧卡先发（默认，先进先出防旧库存积压过期） 1随机 2新卡先发
            $commodity = ShopCommodity::find(intval($order['commodity_id']));
            $mode = $commodity ? intval($commodity['delivery_auto_mode']) : 0;
            $dir = $mode === 1 ? 'rand()' : ($mode === 2 ? 'id desc' : 'id asc');
            // 只按订单的规格快照取卡；旧订单的 sku_id=0 永远不会占用规格卡。
            $query = ShopCard::where('commodity_id', intval($order['commodity_id']))
                ->where('sku_id', intval($order['sku_id'] ?? 0));
            if (intval($order['card_id'] ?? 0) > 0) {
                // 只交付仍归属本单的锁定卡，不接受被释放后重入库存的旧快照。
                $query->where('id', intval($order['card_id']))->where('status', 2)->where('order_id', intval($order['id']));
            } else {
                // 普通订单只从未售池取卡，永远不碰锁定/已售卡
                $query->where('status', 0);
            }
            $cards = $query->order($dir)
                ->limit($num)
                ->lock(true)
                ->select();
            if (count($cards) < $num) {
                // 一张都不发（部分发出会泄漏卡密又出库），订单保持已支付待发货
                Db::rollback();
                return false;
            }
            $ids = [];
            $secrets = [];
            foreach ($cards as $card) {
                $ids[] = $card['id'];
                if (intval($card['file_id'] ?? 0) === 0) {
                    $secrets[] = $card['secret'];
                }
            }
            ShopCard::where('id', 'in', $ids)->update([
                'status' => 1,
                'order_id' => intval($order['id']),
                'purchase_time' => time(),
                'update_time' => time(),
            ]);
            ShopOrder::where('id', $order['id'])->update([
                'status' => self::STATUS_DELIVERED,
                'secret' => implode("\n", $secrets),
                'delivery_time' => time(),
                'update_time' => time(),
            ]);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            return false;
        }
    }

    /**
     * 发货邮件通知：商品开启send_email且联系方式为邮箱（会员订单优先取会员邮箱）
     * @param array $order 订单行（已发货）
     * @param array $commodity 商品行
     * @return void
     */
    protected static function sendDeliveryMail(array $order, array $commodity): void
    {
        if (intval($commodity['send_email']) !== 1) {
            return;
        }
        $to = '';
        if (intval($order['user_id']) > 0) {
            $user = ShopUser::find(intval($order['user_id']));
            if ($user && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                $to = $user['email'];
            }
        } elseif (filter_var($order['contact'], FILTER_VALIDATE_EMAIL)) {
            $to = $order['contact'];
        }
        if ($to === '') {
            return;
        }
        $content = '<p>您购买的「' . htmlspecialchars($order['commodity_name']) . '」已发货，卡密如下：</p>'
            . '<pre style="background:#f5f5f5;padding:12px;border-radius:6px;white-space:pre-wrap;">' . htmlspecialchars($order['secret']) . '</pre>'
            . '<p>订单号：' . $order['trade_no'] . '，可随时到店铺订单查询页查看。</p>';
        try {
            SendService::mail($to, '【发货通知】您购买的卡密已发货', $content);
        } catch (\Throwable $e) {
            // 邮件失败不影响发货主流程
        }
    }

    /**
     * 关闭订单（仅待支付可关）：释放占用的优惠券次数
     * @param array $order 订单行
     * @return bool 是否实际完成关单；并发支付或已经关闭则返回 false。
     */
    public static function closeOrder(array $order): bool
    {
        if (intval($order['status']) !== self::STATUS_UNPAID) {
            return false;
        }
        Db::startTrans();
        try {
            $row = ShopOrder::field('id,status,card_id,coupon_id,user_id')->lock(true)->find($order['id']);
            if (!$row || intval($row['status']) !== self::STATUS_UNPAID) {
                Db::commit();
                return false;
            }
            ShopOrder::where('id', $row['id'])->update(['status' => self::STATUS_CLOSED, 'update_time' => time()]);
            // 预选卡随关单释放回可售池：仅释放仍归属本单的锁定卡，已发货的卡不受影响
            if (intval($row['card_id']) > 0) {
                ShopCard::where('id', intval($row['card_id']))->where('order_id', intval($row['id']))->where('status', 2)
                    ->update(['status' => 0, 'order_id' => 0, 'update_time' => time()]);
            }
            // 券在下单时已核销，关单时归还次数（券可能已被删除，容错处理）
            if (intval($row['coupon_id']) > 0) {
                $couponFields = 'id,use_life' . (ShopUserCouponService::supported() ? ',is_personal' : '');
                $coupon = ShopCoupon::field($couponFields)->lock(true)->find(intval($row['coupon_id']));
                if ($coupon && !empty($coupon['is_personal']) && intval($coupon['use_life']) <= 0) {
                    throw new \RuntimeException('个人券使用次数异常，关单已回滚');
                }
                if ($coupon && intval($coupon['use_life']) > 0) {
                    ShopCoupon::where('id', $coupon['id'])->update([
                        'use_life' => intval($coupon['use_life']) - 1,
                        'update_time' => time(),
                    ]);
                    if (!empty($coupon['is_personal'])) {
                        ShopUserCouponService::release((int)$row['coupon_id'], (int)$row['user_id'], (int)$row['id']);
                    }
                }
            }
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            // 关单失败必须交由调用方处理，否则页面会误报成功且无法发现券未归还。
            throw $e;
        }
    }

    /**
     * 关闭超时未支付订单（定时任务调用）：阈值0=不自动关闭
     * @return int 关闭数量
     */
    public static function closeExpired(): int
    {
        $minutes = intval(get_setting('shop_order_close_minutes'));
        if ($minutes <= 0) {
            return 0;
        }
        $line = time() - $minutes * 60;
        $orders = ShopOrder::field('id,status')->where('status', self::STATUS_UNPAID)->where('create_time', '<', $line)->limit(200)->select();
        $count = 0;
        foreach ($orders as $order) {
            try {
                if (self::closeOrder($order->toArray())) $count++;
            } catch (\Throwable $e) {
                // 单笔券数据损坏不能阻塞后续订单；留待运维修复后下次重试。
                trace('自动关单失败，订单ID：' . (int)$order['id'] . '，异常类型：' . get_class($e), 'error');
            }
        }
        return $count;
    }

    /** 查单失败限流：同来源（订单维度+IP维度）在窗口内最多失败次数 */
    const QUERY_FAIL_LIMIT = 8;

    /** 查单失败计数窗口（秒） */
    const QUERY_FAIL_WINDOW = 900;

    /** 查单来源维度与登录共用"操作+IP"计数前缀（见 self::credentialKey） */
    private const CREDENTIAL_SCOPE = 'order';

    /**
     * 游客查单：订单号或联系方式定位订单，自设查询密码的订单还须补填密码。
     * 查询/继续支付/文件下载共用本方法，失败限流按来源与查单输入合并计数。
     * 限流键只落摘要，缓存与日志都不含凭证原文。
     * TODO 同一联系方式有多笔订单时定位最近一笔；旧订单可再用订单号单独查询。
     * TODO 联系方式单独即可定位订单，知道买家邮箱/手机号的人能看到该买家最近一笔卡密，
     *      如需更严可在此处要求同时校验查询密码（会影响未开启自设密码商品的查单体验，需产品确认）。
     * 凭证规则：联系方式只定位游客订单；订单号按快照判断——未开启自设密码的订单凭订单号即可（仅游客订单），
     * 开启自设密码的订单必须匹配密码（会员订单同样只认密码，保持原有“订单号+密码”找回方式）。
     * @param string $identify 订单号或下单时填写的联系方式
     * @param string $password 查询密码（自设密码的订单必填）
     * @param string $tradeNo 联系方式定位后的目标订单号（续付/下载绑定的那一笔），空则取最近一笔
     * @return array 空数组=查无此单或凭证错误；need_password=已定位但缺查询密码；order=通过校验的订单行
     */
    public static function queryGuest(string $identify, string $password = '', string $tradeNo = ''): array
    {
        $identify = trim($identify);
        $password = trim($password);
        // 订单号与联系方式共用一个输入框，两者都不允许超长输入进入缓存键与 SQL。
        if ($identify === '' || mb_strlen($identify) > 64 || mb_strlen($password) > 64) {
            return [];
        }
        $orderKey = self::credentialKey('identify:' . mb_strtolower($identify));
        $sourceKey = self::credentialKey(self::CREDENTIAL_SCOPE . ':' . get_real_ip(true));
        // 原子预占，先来源后输入：已被来源限制的请求不再消耗任意订单的预算。
        $sourceToken = ThrottleService::reserve($sourceKey, self::QUERY_FAIL_LIMIT, self::QUERY_FAIL_WINDOW);
        if ($sourceToken === 0) {
            return [];
        }
        $orderToken = ThrottleService::reserve($orderKey, self::QUERY_FAIL_LIMIT, self::QUERY_FAIL_WINDOW);
        if ($orderToken === 0) {
            return [];
        }
        $order = self::locateGuestOrder($identify, $tradeNo);
        if (!$order) {
            return [];
        }
        // 未开启自设密码：订单号/联系方式本身即可定位，但只对游客订单成立，会员订单不得凭此查看。
        if (intval($order['query_mode']) === self::QUERY_BY_CONTACT) {
            if (intval($order['user_id']) !== 0) {
                return [];
            }
        } else {
            // 开启自设密码：必须补填密码；会员订单也沿用“订单号+密码”找回，保持原能力。
            if ($password === '') {
                return ['need_password' => true];
            }
            if (!hash_equals((string)$order['query_password'], $password)) {
                return [];
            }
        }
        // 凭证正确：只退回本次成功尝试占用的额度，不清空整键，避免借一次成功抵销积累的失败额度。
        ThrottleService::release($orderKey, $orderToken);
        ThrottleService::release($sourceKey, $sourceToken);
        $fields = 'id,user_id,trade_no,commodity_id,commodity_name,commodity_cover,sku_id,sku_name,card_id,card_num,unit_price,amount,'
            . 'coupon_money,pay_id,pay_name,pay_cost,pay_amount,status,secret,contact,query_mode,create_time,pay_time,delivery_time';
        $row = ShopOrder::field($fields . (ShopPurchaseFields::supported() ? ',purchase_data' : ''))->find((int)$order['id']);
        return $row ? ['order' => $row->toArray()] : [];
    }

    /**
     * 定位订单：18 位数字按订单号查询，其余按联系方式（只匹配游客订单）取目标订单或最近一笔。
     * 联系方式含个人隐私，绝不允许命中会员订单；订单号命中会员订单时由凭证规则决定是否放行。
     * @param string $identify 已规范化的订单号或联系方式
     * @param string $tradeNo 联系方式输入下要定位的具体订单号（续付/下载绑定结果卡片）
     * @return \app\common\model\ShopOrder|null
     */
    protected static function locateGuestOrder(string $identify, string $tradeNo = '')
    {
        $fields = 'id,user_id,query_password,query_mode,contact';
        if (preg_match('/\A[0-9]{18}\z/D', $identify) === 1) {
            return ShopOrder::field($fields)->where('trade_no', $identify)->find();
        }
        $query = ShopOrder::field($fields)->where('contact', $identify)->where('user_id', 0);
        // 同一联系方式下多笔订单：指定单号时只认该单，避免续付/下载切到其他订单。
        if (preg_match('/\A[0-9]{18}\z/D', $tradeNo) === 1) {
            $query->where('trade_no', $tradeNo);
        }
        return $query->order('id', 'desc')->find();
    }

    /**
     * 凭据失败计数键（订单维度与来源维度共用）：只落摘要，不落原文
     * @param string $identity 订单号或"范围:IP"
     * @return string
     */
    protected static function credentialKey(string $identity): string
    {
        return 'zz_shop_query_fail_' . hash('sha256', self::CREDENTIAL_SCOPE . ':' . $identity);
    }

    /**
     * 后台手动发货（手动发货商品）：写入发货内容并置已发货
     * @param array $order 订单行
     * @param string $secret 发货内容
     * @throws \Exception
     */
    public static function adminDeliver(array $order, string $secret): void
    {
        $secret = trim($secret);
        if ($secret === '') {
            throw new \Exception('请填写发货内容');
        }
        $row = ShopOrder::find($order['id']);
        if (!$row || intval($row['status']) !== self::STATUS_PAID) {
            throw new \Exception('仅"已支付"状态的订单可发货');
        }
        // 条件更新防止并发退款后再将订单覆盖为已发货。
        $updated = ShopOrder::where('id', $row['id'])->where('status', self::STATUS_PAID)->update([
            'status' => self::STATUS_DELIVERED,
            'secret' => $secret,
            'delivery_time' => time(),
            'update_time' => time(),
        ]);
        if (!$updated) {
            throw new \DomainException('订单状态已变更，请刷新后重试');
        }
        $commodity = ShopCommodity::find(intval($row['commodity_id']));
        if ($commodity) {
            self::sendDeliveryMail($row->toArray(), $commodity->toArray());
        }
    }

    /**
     * 后台重试自动发货（已支付但取卡失败/补卡后的订单）
     * @param array $order 订单行
     * @return bool
     * @throws \Exception
     */
    public static function adminRetryDeliver(array $order): bool
    {
        $row = ShopOrder::find($order['id']);
        if (!$row || intval($row['status']) !== self::STATUS_PAID) {
            throw new \Exception('仅"已支付待发货"的订单可重试发货');
        }
        $commodity = ShopCommodity::find(intval($row['commodity_id']));
        if (!$commodity || intval($commodity['delivery_way']) !== 0) {
            throw new \Exception('仅自动发货商品支持重试发卡');
        }
        return self::pullCards($row->toArray());
    }
}
