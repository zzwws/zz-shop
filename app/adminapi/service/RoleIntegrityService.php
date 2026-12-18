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

    /**
     * 保存管理员账号：事务内行锁核对角色可分配性（存在/启用/超管保护/授权子集）后落库
     *
     * 唯一核心检查（新增/编辑共用）：三项判定都在同一把行锁内完成，
     * "校验通过"与"落库提交"之间的竞态窗口由行锁关闭——锁内读到的数据即提交时数据；
     * fail closed：任一不过抛 DomainException 整体回滚，绝不落库一个"挂着已禁用/超范围/超管角色"的账号。
     * 与deleteRoles使用相同的行锁粒度，删除角色与保存用户互斥，不会产生孤儿引用。
     * @param int $roleId 已规范化的角色ID
     * @param callable $save 实际落库动作（新增save/编辑saveExisting）
     * @return mixed $save的返回值
     * @throws DomainException 角色不存在/已被禁用/非超管分配超管角色/权限超出操作者范围
     */
    public static function saveUserWithIntegrity(int $roleId, callable $save)
    {
        return Db::transaction(function () use ($roleId, $save) {
            if ($roleId) {
                // 行锁读取启用状态与授权节点集：锁内数据即提交时数据，无快照过期问题
                $role = SystemRole::field('id,auth,status')->where('id', $roleId)->lock(true)->find();
                if (!$role) {
                    throw new DomainException('所选角色不存在');
                }
                if ((int)$role['status'] !== 1) {
                    throw new DomainException('所选角色已被禁用，请刷新后重试');
                }
                if ((int)request()->userInfo['role'] !== AdminConstant::SUPER_ADMIN_ROLE) {
                    // 超管角色保护与授权子集都在锁内判定：即便控制器预检查被绕过/过期，
                    // 落库前仍有这道唯一必需的核心检查
                    if ($roleId === AdminConstant::SUPER_ADMIN_ROLE) {
                        throw new DomainException('没有权限分配超级管理员角色');
                    }
                    if (!self::authWithinOwn((string)$role['auth'])) {
                        throw new DomainException('所选角色的权限超出您的权限范围，请刷新后重试');
                    }
                }
            }
            return $save();
        });
    }

    /**
     * 修改管理员账号密码：事务内行锁核对当前哈希后写入新哈希，并先于提交完成会话吊销
     *
     * 为什么把吊销放在事务内：
     * - 先锁行再复核哈希：两个并发改密请求中，后锁者读到的是先锁者已提交的新哈希，
     *   旧密码复核必然失败——不会出现"各自按同一旧哈希复核通过、互相覆盖"的窗口；
     * - 吊销失败抛异常整体回滚：不会留下"新密码已提交但旧会话仍可用"的中间态，
     *   也不会像"提交后回写旧哈希"那样覆盖同时发生的其他合法变更；
     * - 吊销（revoke）只写缓存，事务提交后新哈希与已吊销的旧会话同时生效。
     * 与编辑资料的saveUserWithIntegrity互不干扰：本方法只动password字段。
     * @param int $userId 目标账号ID
     * @param string $currentHash 请求方复核用的当前密码哈希（请求开始时读取）
     * @param string $newHash 新密码哈希
     * @param array $revokePayload 吊销载荷（含id，与cacheKey维度一致）
     * @return void 校验/吊销失败抛 DomainException（消息可直接展示），调用方统一转fail响应
     */
    public static function changeUserPassword(int $userId, string $currentHash, string $newHash, array $revokePayload): void
    {
        Db::transaction(function () use ($userId, $currentHash, $newHash, $revokePayload) {
            // 行锁读取当前已提交哈希：锁内哈希即提交时哈希，与请求开始时读的哈希不一致说明并发改密
            $row = SystemUser::field('id,password')->where('id', $userId)->lock(true)->find();
            if (!$row) {
                throw new DomainException('账号不存在');
            }
            if (!hash_equals((string)$row['password'], $currentHash)) {
                throw new DomainException('密码刚被其他会话修改，请重新登录后再试');
            }
            if (!SystemUser::where('id', $userId)->update(['password' => $newHash])) {
                throw new DomainException('修改失败，请稍后重试');
            }
            // 会话吊销必须成功才允许提交：失败抛异常回滚新哈希，绝不留下"密码已改但旧会话可用"
            if (!\app\common\service\TokenService::revoke($revokePayload)) {
                throw new DomainException('旧会话吊销失败，修改未生效，请稍后重试');
            }
        });
    }

    /**
     * 登录签发token：事务内行锁复核当前哈希与提交密码一致后签发
     *
     * 为什么签发前也要锁行：attempt校验与issue签发之间，改密事务可能已提交——
     * 无锁时旧凭据持有者仍能拿到有效token；行锁内读到的哈希即提交时哈希，
     * 不一致直接抛异常（不签发），与changeUserPassword共享同一把行锁串行化。
     * token签发本身写缓存不写库，事务内签发/事务外签发无差别，统一放入事务保证复核-签发原子。
     * @param int $userId 账号ID
     * @param string $currentHash attempt时读到的哈希（复核基准）
     * @param string $password 本次登录明文密码
     * @param array $options TokenService::issue的选项（renewable/httponly等）
     * @return string|false 签发成功返回token；复核失败抛 DomainException，签发失败返回 false
     * @throws DomainException 密码在复核前被并发修改
     */
    public static function issueTokenWithLock(int $userId, string $currentHash, string $password, array $options = [])
    {
        return Db::transaction(function () use ($userId, $currentHash, $password, $options) {
            // 行锁读提交时哈希：与currentHash不一致说明attempt之后发生过改密提交
            $row = SystemUser::field('id,password')->where('id', $userId)->lock(true)->find();
            if (!$row) {
                throw new DomainException('账号不存在');
            }
            if (!hash_equals((string)$row['password'], $currentHash)
                || !password_verify($password, (string)$row['password'])) {
                throw new DomainException('密码已被修改，请使用新密码重新登录');
            }
            // 锁内同时核对账号启用状态：禁用与登录并发时，禁用事务先提交则本登录必须失败
            // （attempt读到的status快照在锁内已过期）；禁用事务后提交则其revoke会吊销刚签发的token，
            // 两个顺序下都不会留下"已禁用账号持有有效token"的窗口
            $status = SystemUser::field('status')->where('id', $userId)->lock(true)->value('status');
            if ((int)$status !== 1) {
                throw new DomainException('账号已被禁用');
            }
            return \app\common\service\TokenService::issue(['id' => $userId], $options);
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
