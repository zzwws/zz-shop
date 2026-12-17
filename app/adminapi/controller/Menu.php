<?php

namespace app\adminapi\controller;

use app\common\controller\CommonController;

use app\common\model\SystemMenu;
use app\common\service\RoleService;

/** 为前端菜单选择组件提供当前用户可访问的菜单。 */
class Menu extends CommonController
{
    /** 只返回已启用且当前用户拥有对应节点权限的菜单。 */
    public function all()
    {
        $codes = RoleService::auth();
        if (!is_array($codes)) {
            $this->fail((string)$codes);
        }
        $allowed = array_fill_keys($codes, true);
        $rows = SystemMenu::field('title,href')->where('status', 1)->order('sort', 'asc')->select()->toArray();
        $menus = [];
        foreach ($rows as $row) {
            $node = str_replace('_', '', strtolower(trim((string)$row['href'])));
            if (isset($allowed[$node])) {
                $menus[] = ['name' => $row['title'], 'path' => $node];
            }
        }
        $this->ok($menus);
    }
}
