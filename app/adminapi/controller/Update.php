<?php

namespace app\adminapi\controller;

use app\common\controller\CommonController;

use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;
use app\common\service\UpdateService;
use app\common\service\ReleaseInfoService;

/** 管理服务端预先放置的签名更新包，默认禁用。 */
class Update extends CommonController
{
    /**
     * 返回本地版本及发布说明；来源由更新服务声明，失败时保留本地缓存。
     */
    public function info()
    {
        $info = ReleaseInfoService::info(
            UpdateService::localVersion(), false,
            '', root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update'
        );
        // 本项目尚未接入签名更新包安装，避免界面显示不可用的安装按钮。
        $info['canInstall'] = false;
        $this->ok($info);
    }

    /**
     * 应用预置更新包；默认关闭，不接受请求提供文件路径、公钥或允许列表。
     */
    public function install()
    {
        if ((int) (request()->userInfo['role'] ?? 0) !== AdminConstant::SUPER_ADMIN_ROLE) {
            ApiResponse::forbidden('只有超级管理员可以更新系统');
        }
        // TODO: 实现可信更新包验证、断电恢复、维护模式及数据库升级保障并完成安全审计后，才能开放安装。
        $this->fail('在线更新尚未启用');
    }
}
