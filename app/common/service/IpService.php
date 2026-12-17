<?php

namespace app\common\service;

use app\common\model\SystemIp;

class IpService
{
    /**
     * 获取启用中的IP白名单（永久缓存，数据变更时由控制器清缓存）
     * @return array
     */
    public static function whiteList()
    {
        $list = SystemIp::cacheAlways('zz_ip_white')->where('status', 1)->field('ip')->select()->toArray();
        return $list;
    }

    /**
     * 校验IP是否在白名单内，支持单IP、通配符（192.168.*.*）、CIDR（192.168.0.0/24）
     * @param string $ip 当前请求IP
     * @return bool 无启用记录时返回true（不限制）
     */
    public static function whiteCheck($ip)
    {
        $list = self::whiteList();
        if (!$list) {
            return true;
        }
        // 白名单表存的是行记录，取ip字段后复用通用规则匹配
        return self::inRules($ip, array_column($list, 'ip'));
    }

    /**
     * IP是否命中规则列表（通用匹配，供白名单与CDN可信回源网段复用）
     * 支持单IP、通配符（192.168.*.*）、CIDR（192.168.0.0/24）
     * @param string $ip 待校验IP（IPv4或IPv6字面量）
     * @param array $rules 规则数组
     * @return bool
     */
    public static function inRules($ip, array $rules)
    {
        $ipLong = ip2long($ip);
        foreach ($rules as $rule) {
            $rule = trim((string)$rule);
            if ($rule === '') {
                continue;
            }
            if (strpos($rule, '*') !== false) {
                // 通配符匹配，如 192.168.*.*
                if (fnmatch($rule, $ip)) {
                    return true;
                }
            } else if (strpos($rule, '/') !== false && $ipLong !== false) {
                // CIDR匹配，如 192.168.0.0/24
                list($net, $len) = explode('/', $rule);
                $netLong = ip2long($net);
                $len = intval($len);
                if ($netLong !== false && $len >= 0 && $len <= 32) {
                    $mask = $len == 0 ? 0 : (0xFFFFFFFF << (32 - $len)) & 0xFFFFFFFF;
                    if (($ipLong & $mask) == ($netLong & $mask)) {
                        return true;
                    }
                }
            } else if ($rule === $ip) {
                // 单IP全等（含IPv6字面量）
                return true;
            }
        }
        return false;
    }

    /**
     * 解析IP的地区与运营商（按网站设置配置的查询API，结果永久缓存，仅在日志列表展示时懒解析）
     * 配置说明：ip_region_api 为查询地址（{ip}为IP占位符，返回JSON）；
     *           ip_region_field 为提取字段（逗号分隔多个字段，|前的拼接为地区，|后的为运营商）
     * @param string $ip IP地址
     * @return array ['region'=>地区, 'isp'=>运营商]
     */
    public static function region($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['region' => '', 'isp' => ''];
        }
        // 私网、保留地址直接判定为内网
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['region' => '内网IP', 'isp' => ''];
        }
        $cache = cache('zz_ip_info_' . $ip);
        if ($cache) {
            return $cache;
        }
        // 查询API与提取字段均来自网站设置
        $api = get_setting('ip_region_api');
        $field = get_setting('ip_region_field');
        if (!$api || !$field) {
            return ['region' => '', 'isp' => ''];
        }
        $res = get_curl(str_replace('{ip}', $ip, $api), '', '', '', '', 0, '', [], 5);
        $arr = json_decode($res, true);
        if (is_array($arr)) {
            // 按提取字段配置组装：|前拼接为地区，|后为运营商
            list($regionFields, $ispFields) = array_pad(explode('|', $field), 2, '');
            $region = $isp = '';
            foreach (explode(',', $regionFields) as $f) {
                $f = trim($f);
                if ($f !== '' && isset($arr[$f]) && is_string($arr[$f]) && $arr[$f] !== '') {
                    $region .= ($region !== '' ? ' ' : '') . $arr[$f];
                }
            }
            foreach (explode(',', $ispFields) as $f) {
                $f = trim($f);
                if ($f !== '' && isset($arr[$f]) && is_string($arr[$f]) && $arr[$f] !== '') {
                    $isp .= ($isp !== '' ? ' ' : '') . $arr[$f];
                }
            }
            if ($region !== '' || $isp !== '') {
                $data = ['region' => $region, 'isp' => $isp];
                cache('zz_ip_info_' . $ip, $data);
                return $data;
            }
        }
        // 解析失败短缓存，防止同IP反复请求穿透
        cache('zz_ip_info_' . $ip, ['region' => '', 'isp' => ''], 60);
        return ['region' => '', 'isp' => ''];
    }

    /**
     * 校验IP白名单格式（单IP/通配符/CIDR）
     * @param string $ip 待校验的IP规则
     * @return bool|string 合法返回true，否则返回错误提示
     */
    public static function checkFormat($ip)
    {
        $ip = trim($ip);
        // 单IP：IPv4或IPv6
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        // 通配符：每段为1~255数字或*，如 192.168.*.*
        if (preg_match('/^(\d{1,3}|\*)(\.(\d{1,3}|\*)){3}$/', $ip)) {
            foreach (explode('.', $ip) as $v) {
                if ($v !== '*' && $v > 255) {
                    return 'IP格式错误，数字段不能超过255';
                }
            }
            return true;
        }
        // CIDR：如 192.168.0.0/24
        if (preg_match('/^(\d{1,3})(\.\d{1,3}){3}\/(\d{1,2})$/', $ip, $m)) {
            foreach (explode('.', strstr($ip, '/', true)) as $v) {
                if (intval($v) > 255) {
                    return 'IP格式错误，数字段不能超过255';
                }
            }
            if ($m[3] > 32) {
                return 'IP格式错误，掩码长度不能超过32';
            }
            return true;
        }
        return 'IP格式错误，支持单IP（1.2.3.4）、通配符（192.168.*.*）、CIDR（192.168.0.0/24）';
    }
}
