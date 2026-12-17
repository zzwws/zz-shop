<?php
// API应用中间件定义文件
return [
    // 解析前台会员登录态（不强制，需登录的接口在控制器内校验 request->shopUser）
    \app\api\middleware\Check::class,
];
