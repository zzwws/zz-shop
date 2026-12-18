<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2019 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

// [ 应用入口文件 ]
namespace think;

// 判断是否安装程序：安装器位置以入口文件所在目录反推，不再依赖 DOCUMENT_ROOT
// （面板、别名或子目录部署时 DOCUMENT_ROOT 未必是站点 public 目录，按它反推会指向错误路径）
$installPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR;
if (!is_file($installPath . 'install.lock')) {
    if (!is_file($installPath . 'index.php')) {
        http_response_code(503);
        exit('安装文件缺失，无法启动安装向导');
    }
    // 未安装：交给安装器接管，入口保护（安装锁、安装凭证）在 install/index.php 内统一执行
    require_once $installPath . 'index.php';
    exit();
}

require __DIR__ . '/../vendor/autoload.php';

// 执行HTTP应用并响应
$http = (new App())->http;

$response = $http->run();

$response->send();

$http->end($response);
