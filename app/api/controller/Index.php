<?php

namespace app\api\controller;

use app\common\service\ShopCategoryService;
use app\common\service\ShopPayService;
use app\common\service\ShopService;

/**
 * 站点初始化接口（游客可用）
 * SPA 首屏一次请求拉齐：站点信息/分类树/支付方式/模板配置，减少首页请求数
 */
class Index extends Base
{
    /**
     * @NodeAnotation(title="站点初始化")
     */
    public function init()
    {
        $site = ShopService::siteInfo();
        // 模板声明的设置项合并实际配置值（web_theme_config JSON），主题前端可读取自定义外观参数
        $themeName = $site['theme'];
        $themeConfig = ShopService::themeConfig($themeName);
        $saved = (array)json_decode((string)get_setting('web_theme_config'), true);
        $themeSettings = [];
        foreach (($themeConfig['settings'] ?? []) as $item) {
            $key = (string)($item['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $themeSettings[$key] = $saved[$key] ?? ($item['default'] ?? '');
        }

        // 公开导航和全店商品列表使用同一个分类范围，不把隐藏分类下发给首页。
        $rows = ShopCategoryService::catalog();
        foreach ($rows as &$row) {
            if ($row['icon']) {
                $row['icon'] = zz_file_url($row['icon']);
            }
        }
        unset($row);
        $categories = build_shop_tree($rows);

        $this->ok([
            'site' => $site,
            'theme_settings' => $themeSettings,
            'categories' => $categories,
            'pays' => ShopPayService::payList('order'),
        ]);
    }
}
