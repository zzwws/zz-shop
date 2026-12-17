<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemNotice;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\service\UploadService;

/**
 * 系统公告（vben端）
 *
 * @ControllerAnnotation(title="系统公告")
 */
class Notice extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemNotice();
    }

    /**
     * 公告列表（默认按sort倒序）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['time'])) {
            $time = explode(' - ', $param['search']['time']);
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }

        if (!empty($param['search']['title'])) {
            $where[] = ['title', 'like', '%' . $param['search']['title'] . '%'];
        }

        if (!empty($param['search']['content'])) {
            $where[] = ['content', 'like', '%' . $param['search']['content'] . '%'];
        }

        $param['sortField'] = 'sort';
        $param['sortType'] = 'desc';

        $data = $this->model->buildTableParames($param, $where);

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 添加公告：成功后标记内容图片已使用并清公告缓存
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $param = input('post.');

        $data = [
            'title' => $param['title'],
            'content' => $param['content'],
            'status' => $param['status'],
            'sort' => $param['sort'],
        ];

        $res = $this->model->save($data);
        if ($res) {
            // 保存成功后公告内容里的图片标记为已使用，避免被定时任务当未使用文件清理
            UploadService::markUsed($data['content']);
            cache('zz_notice', null);
            add_log('添加系统公告成功，标题：' . $data['title']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加系统公告失败，标题：' . $data['title']);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑公告：GET返回原始记录（表单回显），POST保存（成功后标记内容图片已使用并清公告缓存）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（vben表单用）
            $row = $this->model->find(input('id'));
            if (!$row) {
                $this->fail('获取失败');
            }
            $this->ok(['row' => $row->toArray()]);
        }

        $param = input('post.');

        $data = [
            'title' => $param['title'],
            'content' => $param['content'],
            'status' => $param['status'],
            'sort' => $param['sort']
        ];

        $res = $this->saveExisting('id', $param['id'], $data);
        if ($res) {
            // 保存成功后公告内容里的图片标记为已使用，避免被定时任务当未使用文件清理
            UploadService::markUsed($data['content']);
            cache('zz_notice', null);
            add_log('修改系统公告成功，标题：' . $data['title']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改系统公告失败，标题：' . $data['title']);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：成功后清公告缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $title = $this->model->getFieldData('title', $param['id']);
        $res = $this->model->where('id', 'in', $param['id'])->delete();
        if ($res) {
            cache('zz_notice', null);
            add_log('删除系统公告成功，标题：' . $title);
            $this->ok('', '删除成功');
        } else {
            add_log('删除系统公告失败，标题：' . $title);
            $this->fail('删除失败');
        }
    }

    /**
     * 状态切换：成功后清公告缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $title = $this->model->getFieldData('title', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']]);
        if ($res) {
            cache('zz_notice', null);
            add_log('修改系统公告状态成功，标题：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改系统公告状态失败，标题：' . $title);
            $this->fail('修改失败');
        }
    }

    /**
     * 排序修改：成功后清公告缓存
     */
    /** @NodeAnotation(title="排序") */
    public function sort()
    {
        $param = input('post.');
        $title = $this->model->getFieldData('title', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['sort' => $param['value']]);
        if ($res) {
            cache('zz_notice', null);
            add_log('修改系统公告排序成功，标题：' . $title);
            $this->ok('', '修改成功');
        } else {
            add_log('修改系统公告排序失败，标题：' . $title);
            $this->fail('修改失败');
        }
    }
}
