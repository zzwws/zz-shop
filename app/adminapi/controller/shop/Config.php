<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\support\HtmlSanitizer;
use app\common\service\ShopService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use think\facade\Cache;

/**
 * @ControllerAnnotation(title="店铺配置")
 */
class Config extends CommonController
{
    /**
     * 本页允许保存的配置键白名单（后台shop配置页只能写店铺相关键，防越权改写系统级配置）
     */
    const ALLOW_KEYS = [
        'shop_name', 'shop_notice', 'shop_service_qq', 'shop_service_url', 'shop_keywords',
        'shop_registered', 'shop_guest_buy', 'shop_order_close_minutes', 'shop_order_captcha',
        'shop_purchase_form_enable',
        'shop_recharge_min', 'shop_recharge_max', 'shop_recharge_welfare',
        'shop_promote_enable', 'shop_withdraw_enable', 'shop_withdraw_min', 'shop_withdraw_fee', 'shop_withdraw_types',
        'web_theme', 'web_theme_config',
    ];

    /**
     * 店铺配置页（基础/交易/推广提现/前台模板四个分区）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $model = new \app\common\model\SystemConfig();
            $saved = [];
            foreach ($param as $k => $v) {
                // 白名单外键一律丢弃（含表单注入的未知键）
                if (!in_array($k, self::ALLOW_KEYS)) {
                    continue;
                }
                if ($k === 'shop_order_captcha' && !in_array($v, ['0', '1', 0, 1], true)) {
                    continue;
                }
                // 购买字段开放开关只接受 0/1；关闭后已有配置仍按原规则校验下单
                if ($k === 'shop_purchase_form_enable' && !in_array($v, ['0', '1', 0, 1], true)) {
                    continue;
                }
                // 店铺公告按富文本入库（前台公告区按 HTML 渲染），其余配置键为纯文本不清洗
                if ($k === 'shop_notice') {
                    $notice = HtmlSanitizer::clean((string)$v);
                    // 清洗后无可见内容且原值非空：视为无效提交，跳过本键，
                    // 避免一次部分更新把公告清成空白（其余键照常保存）
                    if ($notice === '' && trim((string)$v) !== '') {
                        continue;
                    }
                    $value = $notice;
                } else {
                    $value = is_array($v) ? implode(',', $v) : (string)$v;
                }
                $model->where('k', $k)->update(['v' => $value]);
                $saved[$k] = $value;
            }
            // 主题设置项单独打包成JSON（键来自所选模板config.json的settings声明）
            $theme = (string)($param['web_theme'] ?? get_setting('web_theme'));
            $themeConfig = ShopService::themeConfig($theme);
            $settings = [];
            foreach (($themeConfig['settings'] ?? []) as $item) {
                $key = (string)($item['key'] ?? '');
                if ($key !== '' && isset($param['theme_set_' . $key])) {
                    $settings[$key] = (string)$param['theme_set_' . $key];
                }
            }
            $model->where('k', 'web_theme_config')->update(['v' => json_encode($settings, JSON_UNESCAPED_UNICODE)]);
            Cache::tag('zz_system_config')->clear();
            add_log('修改店铺配置');
            $this->ok('', '修改成功');
        }

        $keys = [
            'shop_name', 'shop_notice', 'shop_service_qq', 'shop_service_url', 'shop_keywords',
            'shop_registered', 'shop_guest_buy', 'shop_order_close_minutes', 'shop_order_captcha',
            'shop_purchase_form_enable',
            'shop_recharge_min', 'shop_recharge_max', 'shop_recharge_welfare',
            'shop_promote_enable', 'shop_withdraw_enable', 'shop_withdraw_min', 'shop_withdraw_fee', 'shop_withdraw_types',
            'web_theme', 'web_theme_config',
        ];
        $data = [];
        foreach ($keys as $key) {
            $data[$key] = (string)get_setting($key);
        }
        // 公告回显同样走净化器：存量纯文本换行保留，富文本兜底在白名单内，可直接给 Tiptap
        $data['shop_notice'] = HtmlSanitizer::clean((string)get_setting('shop_notice'));
        // 模板列表与当前模板的设置项（含已保存值），供视图渲染动态表单
        $themes = ShopService::themes();
        $currentTheme = $data['web_theme'] ?: 'cloud';
        $themeRow = null;
        foreach ($themes as $theme) {
            if ($theme['name'] === $currentTheme) {
                $themeRow = $theme;
            }
        }
        $themeConfig = ShopService::themeConfig($currentTheme);
        $savedThemeSettings = (array)json_decode($data['web_theme_config'], true);
        $themeSettings = [];
        foreach (($themeConfig['settings'] ?? []) as $item) {
            $key = (string)($item['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $item['value'] = $savedThemeSettings[$key] ?? ($item['default'] ?? '');
            $themeSettings[] = $item;
        }
        $this->ok([
            'data' => $data,
            'themes' => $themes,
            'themeRow' => $themeRow,
            'themeSettings' => $themeSettings,
        ]);
    }
}
