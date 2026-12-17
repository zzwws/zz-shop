<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopCommodity;
use app\common\model\ShopCoupon;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use app\common\service\ShopUserCouponService;

/**
 * @ControllerAnnotation(title="优惠券")
 */
class Coupon extends CommonController
{
    public function __construct()
    {
        $this->model = new ShopCoupon();
    }

    /**
     * 优惠券列表
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
            $param = input('post.');
            $where = [];
            if (!empty($param['search']['code'])) {
                $where[] = ['code', 'like', '%' . trim($param['search']['code']) . '%'];
            }
            if (!empty($param['search']['commodity_id'])) {
                $where[] = ['commodity_id', '=', intval($param['search']['commodity_id'])];
            }
            if (isset($param['search']['status']) && $param['search']['status'] !== '') {
                $where[] = ['status', '=', intval($param['search']['status'])];
            }
            $supported = ShopUserCouponService::supported();
            $fields = 'id,code,commodity_id,category_id,mode,money,life,use_life,expire_time,status,note,create_time,update_time';
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', $fields . ($supported ? ',is_personal' : '')]);
            foreach ($data['data'] as &$row) {
                $row['expire_text'] = $row['expire_time'] ? date('Y-m-d H:i', intval($row['expire_time'])) : '永久';
                $row['mode_text'] = intval($row['mode']) === 1 ? '按单价' . rtrim(rtrim($row['money'], '0'), '.') . '%抵扣' : '固定减¥' . $row['money'];
                $row['grant_available'] = $supported && ShopUserCouponService::grantEnabled();
                $row['is_personal'] = intval($row['is_personal'] ?? 0);
            }
            unset($row);
            $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
        
    }

    /**
     * 批量生成优惠券
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
            $param = input('post.');
            $num = min(1000, max(1, intval($param['num'] ?? 1)));
            $mode = intval($param['mode'] ?? 0);
            $money = floatval($param['money'] ?? 0);
            if ($money <= 0) {
                $this->fail('请填写抵扣金额或百分比');
            }
            if ($mode === 1 && $money >= 100) {
                $this->fail('按百分比抵扣时取值须小于100');
            }
            $commodityId = intval($param['commodity_id'] ?? 0);
            $categoryId = intval($param['category_id'] ?? 0);
            if ($commodityId > 0 && !(new ShopCommodity())->field('id')->find($commodityId)) {
                $this->fail('指定的商品不存在');
            }
            $life = min(100000, max(1, intval($param['life'] ?? 1)));
            $expire = !empty($param['expire_time']) ? strtotime((string)$param['expire_time']) : null;
            if ($expire !== null && $expire < time()) {
                $this->fail('过期时间不能早于当前时间');
            }
            $prefix = strtoupper(trim((string)($param['prefix'] ?? '')));
            if (!preg_match('/^[A-Z0-9]{0,8}$/', $prefix)) {
                $this->fail('券码前缀仅限1-8位大写字母或数字');
            }
            $insert = [];
            for ($i = 0; $i < $num; $i++) {
                $insert[] = [
                    // 券码=前缀+16位随机大写串，撞码由唯一索引兜底重试整批
                    'code' => $prefix . substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(14))), 0, 16),
                    'commodity_id' => $commodityId,
                    'category_id' => $categoryId,
                    'mode' => $mode,
                    'money' => sprintf('%.2f', $money),
                    'life' => $life,
                    'use_life' => 0,
                    'expire_time' => $expire,
                    'status' => 1,
                    'note' => mb_substr(trim((string)($param['note'] ?? '')), 0, 64),
                    'create_time' => time(),
                    'update_time' => time(),
                ];
            }
            try {
                $this->model->insertAll($insert);
            } catch (\Throwable $e) {
                $this->fail('生成失败：' . $e->getMessage());
            }
            add_log('批量生成优惠券 ' . $num . ' 张，前缀：' . ($prefix ?: '无'));
            $this->ok('', '成功生成 ' . $num . ' 张优惠券');
        
    }

    /**
     * 编辑优惠券
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $mode = intval($param['mode'] ?? 0);
            $money = floatval($param['money'] ?? 0);
            if ($money <= 0 || ($mode === 1 && $money >= 100)) {
                $this->fail('抵扣数值不合法');
            }
            $life = max(1, intval($param['life'] ?? 1));
            $expiry = !empty($param['expire_time']) ? strtotime((string)$param['expire_time']) : null;
            if ($expiry === false) $this->fail('过期时间格式不正确');
            try {
                ShopUserCouponService::updateCoupon(intval($param['id'] ?? 0), [
                    'mode' => $mode, 'money' => sprintf('%.2f', $money), 'life' => $life,
                    'expire_time' => $expiry, 'status' => intval($param['status'] ?? 1),
                    'note' => mb_substr(trim((string)($param['note'] ?? '')), 0, 64),
                ]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
            if (isset($error)) $this->fail($error);
            add_log('编辑优惠券，ID：' . intval($param['id'] ?? 0));
            $this->ok('', '修改成功');
        }
        $row = $this->model->field('id,code,commodity_id,category_id,mode,money,life,use_life,expire_time,status,note,create_time,update_time')->find(input('id'));
        if (!$row) {
            $this->fail('优惠券不存在');
        }
        $row['expire_text'] = $row['expire_time'] ? date('Y-m-d H:i:s', intval($row['expire_time'])) : '';
        $this->ok(['row' => $row]);
    }

    /**
     * 删除优惠券（已用尽的也不留档，流水在订单上有记录）
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
            $param = input('post.');
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($param['id'] ?? [])), static fn($id) => $id > 0)));
            sort($ids);
            if (!$ids) $this->fail('请选择优惠券');
            if (count($ids) > 1000) $this->fail('单次最多删除1000张优惠券');
            try {
                $res = ShopUserCouponService::deleteCoupons($ids);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
            if (isset($error)) $this->fail($error);
            if (!$res) $this->fail('删除失败');
            add_log('删除优惠券，ID：' . implode(',', $ids));
            $this->ok('', '删除成功');
        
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
     * 定向发放：把券授权给指定会员（逗号分隔用户名）。核销仍走共享券次数模型；
     * 发放后仅持有人可用，重复发放按跳过处理，不影响已有授权。
     */
    /** @NodeAnotation(title="定向发券") */
    public function grant()
    {
        if (!request()->isPost()) $this->fail('请求方式错误');
        $param = input('post.');
        $raw = $param['usernames'] ?? '';
        if (!is_string($raw) || strlen($raw) > 1700) $this->fail('会员用户名格式不正确');
        $usernames = array_values(array_unique(array_filter(array_map(static fn($v) => strtolower(trim($v)), explode(',', $raw)), 'strlen')));
        if (!$usernames || count($usernames) > 100) $this->fail('请填写1至100个会员用户名');
        foreach ($usernames as $name) {
            if (!preg_match('/\A[a-z0-9_]{3,16}\z/', $name)) $this->fail('会员用户名格式不正确');
        }
        try {
            $result = ShopUserCouponService::grant((int)($param['id'] ?? 0), $usernames);
        } catch (\DomainException $e) {
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            trace('定向发券失败：' . get_class($e), 'error');
            $error = '发券失败，请稍后重试';
        }
        if (isset($error)) $this->fail($error);
        add_log('定向发放优惠券ID：' . (int)$param['id'] . '，成功' . count($result['granted']) . '，跳过' . count($result['skipped']) . '，未找到' . count($result['missing']));
        $this->ok($result, '发放成功 ' . count($result['granted']) . ' 人');
    }
}
