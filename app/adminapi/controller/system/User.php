<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemDept;
use app\common\model\SystemPost;
use app\common\model\SystemRole;
use app\common\model\SystemUser;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\adminapi\service\RoleIntegrityService;
use DomainException;
use app\common\constants\AdminConstant;
use app\common\service\RoleService;
use app\common\service\RsaService;
use app\common\service\TokenService;
use app\common\service\UploadService;

/**
 * 用户管理（vben端）
 * 响应改用vben分页与API格式；编辑回显走GET edit返回原始记录（列表展示的是名称不是id）
 *
 * @ControllerAnnotation(title="用户管理")
 */
class User extends CommonController
{
    /** 默认头像（通用相对路径，上传组件未设置时兜底） */
    public string $headImg = '/static/admin/images/head.jpg';

    public function __construct()
    {
        $this->model = new SystemUser();
    }

    /**
     * 用户列表（密码哈希等敏感字段不进列表；role/dept/post输出为名称供展示，
     * 编辑回显走GET edit取原始记录）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['username'])) {
            $where[] = ['username', 'like', '%' . $param['search']['username'] . '%'];
        }

        if (!empty($param['search']['time'])) {
            $time = explode(' - ', $param['search']['time']);
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }

        if (!empty($param['search']['phone'])) {
            $where[] = ['phone', 'like', '%' . $param['search']['phone'] . '%'];
        }

        if (!empty($param['search']['email'])) {
            $where[] = ['email', 'like', '%' . $param['search']['email'] . '%'];
        }

        // isset判断支持搜索role=0（未分配角色的部门权限管理员）
        if (isset($param['search']['role']) && $param['search']['role'] != '') {
            $where[] = ['role', '=', $param['search']['role']];
        }

        if (isset($param['search']['dept']) && $param['search']['dept'] != '') {
            $where[] = ['dept', '=', $param['search']['dept']];
        }

        // 密码哈希等敏感字段不进列表：列表节点持有者原样拿到全部账号（含超管）的哈希可离线爆破
        $data = $this->model->buildTableParames($param, $where, '', [], [['withoutField', 'password']]);
        $roleNames = [];
        foreach ($data['data'] as &$v) {
            // 权限来源二选一展示：有角色显示角色名，无角色显示部门名（均缓存查询避免重复查询）
            if (!empty($v['role'])) {
                if (!isset($roleNames[$v['role']])) {
                    $roleNames[$v['role']] = SystemRole::where('id', $v['role'])->value('name') ?: '未知角色';
                }
                $v['role'] = $roleNames[$v['role']];
                $v['dept'] = '';
                $v['post'] = '';
            } else {
                // 部门/岗位/数据权限列已随表单一起下线，仅保留角色展示口径
                $v['role'] = '';
            }
            $v['login_time'] = !empty($v['login_time']) ? date('Y-m-d H:i:s', $v['login_time']) : '';
            $v['head_img'] = zz_file_url($v['head_img']);// 拼接完整访问地址
        }
        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 添加管理员：用户名/手机号/邮箱唯一性、层级约束、角色与部门二选一（含授权范围校验）
     * 新增只走角色授权：部门/岗位/数据权限/上级不接收前端值，由服务端按既有策略兜底
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $param = input('post.');

        $user = $this->model->field('id')->where('username', $param['username'])->find();
        if ($user) {
            add_log('添加管理员失败，原因：用户名已存在');
            $this->fail('用户名已存在');
        }

        $phone = $this->model->field('id')->where('phone', $param['phone'])->find();
        if ($param['phone'] && $phone) {
            add_log('添加管理员失败，原因：手机号已存在');
            $this->fail('手机号已存在');
        }

        $email = $this->model->field('id')->where('email', $param['email'])->find();
        if ($param['email'] && $email) {
            add_log('添加管理员失败，原因：邮箱已存在');
            $this->fail('邮箱已存在');
        }

        if (!is_string($param['password'] ?? null) || $param['password'] === '') {
            $this->fail('密码不能为空');
        }
        if ($param['password'] !== ($param['repassword'] ?? '')) {
            add_log('添加管理员失败，原因：两次输入的密码不一致');
            $this->fail('两次输入的密码不一致');
        }

        // 层级约束：非超级管理员不能创建超级管理员账号（防授权角色提权）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && $param['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            add_log('添加管理员失败，原因：没有权限添加超级管理员');
            $this->fail('没有权限添加超级管理员');
        }

        // 新增只走角色授权：部门/岗位/数据权限/上级由服务端按既有策略兜底，不接收前端值
        $role = intval($param['role'] ?? 0);
        if (!$role) {
            add_log('添加管理员失败，原因：未选择角色');
            $this->fail('请选择角色');
        }

        $data = [
            'head_img' => zz_safe_file_path($param['head_img'] ?? '') ?: $this->headImg,
            'username' => $param['username'],
            'pid' => $this->buildPid($param),
            'phone' => $param['phone'],
            'email' => $param['email'],
            'password' => password_hash($param['password'], PASSWORD_BCRYPT),
            'status' => $param['status'],
            'login_time' => 0,
            'role' => $role,
            'dept' => 0,
            'post' => 0,
            'data_scope' => 2,
            'remarks' => $param['remarks'],
        ];
        try {
            $res = RoleIntegrityService::saveUser($role, fn() => $this->model->save($data));
        } catch (DomainException $e) {
            $error = $e->getMessage();
        }
        if (isset($error)) {
            $this->fail($error);
        }
        if ($res) {
            // 保存成功后头像标记为已使用，避免被定时任务当未使用文件清理
            UploadService::markUsed($data['head_img']);
            // 日志记录权限来源：角色模式记角色名，部门模式记部门名
            $authSource = '角色：' . SystemRole::where('id', $role)->value('name');
            add_log('添加管理员成功，用户名：' . $param['username'] . '，' . $authSource);
            $this->ok('', '添加成功');
        } else {
            add_log('添加管理员失败，用户名：' . $param['username']);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑管理员：GET返回原始记录（表单回显，层级/归属校验与保存分支同规则），
     * POST保存（重置密码即吊销目标账号全部旧会话）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 表单渲染与保存同规则的层级/归属校验：只拦POST不拦GET时，超管资料（联系方式/备注/数据权限）可被越权查看
            $admin = $this->model->withoutField('password,create_time,login_time')->where('id', input('id'))->find();
            if (!$admin) {
                $this->fail('没有找到该用户');
            }
            $this->assertUserEditable(intval(input('id')));
            $this->ok([
                'admin' => $admin->toArray(),
                'pid_self' => intval(request()->userInfo['id']),
                'is_super' => request()->userInfo['role'] == AdminConstant::SUPER_ADMIN_ROLE,
            ]);
        }

        $param = input('post.');

        // 判断账号是否存在
        $username = $this->model->where([['id', '<>', $param['id']], ['username', '=', $param['username']]])->find();
        if ($username) {
            add_log('修改管理员失败，原因：账号已存在');
            $this->fail('账号已存在');
        }

        $user_info = $this->model->field('status,head_img,role')->where('id', $param['id'])->find();
        if (!$user_info) {
            $this->fail('没有找到该用户');
        }
        // 判断账号是否被禁用
        if ($user_info['status'] == 0) {
            add_log('修改管理员失败，原因：账号已禁用');
            $this->fail('账号已禁用');
        }

        // 层级+归属约束（与表单渲染分支共用，见assertUserEditable）
        $this->assertUserEditable(intval($param['id']));
        // 防提权补充：非超管不能把账号改为超级管理员（assertUserEditable只拦目标是存量超管的场景）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && $param['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            add_log('修改管理员失败，原因：没有权限修改超级管理员账号');
            $this->fail('没有权限修改超级管理员账号');
        }

        // 判断输入的密码是否一致（编辑不重置密码时前端不提交这两个键，用??兜底避免未定义键告警中断）
        if (($param['password'] ?? '') != ($param['repassword'] ?? '')) {
            add_log('修改管理员失败，原因：两次输入的密码不一致');
            $this->fail('两次输入的密码不一致');
        }

        // 编辑保留账号既有的授权来源与归属字段：只改角色会覆盖部门授权，只清角色会清空全部权限，
        // 故未提交角色（部门/岗位/data_scope账号）时沿用原值，避免前端省字段造成权限被清除或扩大
        $authData = $this->buildAuthData($param, intval($param['id']));

        $data = [
            'head_img' => zz_safe_file_path($param['head_img'] ?? '') ?: $this->headImg,
            'username' => $param['username'],
            'pid' => $this->buildPid($param, intval($param['id'])),
            'phone' => $param['phone'],
            'email' => $param['email'],
            'status' => $param['status'],
            'role' => $authData['role'],
            'dept' => $authData['dept'],
            'post' => $authData['post'],
            'data_scope' => $authData['data_scope'],
            'remarks' => $param['remarks']
        ];
        if (!empty($param['password'])) {
            $data['password'] = password_hash($param['password'], PASSWORD_BCRYPT);
        }
        $head_img = $user_info->head_img;
        try {
            $res = RoleIntegrityService::saveUser($authData['role'], fn() => $this->saveExisting('id', $param['id'], $data, true));
        } catch (DomainException $e) {
            $error = $e->getMessage();
        }
        if (isset($error)) {
            $this->fail($error);
        }
        if (!$res) {
            add_log('修改管理员失败，用户名：' . $param['username']);
            $this->fail('修改失败');
        } else {
            // 保存成功后头像标记为已使用，避免被定时任务当未使用文件清理（旧头像已在下方删除）
            UploadService::markUsed($data['head_img']);
            if ($data['head_img'] != $head_img) {
                if ($head_img != $this->headImg) {
                    UploadService::del($head_img);
                }
            }
            // 重置了密码即吊销目标账号全部旧会话：token不含密码信息，不吊销则旧token在周期内仍可登录
            if (!empty($data['password'])) {
                TokenService::revoke(['id' => $param['id']]);
            }
            add_log('修改管理员成功，用户名：' . $param['username']);
            $this->ok('', '修改成功');
        }
    }

    /**
     * 状态切换：默认管理员不可禁用，层级与归属约束防越权禁用
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $username = $this->model->where('id', $param['id'])->value('username');
        if ($param['id'] == AdminConstant::SUPER_ADMIN_ID) {
            add_log('修改管理员状态失败，用户名：' . $username . '，原因：默认管理员不能被禁用');
            $this->fail('默认管理员不能被禁用');
        }
        // 层级约束：非超级管理员不能禁用超级管理员账号
        $targetRole = $this->model->where('id', $param['id'])->value('role');
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && $targetRole == AdminConstant::SUPER_ADMIN_ROLE) {
            add_log('修改管理员状态失败，用户名：' . $username . '，原因：没有权限禁用超级管理员');
            $this->fail('没有权限禁用超级管理员');
        }
        // 归属约束：非超管仅可操作自己与子账号，防同级横向禁用
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && !in_array(intval($param['id']), $this->model->getUserSon(request()->userInfo['id']))) {
            add_log('修改管理员状态失败，原因：目标账号不属于当前用户管理范围');
            $this->fail('没有权限操作该账号');
        }
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']], true);
        if (!$res) {
            add_log('修改管理员状态失败，用户名：' . $username);
            $this->fail('修改失败');
        } else {
            add_log('修改管理员状态成功，用户名：' . $username);
            $this->ok('', '修改成功');
        }
    }

    /**
     * 删除：默认管理员不可删，层级与归属约束（id支持批量）防越权删除
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $username = $this->model->getFieldData('username', $param['id']);

        if ($param['id'] == AdminConstant::SUPER_ADMIN_ID || (is_array($param['id']) && in_array(AdminConstant::SUPER_ADMIN_ID, $param['id']))) {
            add_log('删除管理员失败，用户名：' . $username . '，原因：默认管理员不能被删除');
            $this->fail('默认管理员不能被删除');
        }

        // 层级约束：非超级管理员不能删除超级管理员账号
        $targetRole = $this->model->where('id', 'in', $param['id'])->column('role');
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && in_array(AdminConstant::SUPER_ADMIN_ROLE, $targetRole)) {
            add_log('删除管理员失败，用户名：' . $username . '，原因：没有权限删除超级管理员');
            $this->fail('没有权限删除超级管理员');
        }

        // 归属约束：非超管仅可删除自己与子账号，防同级横向删除（id支持批量，逐个校验）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
            $allowedIds = $this->model->getUserSon(request()->userInfo['id']);
            foreach ((array)$param['id'] as $delId) {
                if (!in_array(intval($delId), $allowedIds)) {
                    add_log('删除管理员失败，原因：目标账号不属于当前用户管理范围');
                    $this->fail('没有权限操作该账号');
                }
            }
        }

        $res = $this->model->cache(true)->where('id', 'in', $param['id'])->delete();
        if (!$res) {
            add_log('删除管理员失败，用户名：' . $username . '，原因：默认管理员不能被删除');
            $this->fail('删除失败');
        } else {
            add_log('删除管理员成功，用户名：' . $username);
            $this->ok('', '删除成功');
        }
    }

    /**
     * 基本资料修改（登录用户本人）：头像/手机号/邮箱，旧头像同步删除
     */
    /** @NodeAnotation(title="基本资料") */
    public function info()
    {
        $param = input('post.');
        $row = $this->model->field('id,username,head_img')->find(request()->userInfo['id']);
        if (!$row) {
            $this->fail('没有找到该用户');
        }
        $data = [
            'head_img' => zz_safe_file_path($param['head_img'] ?? '') ?: $this->headImg,
            'phone' => $param['phone'],
            'email' => $param['email']
        ];
        $head_img = $row->head_img;
        $res = $this->saveExisting('id', request()->userInfo['id'], $data, true);
        if (!$res) {
            add_log('修改个人信息失败，用户名：' . $row->username);
            $this->fail('修改失败');
        } else {
            // 保存成功后头像标记为已使用，避免被定时任务当未使用文件清理（旧头像已在下方删除）
            UploadService::markUsed($data['head_img']);
            if ($data['head_img'] != $head_img) {
                if ($head_img != $this->headImg) {
                    UploadService::del($head_img);
                }
            }
            add_log('修改个人信息成功，用户名：' . $row->username);
            $this->ok('', '修改成功');
        }
    }

    /**
     * 修改密码（登录用户本人）：三个密码字段RSA密文提交（与登录同策略，仅收密文fail closed），
     * 校验旧密码防会话借用，改密即吊销本账号全部旧会话
     */
    /** @NodeAnotation(title="修改密码") */
    public function password()
    {
        $param = input('post.');
        $username = $this->model->where('id', request()->userInfo['id'])->value('username');
        // 前端RSA加密提交：解密还原明文，密文非法/过期统一走同一失败分支
        $param['old_password'] = is_string($param['old_password'] ?? null) ? RsaService::decrypt($param['old_password']) : null;
        $param['password'] = is_string($param['password'] ?? null) ? RsaService::decrypt($param['password']) : null;
        $param['password_again'] = is_string($param['password_again'] ?? null) ? RsaService::decrypt($param['password_again']) : null;
        if ($param['old_password'] === null || $param['password'] === null || $param['password_again'] === null) {
            add_log('修改密码失败，用户名：' . $username . '，原因：数据解密失败');
            $this->fail('数据校验失败，请刷新页面后重试');
        }
        $data = [];
        // 校验旧密码：不验旧密码时，会话被短暂借用（如XSS窃取token）即可直接改密永久接管账号
        $oldPassword = $this->model->where('id', request()->userInfo['id'])->value('password');
        if (!password_verify($param['old_password'], (string)$oldPassword)) {
            add_log('修改密码失败，用户名：' . $username . '，原因：旧密码错误');
            $this->fail('旧密码错误');
        }
        if ($param['password'] != $param['password_again']) {
            add_log('修改密码失败，用户名：' . $username . '，原因：两次输入的密码不一致');
            $this->fail('两次输入的密码不一致');
        }
        if ($param['password']) {
            $data['password'] = password_hash($param['password'], PASSWORD_BCRYPT);
        } else {
            add_log('修改密码失败，用户名：' . $username . '，原因：密码不能为空');
            $this->fail('密码不能为空');
        }

        $res = $this->saveExisting('id', request()->userInfo['id'], $data, true);
        if (!$res) {
            add_log('修改密码失败，用户名：' . $username);
            $this->fail('修改失败');
        } else {
            // 改密即吊销本账号全部旧会话（含其他端被窃取的token副本），前端收到成功后引导重新登录
            TokenService::revoke(['id' => request()->userInfo['id']]);
            TokenService::clearCookie();
            add_log('修改密码成功，用户名：' . $username);
            $this->ok('', '修改成功');
        }
    }

    /**
     * 组装权限来源数据（角色/部门二选一，添加/编辑共用）：
     * 选了角色则忽略部门与岗位（置0保证数据上互斥），未选角色必须指定存在且启用的部门；
     * 岗位可选，但必须属于所选部门且启用；数据权限限定1/2/3，默认2当前组员
     * 编辑时未提交的角色/部门/岗位/数据权限沿用目标账号原值：前端表单只暴露角色，
     * 若强制走"二选一"分支会把部门授权账号清空（权限被清除），或把角色账号改成部门模式（权限被扩大）
     * @param array $param 请求参数（含role/dept/post/data_scope）
     * @param int $editId 编辑时的账号ID（沿用原值用，0表示新增）
     * @return array ['role'=>int, 'dept'=>int, 'post'=>int, 'data_scope'=>int]
     */
    protected function buildAuthData($param, $editId = 0)
    {
        $role = intval($param['role'] ?? 0);
        // 编辑时角色未提交则沿用账号原值：角色账号保持角色模式，部门账号保持部门模式，
        // 避免前端只提交角色字段时把部门授权账号清空（权限被清除）
        if (!$role && $editId) {
            $role = intval($this->model->field('role')->where('id', $editId)->value('role') ?: 0);
        }
        if ($role) {
            // 授权范围约束（RBAC最小授权）：非超管所选角色的节点集必须在其自身权限范围内，
            // 否则可把账号挂到全权角色完成提权（含"编辑自己换角色"的自我提权链）
            $roleData = ['role' => $role, 'dept' => 0, 'post' => 0, 'data_scope' => $this->buildDataScope($param, $editId)];
            if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
                $roleRow = SystemRole::field('auth')->where('id', $role)->find();
                if (!$roleRow) {
                    add_log('保存管理员失败，原因：所选角色不存在');
                    $this->fail('所选角色不存在');
                }
                if (!RoleIntegrityService::authWithinOwn((string)$roleRow['auth'])) {
                    add_log('保存管理员失败，原因：所选角色权限超出自身权限范围');
                    $this->fail('所选角色的权限超出您的权限范围');
                }
            }
            return $roleData;
        }
        $dept = intval($param['dept'] ?? 0);
        if (!$dept) {
            if ($editId) {
                // 编辑且未选角色：沿用原部门（前端表单只暴露角色，不强制补选部门）
                $dept = intval($this->model->field('dept')->where('id', $editId)->value('dept') ?: 0);
            }
            if (!$dept) {
                add_log('保存管理员失败，原因：未选择角色或部门');
                $this->fail('请选择角色或部门');
            }
        }
        // 不加查询缓存：think-orm主键find的缓存key为"表|id"且与field无关，会与RoleService::auth的
        // field('auth,status')查询互撞导致读到残缺字段（auth丢失）
        $deptRow = SystemDept::field('id,status,auth')->where('id', $dept)->find();
        if (!$deptRow) {
            add_log('保存管理员失败，原因：所选部门不存在');
            $this->fail('所选部门不存在');
        }
        if ($deptRow['status'] == 0) {
            add_log('保存管理员失败，原因：所选部门已被禁用');
            $this->fail('所选部门已被禁用');
        }
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && !RoleIntegrityService::authWithinOwn((string)$deptRow['auth'])) {
            add_log('保存管理员失败，原因：所选部门权限超出自身权限范围');
            $this->fail('所选部门的权限超出您的权限范围');
        }
        // 岗位可选：选了则必须属于所选部门且启用（防止挂靠失效岗位导致权限计算落空）
        // 编辑未提交岗位时沿用原值：岗位已从前端表单下线，不能因省字段把岗位授权清空
        $post = intval($param['post'] ?? 0);
        if (!$post && $editId) {
            $post = intval($this->model->field('post')->where('id', $editId)->value('post') ?: 0);
        }
        if ($post) {
            $postRow = SystemPost::field('id,status,dept_id,auth')->where('id', $post)->find();
            if (!$postRow || $postRow['dept_id'] != $dept) {
                add_log('保存管理员失败，原因：所选岗位不存在或不属于所选部门');
                $this->fail('所选岗位不存在或不属于所选部门');
            }
            if ($postRow['status'] == 0) {
                add_log('保存管理员失败，原因：所选岗位已被禁用');
                $this->fail('所选岗位已被禁用');
            }
            if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && !RoleIntegrityService::authWithinOwn((string)$postRow['auth'])) {
                add_log('保存管理员失败，原因：所选岗位权限超出自身权限范围');
                $this->fail('所选岗位的权限超出您的权限范围');
            }
        }
        return ['role' => 0, 'dept' => $dept, 'post' => $post, 'data_scope' => $this->buildDataScope($param, $editId)];
    }

    /**
     * 组装数据权限值：1当前用户 2当前组员 3当前部门，非法值回落默认2（与存量账号行为一致）
     * 编辑未提交 data_scope 时沿用账号原值：前端表单已下线数据权限，前端省字段不应改动存量账号的数据隔离范围
     * @param array $param 请求参数
     * @param int $editId 编辑时的账号ID（沿用原值用，0表示新增）
     * @return int
     */
    protected function buildDataScope($param, $editId = 0)
    {
        $scope = intval($param['data_scope'] ?? 0);
        if (!$scope && $editId) {
            $scope = intval($this->model->field('data_scope')->where('id', $editId)->value('data_scope') ?: 2);
        }
        $scope = in_array($scope, [1, 2, 3]) ? $scope : 2;
        // 数据权限不得超出操作者自身（1当前用户<2组员<3部门为可见范围递增），防把自己/组员可见范围扩到整部门
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && $scope > intval(request()->userInfo['data_scope'] ?? 2)) {
            add_log('保存管理员失败，原因：数据权限超出自身权限范围');
            $this->fail('数据权限不能超出您自身的权限范围');
        }
        return $scope;
    }

    /**
     * 编辑/查看账号的层级与归属约束（保存分支与表单渲染分支共用）：
     * 非超管不可操作超管账号，且仅可操作自己与子账号——只拦保存不拦渲染时，
     * 超管资料（联系方式/备注/数据权限）仍可被越权查看
     * @param int $id 目标账号id
     * @return void 校验不通过直接中断请求
     */
    protected function assertUserEditable($id)
    {
        if (request()->userInfo['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            return;
        }
        $targetRole = $this->model->field('role')->where('id', $id)->find();
        if ($targetRole && $targetRole['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            add_log('操作管理员失败，原因：没有权限操作超级管理员账号');
            $this->fail('没有权限操作超级管理员账号');
        }
        if (!in_array($id, $this->model->getUserSon(request()->userInfo['id']))) {
            add_log('操作管理员失败，原因：目标账号不属于当前用户管理范围');
            $this->fail('没有权限操作该账号');
        }
    }

    /**
     * 组装上级账号数据（组员体系，添加/编辑共用）：
     * 非超管强制挂在自己名下（只能给自己添加组员，组内账号才在其归属管理范围内）；超管可选任意启用账号（0为顶级）
     * 编辑未提交 pid 时沿用账号原值：上级账号已从表单下线，省字段不应把组员体系的上级关系清掉
     * TODO pid 仅一层父子语义（getUserSon 只取直接子账号），成环不影响数据权限计算故不做深层环检测
     * @param array $param 请求参数（含pid）
     * @param int $editId 编辑时的账号ID（防把账号的上级设为它自己，添加传0）
     * @return int
     */
    protected function buildPid($param, $editId = 0)
    {
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
            return intval(request()->userInfo['id']);
        }
        $pid = intval($param['pid'] ?? 0);
        if (!$pid && $editId) {
            $pid = intval($this->model->field('pid')->where('id', $editId)->value('pid') ?: 0);
        }
        if ($pid) {
            if ($editId && $pid == $editId) {
                add_log('保存管理员失败，原因：上级账号不能选自己');
                $this->fail('上级账号不能选择自己');
            }
            if (!SystemUser::field('id')->where('id', $pid)->find()) {
                add_log('保存管理员失败，原因：上级账号不存在');
                $this->fail('上级账号不存在');
            }
        }
        return $pid;
    }
}
