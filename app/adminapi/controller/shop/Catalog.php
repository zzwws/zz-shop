<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopCategory;
use app\common\model\ShopCommodity;
use app\common\model\ShopCommoditySku;
use app\common\service\RoleService;

/** 表单关联选项不依赖商品管理列表权限，只返回填写表单所需的字段。 */
class Catalog extends CommonController
{
    /** 只允许拥有对应商城功能的管理员查询选项，不返回价格、库存或卡密。 */
    public function options()
    {
        $scope = (string)request()->get('scope', '');
        $actions = [
            'commodity' => ['index', 'add', 'edit'],
            'card' => ['index', 'add', 'import', 'file', 'export'],
        ];
        $codes = RoleService::auth();
        $allowed = array_map(static fn ($action) => 'shop.' . $scope . '/' . $action, $actions[$scope] ?? []);
        if (!is_array($codes) || !array_intersect($allowed, $codes)) {
            ApiResponse::forbidden();
        }
        if ($scope === 'commodity') {
            $this->ok(ShopCategory::field('id,name,pid')->order('pid,sort,id')->select()->toArray());
        }
        $commodityId = (int)request()->get('commodity_id', 0);
        if ($commodityId > 0) {
            $this->ok(ShopCommoditySku::field('id,name,status')->where('commodity_id', $commodityId)
                ->order('sort', 'desc')->order('id')->select()->toArray());
        }
        $this->ok(ShopCommodity::field('id,name')->where('delivery_way', 0)->order('id', 'desc')->select()->toArray());
    }
}
