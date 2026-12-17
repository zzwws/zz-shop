<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemNode;
use app\common\model\SystemRole;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\adminapi\service\RoleIntegrityService;
use DomainException;
use app\common\constants\AdminConstant;
use app\common\service\RoleService;

/**
 * 角色管理（vben端）
 *
 * @ControllerAnnotation(title="角色管理")
 */
class Role extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemRole();
    }

    /**
     * 角色列表：auth节点id集合转标题串展示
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

        if (!empty($param['search']['role'])) {
            $where[] = ['id', '=', $param['search']['role']];
        }

        if (isset($param['search']['status']) && $param['search']['status'] != '') {
            $where[] = ['status', '=', $param['search']['status']];
        }

        $data = $this->model->buildTableParames($param, $where);
        foreach ($data['data'] as &$v) {
            // 原始节点id串保留在auth_id：编辑回显需要id而非标题（旧代码auth被标题覆盖，vben端无法回显勾选）
            $v['auth_id'] = $v['auth'];
            $title = [];
            $node = SystemNode::field('title')->where('id', 'in', $v['auth'])->select();
            foreach ($node as $v2) {
                $title[] = $v2['title'];
            }
            $v['auth'] = implode(',', $title);
        }

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 添加角色：getNodeList分支供vben取节点树，保存前校验授权范围
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        // 角色名必填：空名角色无业务意义且列表无法辨识（旧代码缺校验，此处补齐）
        if (trim((string)($post['name'] ?? '')) === '') {
            add_log('添加角色失败，原因：角色名不能为空');
            $this->fail('角色名不能为空');
        }

        // 授权范围约束（RBAC最小授权）：非超管只能授予自身权限范围内的节点，
        // 否则"角色添加"持有者可造全权角色，配合用户编辑完成自我提权
        $nodeIds = !empty($post['node']) && is_array($post['node']) ? array_map('intval', $post['node']) : [];
        if (!RoleIntegrityService::withinOwnAuth($nodeIds)) {
            add_log('添加角色失败，原因：授权节点超出自身权限范围');
            $this->fail('授权节点不能超出您的权限范围');
        }

        $data = [
            'name' => $post['name'],
            'auth' => implode(',', $nodeIds),
            'status' => $post['status'],
        ];
        $res = $this->model->save($data);
        if ($res) {
            add_log('添加角色成功，角色名：' . $data['name']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加角色失败，角色名：' . $data['name']);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑角色：GET返回原始记录（表单回显，含防提权校验），POST保存（成功后清该角色菜单缓存）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（vben表单用），渲染前与保存分支同层级约束
            $row = $this->model->find(input('id'));
            if (!$row) {
                $this->fail('获取失败');
            }
            // 渲染前与保存分支同层级约束：非超管不可查看超管角色与自己所属角色的授权节点集（防越权读权限配置）
            if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && ($row['id'] == AdminConstant::SUPER_ADMIN_ID || $row['id'] == request()->userInfo['role'])) {
                $this->fail('没有权限操作该角色');
            }
            $this->ok(['row' => $row->toArray()]);
        }

        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        // 角色名必填：空名角色无业务意义且列表无法辨识（旧代码缺校验，此处补齐）
        if (trim((string)($post['name'] ?? '')) === '') {
            add_log('修改角色失败，原因：角色名不能为空');
            $this->fail('角色名不能为空');
        }

        // 层级约束：非超级管理员不能修改超管角色或自己所属角色（防自我提权）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && ($post['id'] == AdminConstant::SUPER_ADMIN_ID || $post['id'] == request()->userInfo['role'])) {
            add_log('修改角色失败，原因：没有权限修改该角色');
            $this->fail('没有权限修改该角色');
        }

        // 授权范围约束（与添加分支同规则）：非超管只能授予自身权限范围内的节点
        $nodeIds = !empty($post['node']) && is_array($post['node']) ? array_map('intval', $post['node']) : [];
        if (!RoleIntegrityService::withinOwnAuth($nodeIds)) {
            add_log('修改角色失败，原因：授权节点超出自身权限范围');
            $this->fail('授权节点不能超出您的权限范围');
        }

        $data = [
            'name' => $post['name'],
            'auth' => implode(',', $nodeIds),
            'status' => $post['status'],
        ];
        $res = $this->saveExisting('id', $post['id'], $data, true);
        if ($res) {
            cache('zz_systemInit_' . $post['id'], null);
            add_log('修改角色成功，角色名：' . $data['name']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改角色失败，角色名：' . $data['name']);
            $this->fail('修改失败');
        }
    }

    /**
     * 状态切换：非超管不能禁用超管角色
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        // 层级约束：非超级管理员不能禁用超管角色
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && $param['id'] == AdminConstant::SUPER_ADMIN_ID) {
            $this->fail('没有权限禁用该角色');
        }
        $name = $this->model->getFieldData('name', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']], true);
        if ($res) {
            add_log('修改角色状态成功，角色名：' . $name);
            $this->ok('', '修改成功');
        } else {
            add_log('修改角色状态失败，角色名：' . $name);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：超管角色不可删除，有用户引用时整批拒绝，成功后清理菜单缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $post = input('post.');
        $ids = $post['id'] ?? [];
        $ids = is_array($ids) ? $ids : [$ids];
        try {
            $names = RoleIntegrityService::deleteRoles($ids);
        } catch (DomainException $e) {
            $error = $e->getMessage();
        }
        if (isset($error)) {
            add_log('删除角色失败，原因：' . $error);
            $this->fail($error);
        }
        foreach ($ids as $id) {
            cache('zz_systemInit_' . $id, null);
        }
        add_log('删除角色成功，角色名：' . implode(',', $names));
        $this->ok('', '删除成功');
    }

    /**
     * 获取节点数据（add/edit的type=getNodeList分支调用，vben前端靠它取节点树）
     * TODO 编辑页节点树当前展示全量节点，非超管勾选超出自身权限的节点会在保存时被后端拦截（授权范围校验），
     *      功能安全但交互不友好；后续可在getAuthorizeNodeListByAdminId按操作者自身权限剪枝展示
     */
    protected function getNodeList()
    {
        $authId = input('auth_id', []);
        $role = input('role', 0);
        if (!is_array($authId)) {
            $authId = explode(',', $authId);
        }
        $nodeList = RoleService::getAuthorizeNodeListByAdminId($authId, $role);
        $this->ok($nodeList);
    }
}
