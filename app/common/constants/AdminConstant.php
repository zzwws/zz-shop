<?php

namespace app\common\constants;

/**
 * 管理员常量
 * Class AdminConstant
 * @package app\common\constants
 */
class AdminConstant
{

    /**
     * 超级管理员，不受权限控制
     */
    const SUPER_ADMIN_ID = 1;

    /**
     * 超级管理员角色ID（role=1的账号拥有全部权限，管理员/角色管理的层级约束以此判断）
     */
    const SUPER_ADMIN_ROLE = 1;

}
