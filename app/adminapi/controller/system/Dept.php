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
 * 部门管理（vben端）
 *
 * @ControllerAnnotation(title="部门管理")
 */
class Dept extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemDept();
    }

    /**
     * 部门列表：树形结构全量输出（分页会截断层级关系），搜索时按原顺序平铺展示
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['name'])) {
            $where[] = ['name', 'like', '%' . $param['search']['name'] . '%'];
        }

        if (isset($param['search']['status']) && $param['search']['status'] != '') {
            $where[] = ['status', '=', $param['search']['status']];
        }

        // 部门为树形结构，分页会截断层级关系，数量有限故全量输出（同菜单管理的处理方式）
        if ($where) {
            // 搜索时树序会把未命中的中间层剪掉导致层级断裂，改为按原顺序平铺展示
            $rows = $this->model->field('id,pid,name,auth,sort,status,remarks,create_time,update_time')->where($where)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        } else {
            $rows = $this->model->getTreeDeptList();
        }
        // create_time 经模型自动时间戳已格式化为 Y-m-d H:i:s，直接输出即可（同角色管理列表）
        $this->ok(ApiResponse::page($rows, count($rows)));
    }

    /**
     * 添加部门：getNodeList分支供vben取节点树，保存数据组装与校验见buildSaveData
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        $data = $this->buildSaveData($post, 0);
        $res = $this->model->save($data);
        if ($res) {
            add_log('添加部门成功，部门名：' . $data['name']);
            $this->ok('', '添加成功');
        } else {
            add_log('添加部门失败，部门名：' . $data['name']);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑部门：GET返回原始记录（表单回显，含防提权校验），POST保存（成功后清部门维度菜单缓存）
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
            // 渲染前与保存分支同防提权约束：非超管不可查看自己所属部门的授权节点集（等于自我扩权的图纸）
            if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval(input('id')) == intval(request()->userInfo['dept'])) {
                $this->fail('没有权限操作该部门');
            }
            $this->ok(['row' => $row->toArray()]);
        }

        $post = input('post.');

        if (!empty($post['type']) && $post['type'] == 'getNodeList') {
            $this->getNodeList();
        }

        // 防提权约束（与角色管理"不能修改自己所属角色"对称）：非超管修改自己所属部门的权限节点等于自我提权
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval($post['id']) == intval(request()->userInfo['dept'])) {
            add_log('修改部门失败，原因：没有权限修改该部门');
            $this->fail('没有权限修改该部门');
        }

        $data = $this->buildSaveData($post, intval($post['id']));
        $res = $this->saveExisting('id', $post['id'], $data, true);
        if ($res) {
            // 部门权限变更影响挂靠管理员与其下岗位用户的菜单（岗位权限=部门权限-排除项），清缓存即时生效
            $this->clearDeptInitCache(intval($post['id']));
            add_log('修改部门成功，部门名：' . $data['name']);
            $this->ok('', '修改成功');
        } else {
            add_log('修改部门失败，部门名：' . $data['name']);
            $this->fail('修改失败');
        }
    }

    /**
     * 状态切换：非超管不能禁用自己所属部门（禁用后按RoleService规则本人及同部门全员立即失去全部权限），
     * 成功后清部门维度菜单缓存
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        // 防提权约束：与同文件edit/del的"自己所属部门"约束对称（旧后台status分支漏了该校验，此处补齐）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && intval($param['id']) == intval(request()->userInfo['dept'])) {
            add_log('修改部门状态失败，原因：没有权限修改该部门');
            $this->fail('没有权限修改该部门');
        }
        $name = $this->model->getFieldData('name', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']], true);
        if ($res) {
            // 禁用/开启部门影响挂靠管理员与其下岗位用户的权限，清菜单缓存即时生效
            $this->clearDeptInitCache(intval($param['id']));
            add_log('修改部门状态成功，部门名：' . $name);
            $this->ok('', '修改成功');
        } else {
            add_log('修改部门状态失败，部门名：' . $name);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：防提权约束+子部门/岗位/管理员三类删除保护，删除后清部门维度菜单缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $post = input('post.');
        $name = $this->model->getFieldData('name', $post['id']);

        // 防提权约束：非超管不能删除自己所属部门（删除后无法再以部门权限约束自己，且可借新建同名部门重赋权限）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && in_array(intval(request()->userInfo['dept']), array_map('intval', (array)$post['id']))) {
            $this->fail('没有权限删除该部门');
        }

        // 删除保护：存在子部门的部门删除后子部门变孤儿，必须先处理子部门
        $son = $this->model->field('id')->where('pid', 'in', $post['id'])->find();
        if ($son) {
            $this->fail('该部门下存在子部门，请先处理子部门');
        }

        // 删除保护：部门下还有岗位时删除会使岗位失去挂靠主体，必须先处理岗位
        $hasPost = SystemPost::field('id')->where('dept_id', 'in', $post['id'])->find();
        if ($hasPost) {
            $this->fail('该部门下存在岗位，请先处理岗位');
        }

        // 删除保护：仍挂有管理员的部门删除后管理员失去权限归属，必须先转移管理员
        $admin = SystemUser::field('id')->where('dept', 'in', $post['id'])->find();
        if ($admin) {
            $this->fail('该部门下存在管理员，请先转移管理员');
        }

        $res = $this->model->cache(true)->where('id', 'in', $post['id'])->delete();
        if ($res) {
            foreach ((array)$post['id'] as $v) {
                $this->clearDeptInitCache(intval($v));
            }
            add_log('删除部门成功，部门名：' . $name);
            $this->ok('', '删除成功');
        } else {
            add_log('删除部门失败，部门名：' . $name);
            $this->fail('删除失败');
        }
    }

    /**
     * 获取节点数据（add/edit的type=getNodeList分支调用，vben前端靠它取节点树）：
     * 节点树数据与角色共用同一份（checked 均为 false，选中回显由前端完成），role=0 时不读写角色侧缓存
     */
    protected function getNodeList()
    {
        $authId = input('auth_id', []);
        if (!is_array($authId)) {
            $authId = explode(',', $authId);
        }
        $nodeList = RoleService::getAuthorizeNodeListByAdminId($authId, 0);
        $this->ok($nodeList);
    }

    /**
     * 组装部门保存数据（添加/编辑共用），含名称、上级与权限节点等校验
     * @param array $post 请求参数
     * @param int $id 编辑时的部门ID（添加传0）
     * @return array
     */
    protected function buildSaveData($post, $id = 0)
    {
        if (empty($post['name'])) {
            $this->fail('部门名称不能为空');
        }

        $pid = intval($post['pid'] ?? 0);
        if ($pid) {
            // 上级部门不能是自己或自己的子孙部门，否则树形成环（编辑页下拉已剪掉该分支，此处兜底直连请求）
            if ($id && in_array($pid, $this->model->getSonIds($id))) {
                $this->fail('上级部门不能选择自己或下级部门');
            }
            // 上级部门必须真实存在，防止产生孤儿部门
            if (!$this->model->field('id')->where('id', $pid)->find()) {
                $this->fail('上级部门不存在');
            }
        }

        // 授权范围约束（RBAC最小授权）：非超管只能授予自身权限范围内的节点，
        // 否则"部门添加/编辑"持有者可造全权部门，挂靠账号即获得超范围权限
        $nodeIds = !empty($post['node']) && is_array($post['node']) ? array_map('intval', $post['node']) : [];
        if (!RoleIntegrityService::withinOwnAuth($nodeIds)) {
            add_log('保存部门失败，原因：授权节点超出自身权限范围');
            $this->fail('授权节点不能超出您的权限范围');
        }

        return [
            'pid' => $pid,
            'name' => $post['name'],
            'auth' => implode(',', $nodeIds),
            'sort' => intval($post['sort'] ?? 0),
            'status' => intval($post['status'] ?? 1),
            'remarks' => $post['remarks'] ?? '',
        ];
    }

    /**
     * 清部门维度的菜单初始化缓存（部门自身key + 其下全部岗位的组合key）
     * 部门基权变更会影响挂靠岗位用户（岗位权限=部门权限-排除项），需一并失效
     * @param int $deptId 部门ID
     * @return void
     */
    protected function clearDeptInitCache($deptId)
    {
        cache('zz_systemInit_d' . intval($deptId), null);
        $posts = SystemPost::field('id')->where('dept_id', $deptId)->select();
        foreach ($posts as $v) {
            cache('zz_systemInit_d' . intval($deptId) . 'p' . $v['id'], null);
        }
    }
}
