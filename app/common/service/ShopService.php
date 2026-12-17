<?php

namespace app\common\service;

use app\common\support\HtmlSanitizer;

/**
 * 店铺通用工具服务
 * 金额、单号、前台模板扫描等纯工具方法；资金类业务在 ShopUserService，交易链路在 ShopOrderService/ShopPayService
 */
class ShopService
{
    /** 前台模板目录（public/static/web/themes/ 下，一模板一目录） */
    const THEME_DIR = 'static/web/themes';

    /**
     * 元字符串转分（内部金额运算统一用整数分，避免浮点误差，不依赖bcmath）
     * @param string|int|float $yuan 金额（元），如 "10.50"
     * @return int 分
     */
    public static function toFen($yuan): int
    {
        // 先按两位小数四舍五入成字符串再取分，规避 0.29*100=28.999... 类浮点陷阱
        return intval(round(floatval($yuan) * 100));
    }

    /**
     * 分转元字符串（入库 decimal(10,2) 与前端展示统一走此格式）
     * @param int $fen 金额（分）
     * @return string 如 "10.50"
     */
    public static function fenToYuan(int $fen): string
    {
        return sprintf('%.2f', $fen / 100);
    }

    /**
     * 生成的订单号/充值单号：18位纯数字随机（CSPRNG）
     * 不含时间戳：明文时间戳会显著降低熵值，订单号可被枚举遍历；唯一性由表唯一索引兜底
     * @return string
     */
    public static function tradeNo(): string
    {
        $no = '';
        for ($i = 0; $i < 18; $i++) {
            // 首位1-9避免前导零被部分渠道吞掉
            $no .= $i === 0 ? random_int(1, 9) : random_int(0, 9);
        }
        return $no;
    }

    /**
     * 工单编号：TK + 14位随机数字，供用户报障引用
     * @return string
     */
    public static function ticketNo(): string
    {
        $no = 'TK';
        for ($i = 0; $i < 14; $i++) {
            $no .= random_int(0, 9);
        }
        return $no;
    }

    /**
     * 提现单号：WD + 12位随机数字
     * @return string
     */
    public static function withdrawNo(): string
    {
        $no = 'WD';
        for ($i = 0; $i < 12; $i++) {
            $no .= random_int(0, 9);
        }
        return $no;
    }

    /**
     * 会员推广码：8位大写字母数字（注册邀请链接用，短于用户ID便于分享）
     * @return string
     */
    public static function inviteCode(): string
    {
        $str = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        $max = strlen($str) - 1;
        for ($i = 0; $i < 8; $i++) {
            $code .= $str[random_int(0, $max)];
        }
        return $code;
    }

    /**
     * 判断当前时间是否处于秒杀时间窗内
     * @param array $commodity 商品行（含seckill_status/seckill_start_time/seckill_end_time）
     * @return bool
     */
    public static function inSeckill(array $commodity): bool
    {
        if (intval($commodity['seckill_status'] ?? 0) !== 1) {
            return false;
        }
        $now = time();
        $start = intval($commodity['seckill_start_time'] ?? 0);
        $end = intval($commodity['seckill_end_time'] ?? 0);
        // 未设置任一端点视为不参与秒杀，避免NULL被当成0后整年都命中时间窗
        if (!$start || !$end) {
            return false;
        }
        return $now >= $start && $now <= $end;
    }

    /**
     * 扫描已安装的前台模板（每模板目录含 config.json + 编译产物 bundle.js/bundle.css 才算有效；
     * 源码在 web/src/themes/，经 npm run build 出包到本目录）
     * @return array [['name'=>'cloud','title'=>'云上玻璃','description'=>..., 'version'=>'1.0'], ...]
     */
    public static function themes(): array
    {
        $list = [];
        $dir = root_path('public') . self::THEME_DIR;
        if (!is_dir($dir)) {
            return $list;
        }
        foreach (glob($dir . '/*', GLOB_ONLYDIR) as $path) {
            $file = $path . '/config.json';
            if (!is_file($file)) {
                continue;
            }
            $config = json_decode((string)@file_get_contents($file), true);
            if (!is_array($config) || empty($config['title'])) {
                continue;
            }
            $name = basename($path);
            $list[] = [
                'name' => $name,
                'title' => $config['title'],
                'description' => $config['description'] ?? '',
                'version' => $config['version'] ?? '1.0',
                // 缺编译产物时后台列表如实标记[不完整]（需在 web/ 执行 npm run build 出包）
                'complete' => is_file($path . '/bundle.js') && is_file($path . '/bundle.css') ? 1 : 0,
            ];
        }
        return $list;
    }

    /**
     * 读取指定模板的配置（含模板声明设置项，供后台"店铺配置"动态渲染表单）
     * @param string $name 模板目录名
     * @return array 模板不存在返回空数组（调用方回退默认模板）
     */
    public static function themeConfig(string $name): array
    {
        $file = root_path('public') . self::THEME_DIR . '/' . basename($name) . '/config.json';
        if (!is_file($file)) {
            return [];
        }
        $config = json_decode((string)@file_get_contents($file), true);
        return is_array($config) ? $config : [];
    }

    /**
     * 当前启用模板名（后台设置web_theme，模板不存在时回退默认模板，前台永不白屏）
     * @return string
     */
    public static function currentTheme(): string
    {
        $theme = (string)get_setting('web_theme');
        $theme = preg_replace('/[^a-zA-Z0-9_\-]/', '', $theme);
        if ($theme !== '' && is_dir(root_path('public') . self::THEME_DIR . '/' . $theme)) {
            return $theme;
        }
        return 'cloud';
    }

    /**
     * 前台站点信息汇总（API /index/init 一次性带出，减少首页请求数）
     * @return array
     */
    public static function siteInfo(): array
    {
        $logoImage = (string)get_setting('logo_image');
        return [
            // 复用站点 Logo 的统一地址解析，兼容本地与云存储。
            'logo_image' => $logoImage !== '' ? zz_file_url($logoImage) : '',
            'shop_name' => (string)get_setting('shop_name'),
            'title' => (string)get_setting('title'),
            // 出站净化：存量纯文本原样保留（无标签不过标签处理），富文本公告也兜底在白名单内
            'notice' => HtmlSanitizer::clean((string)get_setting('shop_notice')),
            'service_qq' => (string)get_setting('shop_service_qq'),
            'service_url' => (string)get_setting('shop_service_url'),
            'keywords' => (string)get_setting('shop_keywords'),
            'registered' => intval(get_setting('shop_registered')) === 1,
            'guest_buy' => intval(get_setting('shop_guest_buy')) === 1,
            'order_captcha' => ShopOrderCaptchaService::enabled(),
            'promote_enable' => intval(get_setting('shop_promote_enable')) === 1,
            'withdraw_enable' => intval(get_setting('shop_withdraw_enable')) === 1,
            'withdraw_types' => (string)get_setting('shop_withdraw_types'),
            'recharge_min' => floatval(get_setting('shop_recharge_min')),
            'recharge_max' => floatval(get_setting('shop_recharge_max')),
            'theme' => self::currentTheme(),
        ];
    }
}
