<?php

namespace app\index\controller;

use app\common\controller\CommonController;
use app\common\service\ShopService;

/**
 * 前台商城入口（Vue SPA 外壳）
 * 只负责输出一页HTML：按后台选中的模板加载该主题编译产物 bundle.js/bundle.css，
 * 其余页面渲染全部由前端 Vue 完成，数据一律走 /api 应用。
 * 路由使用 hash 模式（/#/xxx），无需服务器伪静态规则。
 */
class Index extends CommonController
{
    /**
     * 输出SPA外壳页
     */
    public function index()
    {
        $theme = ShopService::currentTheme();
        return view('', [
            'theme' => $theme,
            'shop_name' => (string)get_setting('shop_name'),
            'keywords' => (string)get_setting('shop_keywords'),
            'favicon' => zz_file_url((string)get_setting('favicon')),
        ]);
    }
}
