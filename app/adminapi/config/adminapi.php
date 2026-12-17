<?php
// +----------------------------------------------------------------------
// | adminapi应用设置（vben前端后台的API端）
// +----------------------------------------------------------------------

return [
    // 不需要验证登录的控制器/节点（写法同admin应用：整控制器或精确节点"控制器/方法"，
    // 多级控制器在pathinfo里是点号形式）
    'no_login_controller' => [
        // 登录/验证码/登录配置/刷新令牌：本身就是登录态的建立与恢复入口
        'auth/login', 'auth/captcha', 'auth/config', 'auth/refresh',
    ],

    // 不需要验证权限的控制器/节点（需登录但所有角色可用）
    'no_auth_controller' => [
        // 免登录节点必须同时在此（no_login只跳过登录校验，权限校验独立执行——
        // 未登记节点会被RBAC拦死，这正是fail-closed语义）：登录入口本身没有权限节点
        'auth/login', 'auth/captcha', 'auth/config', 'auth/refresh',
        // 登录态自身操作：退出、个人信息、权限码、系统公告（角色差异体现在返回内容而非节点准入）
        'auth/logout', 'auth/me', 'auth/codes', 'auth/navigation', 'auth/quicklinks', 'auth/notices', 'auth/notifications', 'auth/notificationaction',
        // 更新入口只免节点登记，控制器仍强制超级管理员且默认关闭。
        'update/info', 'update/install',
        // 文件上传与访问前缀：所有登录角色可用（头像/LOGO等表单通用），与旧后台index/upload、
        // index/uploadConfig白名单口径一致，上传安全性由UploadService扩展白名单兜底
        'system.upload/upload', 'system.upload/config',
        // 通用下拉选项：仅返回id+名称，与旧后台system.option白名单口径一致（内部已做数据权限过滤）
        'system.option/index',
        // 演示选择器仅返回当前账号已授权的启用菜单。
        'menu/all',
        // 与旧后台经营概览保持一致：登录后可查看汇总统计。
        'index/data', 'index/officialnotices',
        // 待办在接口内按各业务列表的权限节点统计。
        'index/pendingtasks',
        // 商品、卡密选项在接口内部按实际业务节点校验。
        'shop.catalog/options',
    ],
];
