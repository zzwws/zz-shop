<?php

namespace app\common\service;

use app\common\model\SystemNode;
use app\common\model\SystemRole;

class RoleService
{
    /**
     * 获取菜单列表
     * @return array
     */
    public static function getPidMenuList()
    {
        $list = SystemRole::field('id,pid,title')->where('status', '=', 1)->select()->toArray();
        $pidMenuList = self::buildPidMenu(0, $list);
        $pidMenuList = array_merge([[
            'id'    => 0,
            'pid'   => 0,
            'title' => '顶级菜单',
        ]], $pidMenuList);
        return $pidMenuList;
    }

    /**
     * 递归获取菜单列表
     * @param int 菜单父ID
     * @param array 需要处理的数组
     * @param int 子菜单阶级
     * @return array
     */
    protected function buildPidMenu($pid, $list, $level = 0)
    {
        $newList = [];
        foreach ($list as $vo) {
            if ($vo['pid'] == $pid) {
                $level++;
                foreach ($newList as $v) {
                    if ($vo['pid'] == $v['pid'] && isset($v['level'])) {
                        $level = $v['level'];
                        break;
                    }
                }
                $vo['level'] = $level;
                if ($level > 1) {
                    $repeatString = "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;";
                    $markString   = str_repeat("{$repeatString}├{$repeatString}", $level - 1);
                    $vo['title']  = $markString . $vo['title'];
                }
                $newList[] = $vo;
                $childList = $this->buildPidMenu($vo['id'], $list, $level);
                !empty($childList) && $newList = array_merge($newList, $childList);
            }
        }
        return $newList;
    }

    /**
     * 获取角色分配节点
     * @param array $authId 已选中的节点
     * @param int $role 角色ID，传入角色ID后会缓存角色节点列表，否则不缓存
     * @return array
     */
    public static function getAuthorizeNodeListByAdminId($authId = [], $role = 0)
    {
        $authNodeList = cache('zz_auth_node_list_' . $role);
        if($role && $authNodeList){
            return $authNodeList;
        }

        // $flippedArray = array_flip($authId);

        $systemNode = new SystemNode();
        $nodelList = $systemNode
            ->where('is_auth', 1)
            ->field('id,node,title,type,is_auth')
            ->select()
            ->toArray();
        $newNodeList = [];
        foreach ($nodelList as $vo) {
            if ($vo['type'] == 1) {
                $vo = array_merge($vo, ['field' => 'node[]', 'spread' => true]);
                $vo['checked'] = false;
                $vo['title'] = "{$vo['title']}【{$vo['node']}】";
                $children = [];
                foreach ($nodelList as $v) {
                    if ($v['type'] == 2 && strpos($v['node'], $vo['node'] . '/') !== false) {
                        $v = array_merge($v, ['field' => 'node[]', 'spread' => true]);
                        // $v['checked'] = isset($flippedArray[$v['id']]) ? true : false;
                        $v['checked'] = false;
                        $v['title'] = "{$v['title']}【{$v['node']}】";
                        $children[] = $v;
                    }
                }
                !empty($children) && $vo['children'] = $children;
                $newNodeList[] = $vo;
            }
        }
        cache('zz_auth_node_list_' . $role, $newNodeList);
        return $newNodeList;
    }

    /**
     * 获取当前角色权限（角色/部门二选一：选择了角色走角色权限，未选角色（role=0）走所属部门权限）
     * @param string $node 需要查询的节点
     * @return array|bool|string 默认获取当前角色权限，传入$node后返回bool，为true才是验证通过
     */
    public static function auth($node = '')
    {
        $userInfo = request()->userInfo;
        if (!empty($userInfo['role'])) {
            // 有角色：走角色权限（原有逻辑不变）
            $role = \app\common\model\SystemRole::cache(true)->field('auth,status')->where('id', $userInfo['role'])->find();
            if (!$role) {
                return '获取角色信息失败';
            }
            if ($role['status'] == 0) {
                return '当前角色已被禁用';
            }
            $authIds = $role['auth'];
        } else if (!empty($userInfo['dept'])) {
            // 无角色有部门：走部门权限（校验规则与角色同构，权限集同样来自节点表）
            // 注意此处不能加查询缓存：think-orm主键find的缓存key为"表|id"且与field无关，
            // 会与Admin::buildAuthData的field('id,status')查询互撞读出残缺字段（auth丢失）
            // TODO 部门数量大时可对部门权限做独立缓存优化（显式指定缓存key），当前主键直查代价可忽略
            $dept = \app\common\model\SystemDept::field('auth,status')->where('id', $userInfo['dept'])->find();
            if (!$dept) {
                return '获取部门信息失败';
            }
            if ($dept['status'] == 0) {
                return '当前部门已被禁用';
            }
            $authIds = $dept['auth'];

            // 岗位：权限 = 岗位分配的节点 ∩ 部门当前授权（岗位在其部门权限范围内细分授权，
            // 部门新增节点不会自动带给岗位；部门收回节点授权时岗位同步收权，防越权残留）
            // 岗位禁用/不属于当前部门时忽略岗位、兜底部门全量权限（防换部门后残留旧岗位造成死局）
            // 同样不加查询缓存：主键find缓存key与field无关，会与其他field集查询互撞（同上）
            $postId = intval($userInfo['post'] ?? 0);
            if ($postId) {
                $post = \app\common\model\SystemPost::field('auth,status,dept_id')->where('id', $postId)->find();
                if ($post && $post['status'] == 1 && $post['dept_id'] == intval($userInfo['dept'])) {
                    $authIds = implode(',', array_intersect(
                        array_filter(explode(',', (string)$post['auth'])),
                        array_filter(explode(',', (string)$authIds))
                    ));
                }
            }
        } else {
            // 角色与部门均未分配：无任何权限，直接拒绝（防止空权限账号误放行）
            return '未分配角色或部门';
        }

        $auth = cache('zz_auth');
        if (!$auth) {
            $auth = \app\common\model\SystemNode::field('id,node')->where('is_auth', 1)->select()->toArray();
            if (!$auth) {
                return '获取权限信息失败';
            }
            foreach ($auth as &$v) {
                $v['node'] = str_replace('_', '', $v['node']);
            }
            cache('zz_auth', $auth);
        }

        $arrs = [];
        foreach ($auth as $v) {
            if (in_array($v['id'], explode(',', $authIds))) {
                $arrs[] = strtolower($v['node']);
            }
        }

        if ($node) {
            $node = str_replace('_', '', $node);
            if (in_array(strtolower($node), $arrs)) {
                return true;
            } else {
                return false;
            }
        }

        return $arrs;
    }
}
