<?php
// adminapi应用中间件定义文件
return [
    // 会话初始化：think-captcha的验证码校验依赖session存储（仅登录接口链路涉及）
    \think\middleware\SessionInit::class,
    // 登录态与权限校验（Bearer token）
    \app\adminapi\middleware\Check::class,
];
