<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemQuick;
use app\common\model\SystemRole;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;

/**
 * 快捷入口（vben端）
 *
 * @ControllerAnnotation(title="快捷入口")
 */
class Quick extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemQuick();
    }

    /**
     * 快捷入口列表（默认按sort升序）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];
        $param['sortField'] = 'sort';
        $param['sortType'] = 'asc';
        $data = $this->model->buildTableParames($param, $where, '', [], [['field', 'id,title,icon,href,sort,status,remark,create_time,update_time']]);

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 状态切换：成功后清全部角色快捷入口缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $title = $this->model->getFieldData('title', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']]);
        if ($res) {
            $rows = SystemRole::field('id')->select();
            foreach ($rows as $v) {
                cache('zz_quick_' . $v->id, null);
            }
            add_log('修改快捷入口状态成功，权限名称：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改快捷入口状态失败，权限名称：' . $title);
            $this->fail('修改失败');
        }
    }

    /**
     * 排序修改：成功后清全部角色快捷入口缓存
     */
    /** @NodeAnotation(title="排序") */
    public function sort()
    {
        $param = input('post.');
        $title = $this->model->getFieldData('title', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['sort' => $param['value']]);
        if ($res) {
            $rows = SystemRole::field('id')->select();
            foreach ($rows as $v) {
                cache('zz_quick_' . $v->id, null);
            }
            add_log('修改快捷入口排序成功，权限名称：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改快捷入口排序失败，权限名称：' . $title);
            $this->fail('修改失败');
        }
    }

    /**
     * 添加快捷入口：成功后清全部角色快捷入口缓存
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $post = input('post.');
        $data = [
            'title' => $post['title'],
            'icon' => trim((string) ($post['icon'] ?? '')),
            'href' => $post['href'],
            'sort' => $post['sort'],
            'status' => 1,
            'remark' => $post['remark'],
        ];
        $res = $this->model->save($data);
        if ($res) {
            $rows = SystemRole::field('id')->select();
            foreach ($rows as $v) {
                cache('zz_quick_' . $v->id, null);
            }
            add_log('添加快捷入口成功，权限名称：' . $data['title']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加快捷入口失败，权限名称：' . $data['title']);
            $this->fail('添加失败');
        }
    }

    /**
     * 修改快捷入口：GET返回原始记录（表单回显），POST保存（成功后清全部角色快捷入口缓存）
     */
    /** @NodeAnotation(title="修改") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（vben表单用），id非数字视为非法请求（同旧代码判断）
            $id = input('id');
            if (is_numeric($id)) {
                $row = $this->model->field('id,title,icon,href,sort,status,remark,create_time,update_time')->find($id);
                $this->ok(['row' => $row ? $row->toArray() : '']);
            } else {
                $this->fail('访问出错');
            }
        }

        $post = input('post.');
        $data = [
            'title' => $post['title'],
            'href' => $post['href'],
            'sort' => $post['sort'],
            'remark' => $post['remark']
        ];
        // 旧客户端不提交图标时保留原值，避免覆盖历史数据。
        if (array_key_exists('icon', $post)) {
            $data['icon'] = trim((string) $post['icon']);
        }
        $res = $this->saveExisting('id', $post['id'], $data);
        if ($res) {
            $rows = SystemRole::field('id')->select();
            foreach ($rows as $v) {
                cache('zz_quick_' . $v->id, null);
            }
            add_log('修改快捷入口成功，权限名称：' . $data['title']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改快捷入口失败，权限名称：' . $data['title']);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：成功后清全部角色快捷入口缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $post = input('post.');
        $title = $this->model->getFieldData('title', $post['id']);
        $res = $this->model->where('id', 'in', $post['id'])->delete();
        if ($res) {
            $rows = SystemRole::field('id')->select();
            foreach ($rows as $v) {
                cache('zz_quick_' . $v->id, null);
            }
            add_log('删除快捷入口成功，权限名称：' . $title);
            $this->ok('', '删除成功');
        } else {
            add_log('删除快捷入口失败，权限名称：' . $title);
            $this->fail('删除失败');
        }
    }
}
