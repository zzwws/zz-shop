<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemMenu;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\service\MenuService;

/**
 * 菜单管理（vben端）
 * 旧视图变量（上级菜单下拉、原始记录）随GET分支原样带出供vben表单使用
 *
 * @ControllerAnnotation(title="菜单管理")
 */
class Menu extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemMenu();
    }

    /**
     * 菜单列表：全量输出并转vben表格字段命名（authorityId/authorityName等）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $menu = $this->model->field('id,pid,title,icon,href,sort,status,remark,target')
            ->order('sort', 'asc')->select()->toArray();
        $count = count($menu);
        $data = [];
        foreach ($menu as $v) {
            $data[] = [
                'authorityId' => $v['id'],
                'authorityName' => $v['title'],
                'icon' => $v['icon'],
                'orderNumber' => $v['sort'],
                'menuUrl' => $v['href'],
                'authority' => '',
                'checked' => 0,
                'isMenu' => $v['pid'] == 0 ? 0 : 1,
                'parentId' => $v['pid'],
                // remark/target必须带出：编辑表单按原值回显，缺失会把已有备注/打开方式静默清空
                'remark' => $v['remark'],
                'status' => $v['status'],
                'target' => $v['target'],
            ];
        }
        $data2['data'] = $data;
        $data2['count'] = $count;

        $this->ok(ApiResponse::page($data2['data'], intval($data2['count'])));
    }

    /**
     * 状态切换：成功后清全部菜单初始化缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $title = SystemMenu::where('id', $param['id'])->value('title');
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']]);
        if ($res) {
            MenuService::clearInitCache();
            add_log('修改菜单状态成功，菜单名称：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改菜单状态失败，菜单名称：' . $title);
            $this->fail('修改失败');
        }
    }

    /**
     * 排序修改：成功后清全部菜单初始化缓存
     */
    /** @NodeAnotation(title="排序") */
    public function sort()
    {
        $param = input('post.');
        $title = SystemMenu::where('id', $param['id'])->value('title');
        $res = $this->saveExisting('id', $param['id'], ['sort' => $param['value']]);
        if ($res) {
            MenuService::clearInitCache();
            add_log('修改菜单排序成功，菜单名称：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改菜单排序失败，菜单名称：' . $title);
            $this->fail('修改失败');
        }
    }

    /**
     * 添加菜单：GET返回表单回显数据（上级菜单下拉列表），POST保存
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        if (request()->isGet()) {
            // 表单回显：上级菜单下拉数据（旧视图变量原样带出，id为空串标识新增态）
            $this->ok(['menu' => MenuService::getPidMenuList(), 'id' => '']);
        }

        $post = input('post.');
        $data = [
            'pid' => $post['pid'],
            'title' => $post['title'],
            'icon' => trim((string) ($post['icon'] ?? '')),
            'href' => trim($post['href']),
            'target' => $post['target'],
            'sort' => $post['sort'],
            'status' => 1,
            'remark' => $post['remark'],
        ];
        $res = $this->model->save($data);
        if ($res) {
            MenuService::clearInitCache();
            add_log('添加菜单成功，菜单名称：' . $data['title']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加菜单失败，菜单名称：' . $data['title']);
            $this->fail('添加失败');
        }
    }

    /**
     * 添加下级（GET）：返回表单回显数据（上级菜单下拉列表+预选父级id），旧版为纯视图方法
     */
    /** @NodeAnotation(title="添加下级") */
    public function addSub()
    {
        $menu = MenuService::getPidMenuList();
        $id = input('id');
        $this->ok(['menu' => $menu, 'id' => $id]);
    }

    /**
     * 修改菜单：GET返回原始记录与表单回显数据（含防越权id校验），POST保存
     */
    /** @NodeAnotation(title="修改") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（menuRow）与上级菜单下拉数据（旧视图变量原样带出）
            $id = input('id');
            if (is_numeric($id)) {
                $row = $this->model->field('pid')->find($id);
                $menuRow = $this->model->field('id,pid,title,icon,href,target,sort,status,remark,create_time,update_time')->where('id', $id)->find();
                $menu = MenuService::getPidMenuList();
                $this->ok([
                    'menuRow' => $menuRow ? $menuRow->toArray() : null,
                    'menu' => $menu,
                    'id' => $id,
                    'row' => $row ? $row->toArray() : '',
                ]);
            } else {
                $this->fail('访问出错');
            }
        }

        $post = input('post.');
        $data = [
            'pid' => $post['pid'],
            'title' => $post['title'],
            'href' => trim($post['href']),
            'target' => $post['target'],
            'sort' => $post['sort'],
            'remark' => $post['remark'],
        ];
        // 旧客户端不提交图标时保留原值，避免覆盖历史数据。
        if (array_key_exists('icon', $post)) {
            $data['icon'] = trim((string) $post['icon']);
        }
        $res = $this->saveExisting('id', $post['id'], $data);
        if ($res) {
            MenuService::clearInitCache();
            add_log('修改菜单成功，菜单名称：' . $data['title']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改菜单失败，菜单名称：' . $data['title']);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：删除自身并连带删除其直接子级，成功后清全部菜单初始化缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $post = input('post.');
        $title = [];
        $rows = $this->model->field('title')->where('id', 'in', $post['id'])->select();
        foreach ($rows as $v) {
            if (!in_array($v->title, $title)) {
                $title[] = $v->title;
            }
        }
        $title = implode(',', $title);
        $res = $this->model->where('id', 'in', $post['id'])->delete();
        if ($res) {
            $this->model->where('pid', 'in', $post['id'])->delete();
            MenuService::clearInitCache();
            add_log('删除菜单成功，菜单名称：' . $title);
            $this->ok('', '删除成功');
        } else {
            add_log('删除菜单失败，菜单名称：' . $title);
            $this->fail('删除失败');
        }
    }
}
