<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemDept;
use app\common\model\SystemPost;
use app\common\model\SystemUser;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;
use app\common\service\RoleService;
use app\adminapi\service\RoleIntegrityService;

/**
 * 岗位管理（vben端）
 *
 * @ControllerAnnotation(title="岗位管理")
 */
class Post extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemPost();
    }

    /**
     * 岗位列表：全量输出便于按部门分组查看，附带部门名展示
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['name'])) {
            $where[] = ['name', 'like', '%' . $param['search']['name'] . '%'];
        }

        // 部门过滤：搜索表单选择，或部门管理"岗位"快捷入口带入的初始条件
        if (!empty($param['search']['dept_id'])) {
            $where[] = ['dept_id', '=', $param['search']['dept_id']];
        }

        if (isset($param['search']['status']) && $param['search']['status'] != '') {
            $where[] = ['status', '=', $param['search']['status']];
        }

        // 岗位挂部门且数量有限，全量输出便于按部门分组查看（同部门管理的处理方式）
        $rows = $this->model->field('id,dept_id,name,auth,sort,status,remarks,create_time,update_time')->where($where)->order('dept_id', 'asc')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        $deptNames = [];
        foreach ($rows as &$v) {
            // 部门名映射缓存，避免循环内重复查询
            if (!isset($deptNames[$v['dept_id']])) {
                $deptNames[$v['dept_id']] = SystemDept::where('id', $v['dept_id'])->value('name') ?: '未知部门';
            }
            $v['dept_name'] = $deptNames[$v['dept_id']];
        }

        $this->ok(ApiResponse::page($rows, count($rows)));
    }

    /**
     * 添加岗位：getNodeList分支供vben取节点树（按所选部门授权过滤），保存数据组装与校验见buildSaveData
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        $data = $this->buildSaveData($post);
        $res = $this->model->save($data);
        if ($res) {
            add_log('添加岗位成功，岗位名：' . $data['name']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加岗位失败，岗位名：' . $data['name']);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑岗位：GET返回原始记录（表单回显，含防提权校验），POST保存（成功后清部门+岗位组合菜单缓存）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（vben表单用），渲染前与保存分支同防提权约束
            $row = $this->model->find(input('id'));
            if (!$row) {
                $this->fail('获取失败');
            }
            // 渲染前与保存分支同防提权约束：非超管不可查看自己所属岗位的分配节点集
            if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval(input('id')) == intval(request()->userInfo['post'])) {
                $this->fail('没有权限操作该岗位');
            }
            $this->ok(['row' => $row->toArray()]);
        }

        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        // 防提权约束：非超管不能编辑自己所属岗位（改自己岗位的分配节点等于给自己扩权）
        // TODO 新建岗位再通过管理员编辑挂到自己属现有体系风险面（与角色管理一致），如需收紧需在Admin::edit禁改自己的岗位
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval($post['id']) == intval(request()->userInfo['post'])) {
            add_log('修改岗位失败，原因：没有权限修改该岗位');
            $this->fail('没有权限修改该岗位');
        }

        $data = $this->buildSaveData($post);
        // 旧部门id先取：岗位换部门后旧"部门+岗位"组合菜单缓存必须一并清理（变更前查才查得到）
        $oldDeptId = intval($this->model->where('id', $post['id'])->value('dept_id'));
        $res = $this->saveExisting('id', $post['id'], $data, true);
        if ($res) {
            // 岗位分配节点变更影响挂靠管理员的菜单，清新旧两把部门+岗位组合缓存即时生效
            if ($oldDeptId && $oldDeptId != intval($data['dept_id'])) {
                cache('zz_systemInit_d' . $oldDeptId . 'p' . intval($post['id']), null);
            }
            cache('zz_systemInit_d' . intval($data['dept_id']) . 'p' . intval($post['id']), null);
            add_log('修改岗位成功，岗位名：' . $data['name']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改岗位失败，岗位名：' . $data['name']);
            $this->fail('修改失败');
        }
    }

    /**
     * 状态切换：非超管不能禁用自己所属岗位，成功后清部门+岗位组合菜单缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        // 防提权约束：非超管不能禁用自己所属岗位（禁用后自己恢复部门全量权限，同样是扩权）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval($param['id']) == intval(request()->userInfo['post'])) {
            $this->fail('没有权限修改该岗位');
        }
        $row = $this->model->field('dept_id')->where('id', $param['id'])->find();
        $name = $this->model->getFieldData('name', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']], true);
        if ($res) {
            // 禁用岗位后挂靠管理员退化为部门全量权限，清菜单缓存即时生效
            cache('zz_systemInit_d' . intval($row['dept_id']) . 'p' . intval($param['id']), null);
            add_log('修改岗位状态成功，岗位名：' . $name);
            $this->ok('', '修改成功');
        } else {
            add_log('修改岗位状态失败，岗位名：' . $name);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：非超管不能删除自己所属岗位，仍有管理员挂靠时拒绝删除，删除后清部门+岗位组合菜单缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $post = input('post.');
        $name = $this->model->getFieldData('name', $post['id']);

        // 防提权约束：非超管不能删除自己所属岗位（删除后自己退化为部门全量权限）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && in_array(intval(request()->userInfo['post']), array_map('intval', (array)$post['id']))) {
            $this->fail('没有权限删除该岗位');
        }

        // 删除保护：仍挂有管理员的岗位删除后管理员权限语义变化，必须先转移管理员
        $admin = SystemUser::field('id')->where('post', 'in', $post['id'])->find();
        if ($admin) {
            $this->fail('该岗位下存在管理员，请先转移管理员');
        }

        // 记录部门id用于清缓存（删除后查不到）：以岗位id为键取部门id，与批量id逐个对位（自然索引在id非升序时错位）
        $deptIds = $this->model->where('id', 'in', $post['id'])->column('dept_id', 'id');
        $res = $this->model->cache(true)->where('id', 'in', $post['id'])->delete();
        if ($res) {
            foreach ((array)$post['id'] as $v) {
                cache('zz_systemInit_d' . intval($deptIds[$v] ?? 0) . 'p' . intval($v), null);
            }
            add_log('删除岗位成功，岗位名：' . $name);
            $this->ok('', '删除成功');
        } else {
            add_log('删除岗位失败，岗位名：' . $name);
            $this->fail('删除失败');
        }
    }

    /**
     * 获取节点数据（add/edit的type=getNodeList分支调用，vben前端靠它取节点树）：
     * 岗位分配节点是部门权限的子集，只展示表单当前所选部门已授权的节点
     */
    protected function getNodeList()
    {
        $authId = input('auth_id', []);
        if (!is_array($authId)) {
            $authId = explode(',', $authId);
        }
        // 岗位分配节点是部门权限的子集：只展示表单当前所选部门已授权的节点
        $deptId = intval(input('dept_id', 0));
        if (!$deptId) {
            $this->ok([]);
        }
        $dept = SystemDept::field('auth')->where('id', $deptId)->find();
        if (!$dept) {
            $this->ok([]);
        }
        $deptAuthIds = array_filter(explode(',', (string)$dept['auth']));
        // 节点树数据与角色/部门共用同一份（checked 均为 false，选中回显由前端完成），role=0 不读写角色侧缓存
        $nodeList = RoleService::getAuthorizeNodeListByAdminId($authId, 0);
        $this->ok($this->filterTreeByAuth($nodeList, $deptAuthIds));
    }

    /**
     * 按部门授权节点集过滤节点树
     * 保留规则：方法节点须在部门授权内；控制器节点自身在授权内、或其下仍有保留的方法节点时保留（保住树形容器）
     * @param array $tree 节点树（getAuthorizeNodeListByAdminId 结构）
     * @param array $authIds 部门授权的节点ID集
     * @return array
     */
    protected function filterTreeByAuth($tree, $authIds)
    {
        $result = [];
        foreach ($tree as $node) {
            $children = !empty($node['children']) ? $this->filterTreeByAuth($node['children'], $authIds) : [];
            if (in_array($node['id'], $authIds) || !empty($children)) {
                if (!empty($children)) {
                    $node['children'] = $children;
                } else {
                    unset($node['children']);
                }
                $result[] = $node;
            }
        }
        return $result;
    }

    /**
     * 组装岗位保存数据（添加/编辑共用），含部门与名称校验
     * @param array $post 请求参数
     * @return array
     */
    protected function buildSaveData($post)
    {
        if (empty($post['name'])) {
            $this->fail('岗位名称不能为空');
        }

        $deptId = intval($post['dept_id'] ?? 0);
        // 岗位必须挂在真实存在的部门下（部门权限是岗位权限的基数）
        if (!$deptId || !SystemDept::field('id')->where('id', $deptId)->find()) {
            $this->fail('请选择所属部门');
        }

        // 授权范围约束（RBAC最小授权）：非超管只能分配自身权限范围内的节点
        $nodeIds = !empty($post['node']) && is_array($post['node']) ? array_map('intval', $post['node']) : [];
        if (!RoleIntegrityService::withinOwnAuth($nodeIds)) {
            add_log('保存岗位失败，原因：授权节点超出自身权限范围');
            $this->fail('授权节点不能超出您的权限范围');
        }

        return [
            'dept_id' => $deptId,
            'name' => $post['name'],
            'auth' => implode(',', $nodeIds),
            'sort' => intval($post['sort'] ?? 0),
            'status' => intval($post['status'] ?? 1),
            'remarks' => $post['remarks'] ?? '',
        ];
    }
}
