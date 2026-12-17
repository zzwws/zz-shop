<?php

namespace app\adminapi\service;

use app\common\model\SystemRole;
use app\common\model\SystemUser;
use app\common\constants\AdminConstant;
use DomainException;
use think\facade\Db;

class RoleIntegrityService
{
    /** 校验授权节点均在当前操作者实际权限中，避免角色、部门或岗位提权。 */
    public static function withinOwnAuth(array $nodeIds): bool
    {
        if ((int)request()->userInfo['role'] === AdminConstant::SUPER_ADMIN_ROLE) {
            return true;
        }
        $nodeIds = array_values(array_unique(array_map('intval', $nodeIds)));
        if (!$nodeIds) {
            return true;
        }
        $nodes = \app\common\model\SystemNode::field('id,node')->where('is_auth', 1)->whereIn('id', $nodeIds)->select()->toArray();
        $own = \app\common\service\RoleService::auth();
        if (count($nodes) !== count($nodeIds) || !is_array($own)) {
            return false;
        }
        foreach ($nodes as $node) {
            if (!in_array(strtolower(str_replace('_', '', $node['node'])), $own, true)) {
                return false;
            }
        }
        return true;
    }

    /** 校验逗号分隔的授权集合，供管理员角色与部门分配复用。 */
    public static function authWithinOwn(string $auth): bool
    {
        return self::withinOwnAuth(array_filter(explode(',', $auth), 'strlen'));
    }

    /** 保存用户时锁定角色行，与删除使用相同的锁以避免产生孤儿引用。 */
    public static function saveUser(int $roleId, callable $save)
    {
        return Db::transaction(function () use ($roleId, $save) {
            if ($roleId && !SystemRole::field('id')->where('id', $roleId)->lock(true)->find()) {
                throw new DomainException('所选角色不存在');
            }
            return $save();
        });
    }

    /** 原子校验并删除整批角色，引用检查包含禁用账号。 */
    public static function deleteRoles(array $ids): array
    {
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string)$id) || (string)(int)$id !== (string)$id) {
                throw new DomainException('角色ID无效');
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            throw new DomainException('请选择要删除的角色');
        }
        if (in_array(AdminConstant::SUPER_ADMIN_ROLE, $ids, true)) {
            throw new DomainException('超级管理员角色不能删除');
        }
        sort($ids, SORT_NUMERIC);
        return Db::transaction(function () use ($ids) {
            // 按固定顺序逐行加锁，减少批量删除与其他事务的死锁。
            $names = [];
            foreach ($ids as $id) {
                $role = SystemRole::field('id,name')->where('id', $id)->lock(true)->find();
                if (!$role) {
                    throw new DomainException('部分角色不存在，请刷新后重试');
                }
                $names[] = $role['name'];
            }
            // 锁定读使用当前已提交数据，避免事务快照遗漏刚完成的角色分配。
            if (SystemUser::field('id')->where('role', 'in', $ids)->lock(true)->find()) {
                throw new DomainException('所选角色已被用户使用，请先解除用户角色关联');
            }
            $deleted = SystemRole::where('id', 'in', $ids)->cache(true)->delete();
            if ($deleted !== count($ids)) {
                throw new DomainException('删除失败，请刷新后重试');
            }
            return $names;
        });
    }
}
