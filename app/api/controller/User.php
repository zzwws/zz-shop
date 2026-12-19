<?php

namespace app\api\controller;

use app\common\model\ShopUser;
use app\common\model\ShopUserBill;
use app\common\model\ShopUserRecharge;
use app\common\model\ShopWithdraw;
use app\common\service\ShopMessageService;
use app\common\service\ShopOrderService;
use app\common\service\ShopRechargeService;
use app\common\service\ShopTicketService;
use app\common\service\ShopUserService;
use app\common\service\ShopWithdrawService;
use app\common\service\UploadService;
use think\facade\Db;

/**
 * 会员中心接口：面板/资料/密码/订单/流水/充值/推广/提现/工单/消息
 */
class User extends Base
{
    /**
     * 会员中心面板（统计+快捷数字）
     */
    public function dashboard()
    {
        $user = $this->requireUser();
        $this->ok(ShopUserService::dashboard($user));
    }

    /**
     * 会员资料（含收款账号，供提现页回显）
     */
    public function profile()
    {
        $user = $this->requireUser();
        $this->ok([
            'id' => intval($user['id']),
            'username' => $user['username'],
            'email' => (string)$user['email'],
            'phone' => (string)$user['phone'],
            'alipay' => (string)$user['alipay'],
            'wechat' => (string)$user['wechat'],
            'usdt' => (string)$user['usdt'],
            'avatar' => $user['avatar'] ? zz_file_url($user['avatar']) : '',
        ]);
    }

    /**
     * 更新会员资料（邮箱/手机号/收款账号）
     */
    public function profileSave()
    {
        $user = $this->requireUser();
        $param = $this->jsonBody();
        $data = [];
        foreach (['email' => 128, 'phone' => 16, 'alipay' => 64, 'wechat' => 64, 'usdt' => 128] as $field => $maxLength) {
            if (!array_key_exists($field, $param)) continue;
            if (!is_string($param[$field]) || mb_strlen(trim($param[$field])) > $maxLength) $this->fail('资料格式不正确或过长');
            $value = trim($param[$field]);
            if ($field === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) $this->fail('邮箱格式不正确');
            if ($field === 'phone' && $value !== '' && !preg_match('/\A1[3-9][0-9]{9}\z/', $value)) $this->fail('手机号格式不正确');
            $data[$field] = $value;
        }
        try {
            ShopUserService::saveProfile((int)$user['id'], $data, $this->bodyString($param, 'password'), $this->bodyString($param, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok(null, '保存成功');
    }

    /**
     * 上传并立即保存当前会员头像，不接受客户端指定的文件路径。
     */
    public function avatarUpload()
    {
        $user = $this->requireUser();
        if (!request()->isPost()) {
            $this->fail('请求方式错误');
        }
        try {
            $file = request()->file('file');
        } catch (\Throwable $e) {
            $file = null;
        }
        if (!$file || $file->getSize() > 2 * 1024 * 1024 || $file->getSize() <= 0) {
            $this->fail('请选择不超过2MB的图片');
        }
        // 同时核对扩展名、实际 MIME 和图片头，避免伪造后缀上传可执行文件或 SVG。
        // MIME 取自 getimagesize 读出的文件头（不依赖 fileinfo 扩展），与扩展名、图片类型三者必须一致。
        $types = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP];
        $ext = strtolower($file->getOriginalExtension());
        $image = @getimagesize($file->getPathname());
        if (!isset($types[$ext]) || !$image || $image[2] !== $types[$ext] || $image['mime'] !== image_type_to_mime_type($types[$ext])) {
            $this->fail('仅支持 JPG、PNG、GIF、WebP 图片');
        }
        $result = UploadService::upload('avatar');
        if ($result['code'] !== 1) {
            $this->fail($result['msg']);
        }
        $path = $result['data']['url'];
        ShopUser::where('id', $user['id'])->update(['avatar' => $path, 'update_time' => time()]);
        UploadService::markUsed($path);
        $this->ok(['avatar' => zz_file_url($path)], '头像上传成功');
    }

    /**
     * 修改密码
     * 参数：old_password/password/totp_code
     */
    public function password()
    {
        $user = $this->requireUser();
        $param = $this->jsonBody();
        try {
            ShopUserService::changePassword($user, $this->bodyString($param, 'old_password'),
                $this->bodyString($param, 'password'), $this->bodyString($param, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok(null, '密码已修改，请重新登录');
    }

    /**
     * 余额流水列表
     * 参数：page/limit/type(选填 0支出1收入)/scene(选填)
     */
    public function bill()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $where = [['user_id', '=', $user['id']]];
        if (isset($param['type']) && $param['type'] !== '') {
            $where[] = ['type', '=', intval($param['type'])];
        }
        if (!empty($param['scene'])) {
            $where[] = ['scene', '=', trim((string)$param['scene'])];
        }
        $query = (new ShopUserBill())->where($where);
        $count = $query->count();
        $rows = $query->order('id', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => intval($row['id']),
                'amount' => floatval($row['amount']),
                'balance' => floatval($row['balance']),
                'type' => intval($row['type']),
                'scene' => $row['scene'],
                'log' => $row['log'],
                'create_time' => (string)$row['create_time'],
            ];
        }
        $this->ok(['list' => $list, 'count' => $count]);
    }

    /** 会员卡密库按交付项分页：每张已售卡一条，无已售卡的商家发货按订单保留完整内容。 */
    public function secrets()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $keyword = $param['keyword'] ?? '';
        if (!is_string($keyword) || mb_strlen($keyword) > 120) {
            $this->fail('搜索内容应为不超过120个字符的订单号或商品名');
        }
        $keyword = trim($keyword);
        // 已售约束放在关联条件中，既排除锁定的预选卡，又保留没有卡行的人工发货。
        // 自动发货的订单正文是所有文本卡的副本，不能再追加一条；文件卡则不要求有正文。
        $query = Db::name('shop_order')->alias('o')
            ->leftJoin('shop_card c', 'c.order_id = o.id AND c.status = 1')
            ->where('o.user_id', (int)$user['id'])->where('o.status', ShopOrderService::STATUS_DELIVERED)
            ->whereRaw("(c.file_id > 0 OR TRIM(COALESCE(c.secret, o.secret)) <> '')");
        if ($keyword !== '') {
            $query->where('o.trade_no|o.commodity_name', 'like', '%' . addcslashes($keyword, '\\%_') . '%');
        }
        $count = (clone $query)->count();
        $rows = $query->leftJoin('shop_card_file f', 'f.id = c.file_id')
            ->field('o.trade_no,o.commodity_name,o.sku_name,o.delivery_time,c.id AS card_id,c.file_id,c.purchase_time,f.name AS file_name,f.size AS file_size')
            ->fieldRaw('COALESCE(c.secret, o.secret) AS content')
            ->order(['o.delivery_time' => 'desc', 'o.id' => 'desc', 'c.id' => 'desc'])
            ->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $cardId = (int)$row['card_id'];
            $isFile = (int)$row['file_id'] > 0;
            $time = (int)($row['purchase_time'] ?: $row['delivery_time']);
            $list[] = [
                'id' => $cardId ?: 'order:' . $row['trade_no'],
                'type' => $isFile ? 'file' : ($cardId ? 'text' : 'manual'),
                'trade_no' => $row['trade_no'],
                'commodity_name' => $row['commodity_name'],
                'sku_name' => (string)$row['sku_name'],
                'secret' => $isFile ? '' : (string)$row['content'],
                // 与订单详情一致：下载使用卡号而非文件表主键，路径永不返回给浏览器。
                'file' => $isFile && $row['file_name'] !== null
                    ? ['id' => $cardId, 'name' => $row['file_name'], 'size' => (int)$row['file_size']] : null,
                'purchase_time' => $time ? date('Y-m-d H:i:s', $time) : '',
            ];
        }
        $this->ok(['list' => $list, 'count' => $count], 'ok', ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 我的优惠券：本人被定向发放的券（含可用/已用与共享券当前可用性）。
     * 共享券（无人持有）不在此列，仍按券码直接使用。
     */
    public function coupons()
    {
        $user = $this->requireUser();
        if (!\app\common\service\ShopUserCouponService::supported()) {
            $this->ok(['list' => [], 'count' => 0], 'ok', ['Cache-Control' => 'no-store']);
        }
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $query = Db::name('shop_user_coupon')->alias('uc')
            ->join('shop_coupon c', 'c.id = uc.coupon_id')->where('uc.user_id', intval($user['id']));
        $count = (clone $query)->count();
        $rows = $query->field('uc.id,uc.status as used,uc.create_time,c.code,c.commodity_id,c.category_id,c.mode,c.money,c.expire_time,c.status as coupon_status,c.life,c.use_life')
            ->order('uc.id', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $goodsIds = array_unique(array_filter(array_column($rows, 'commodity_id')));
        $categoryIds = array_unique(array_filter(array_column($rows, 'category_id')));
        $goods = $goodsIds ? \app\common\model\ShopCommodity::where('id', 'in', $goodsIds)->column('name', 'id') : [];
        $categories = $categoryIds ? \app\common\model\ShopCategory::where('id', 'in', $categoryIds)->column('name', 'id') : [];
        $list = [];
        foreach ($rows as $row) {
            // 适用范围展示与下单校验同一口径：指定商品 > 指定分类 > 全场。
            $scope = '全场通用';
            if (intval($row['commodity_id']) > 0) {
                $scope = '指定商品：' . ($goods[(int)$row['commodity_id']] ?? '已删除');
            } elseif (intval($row['category_id']) > 0) {
                $scope = '指定分类：' . ($categories[(int)$row['category_id']] ?? '已删除');
            }
            $unusable = '';
            if (intval($row['coupon_status']) !== 1) {
                $unusable = '优惠券已停用';
            } elseif (!empty($row['expire_time']) && intval($row['expire_time']) < time()) {
                $unusable = '已过期';
            } elseif ((int)$row['use_life'] >= (int)$row['life']) {
                $unusable = '已用尽';
            }
            $list[] = [
                'id' => intval($row['id']),
                'code' => $row['code'],
                'mode' => intval($row['mode']),
                'money' => floatval($row['money']),
                'scope' => $scope,
                'expire_time' => !empty($row['expire_time']) ? date('Y-m-d H:i', intval($row['expire_time'])) : '永久',
                'used' => intval($row['used']) === 1,
                'unusable' => $unusable,
                'granted_at' => !empty($row['create_time']) ? date('Y-m-d H:i:s', (int)$row['create_time']) : '',
            ];
        }
        $this->ok(['list' => $list, 'count' => $count], 'ok', ['Cache-Control' => 'no-store']);
    }

    /**
     * 创建充值单（在线支付）
     * 参数：amount/pay_id
     */
    public function recharge()
    {
        $user = $this->requireUser();
        $param = $this->params();
        try {
            $result = ShopRechargeService::create($user, floatval($param['amount'] ?? 0), intval($param['pay_id'] ?? 0));
        } catch (\Throwable $e) {
            $this->apiError($e);
        }
        $this->ok(['pay' => $result['pay'], 'trade_no' => $result['recharge']['trade_no']], '充值单已创建');
    }

    /**
     * 充值记录列表
     */
    public function recharges()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $query = (new ShopUserRecharge())->where('user_id', $user['id']);
        $count = $query->count();
        $rows = $query->order('id', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'trade_no' => $row['trade_no'],
                'amount' => floatval($row['amount']),
                'gift' => floatval($row['gift']),
                'pay_amount' => floatval($row['pay_amount']),
                'pay_name' => $row['pay_name'],
                'status' => intval($row['status']),
                'create_time' => (string)$row['create_time'],
            ];
        }
        $this->ok(['list' => $list, 'count' => $count]);
    }

    /**
     * 推广中心：邀请码/链接、下级人数、累计佣金、佣金明细
     */
    public function promote()
    {
        $user = $this->requireUser();
        $level = ShopUserService::levelOf($user);
        $downline = ShopUser::where('pid', $user['id'])->count();
        $commissionTotal = (float)ShopUserBill::where('user_id', $user['id'])->where('scene', 'commission')->sum('amount');
        // 下级列表（昵称脱敏：只给用户名打码后的形式，保护双方隐私）
        $children = ShopUser::field('id,username,create_time')->where('pid', $user['id'])->order('id', 'desc')->limit(20)->select()->toArray();
        foreach ($children as &$child) {
            $child['username'] = mb_substr($child['username'], 0, 2) . '***';
        }
        unset($child);
        $this->ok([
            'invite_code' => $user['invite_code'],
            'invite_url' => request()->domain() . '/#/login?invite=' . $user['invite_code'],
            'commission_rate' => floatval($level['commission']),
            'downline_count' => intval($downline),
            'commission_total' => round($commissionTotal, 2),
            'children' => $children,
        ]);
    }

    /**
     * 申请提现
     * 参数：amount/type/account/password/totp_code，凭据只从 JSON 请求体读取。
     */
    public function withdraw()
    {
        $user = $this->requireUser();
        $param = $this->jsonBody();
        $amount = $param['amount'] ?? 0;
        $type = filter_var($param['type'] ?? null, FILTER_VALIDATE_INT);
        if (!is_numeric($amount) || $type === false) $this->fail('提现参数格式不正确');
        try {
            $row = ShopWithdrawService::apply($user, (float)$amount, $type, $this->bodyString($param, 'account'),
                $this->bodyString($param, 'password'), $this->bodyString($param, 'totp_code'));
        } catch (\Throwable $e) {
            $this->credentialError($e);
        }
        $this->ok($row, '提现申请已提交，请等待审核');
    }

    /**
     * 提现记录列表
     */
    public function withdraws()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $query = (new ShopWithdraw())->where('user_id', $user['id']);
        $count = $query->count();
        $rows = $query->order('id', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'trade_no' => $row['trade_no'],
                'amount' => floatval($row['amount']),
                'fee' => floatval($row['fee']),
                'real_amount' => floatval($row['real_amount']),
                'type' => intval($row['type']),
                'type_name' => ShopWithdrawService::typeName(intval($row['type'])),
                'account' => $row['account'],
                'status' => intval($row['status']),
                'message' => (string)$row['message'],
                'create_time' => (string)$row['create_time'],
            ];
        }
        $this->ok(['list' => $list, 'count' => $count]);
    }

    /**
     * 我的工单列表
     */
    public function tickets()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $query = (new \app\common\model\ShopTicket())->where('user_id', $user['id']);
        $count = $query->count();
        $rows = $query->order('update_time', 'desc')->limit(($page - 1) * $limit, $limit)->select()->toArray();
        $this->ok(['list' => $rows, 'count' => $count]);
    }

    /**
     * 创建工单
     * 参数：title/content/type/priority/order_trade_no(选填)
     */
    public function ticketCreate()
    {
        $user = $this->requireUser();
        $param = $this->params();
        try {
            $ticket = ShopTicketService::create($user, $param);
        } catch (\Throwable $e) {
            $this->apiError($e);
        }
        $this->ok($ticket, '工单已提交');
    }

    /**
     * 工单详情+消息（打开即清零本人未读）
     * 参数：id
     */
    public function ticketDetail()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $data = ShopTicketService::userDetail($user, intval($param['id'] ?? 0));
        if (!$data) {
            $this->fail('工单不存在');
        }
        $this->ok($data);
    }

    /**
     * 回复工单
     * 参数：id/content
     */
    public function ticketReply()
    {
        $user = $this->requireUser();
        $param = $this->params();
        try {
            ShopTicketService::userReply($user, intval($param['id'] ?? 0), (string)($param['content'] ?? ''));
        } catch (\Throwable $e) {
            $this->apiError($e);
        }
        $this->ok(null, '回复成功');
    }

    /**
     * 关闭工单
     */
    public function ticketClose()
    {
        $user = $this->requireUser();
        $param = $this->params();
        try {
            ShopTicketService::userClose($user, intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            $this->apiError($e);
        }
        $this->ok(null, '工单已关闭');
    }

    /**
     * 站内消息列表
     */
    public function messages()
    {
        $user = $this->requireUser();
        $param = $this->params();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = min(50, max(1, intval($param['limit'] ?? 15)));
        $this->ok(ShopMessageService::userList($user['id'], $page, $limit));
    }

    /**
     * 标记消息已读
     * 参数：id
     */
    public function messageRead()
    {
        $user = $this->requireUser();
        $param = $this->params();
        ShopMessageService::markRead($user['id'], intval($param['id'] ?? 0));
        $this->ok();
    }
}
