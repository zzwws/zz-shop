<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemNode;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\service\NodeService;

/**
 * 节点管理（vben端）
 *
 * @ControllerAnnotation(title="节点管理")
 */
class Node extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemNode();
    }

    /**
     * 用控制器节点挂载操作节点，返回实际父 ID，避免在节点名称里混入 HTML 缩进。
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $rows = $this->model->field('id,node,title,type,is_auth,create_time')->order('id')->select()->toArray();
        $groups = [];
        foreach ($rows as $row) {
            if ((int)$row['type'] === 1) {
                $groups[strtolower($row['node'])] = (int)$row['id'];
            }
        }
        foreach ($rows as &$row) {
            $controller = strtolower(explode('/', $row['node'], 2)[0]);
            $row['parent_id'] = (int)$row['type'] === 2 ? ($groups[$controller] ?? null) : null;
        }
        unset($row);
        $this->ok(ApiResponse::page($rows, count($rows)));
    }

    /**
     * 状态切换（is_auth是否参与鉴权）：成功后清RBAC权限缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $title = $this->model->where('id', $param['id'])->value('title');
        $res = $this->saveExisting('id', $param['id'], ['is_auth' => $param['status']]);
        if ($res) {
            cache('zz_auth', null);
            add_log('修改节点状态成功，节点标题：' . $title);
            $this->ok('', '修改状态成功');
        } else {
            add_log('修改节点状态失败，节点标题：' . $title);
            $this->fail('修改状态失败');
        }
    }

    /**
     * 节点更新（扫描注解刷新节点表）：refreshNode成功返回true、失败返回错误串
     */
    /** @NodeAnotation(title="节点更新") */
    public function refreshNode()
    {
        $res = NodeService::refreshNode(input('force'));
        if ($res === true) {
            $this->ok('', '节点更新成功');
        } else {
            $this->fail($res);
        }
    }

    /** 暂停清除：现有公共服务会直接删除已授权节点，且不返回删除数量。 */
    /** @NodeAnotation(title="清除失效节点") */
    public function clearNode()
    {
        // TODO 公共节点服务支持检查角色、部门、岗位引用并返回删除数量后恢复此功能。
        $this->fail('当前版本暂不支持安全清除失效节点');
    }
}
