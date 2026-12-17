<?php

namespace app\common\service;

use AlibabaCloud\Client\AlibabaCloud;
use Qiniu\Auth;
use Qiniu\Cdn\CdnManager;

/**
 * CDN服务（公钥/私钥/类型在后台"配置管理-CDN设置"维护）
 * 类型：0关闭 1七牛云 2腾讯云 3阿里云
 * 同时作为可信代理标记：配置了CDN时get_real_ip才采信X-Forwarded-For获取真实IP
 */
class CdnService
{
    /**
     * 读取CDN配置（各厂商公私钥独立保存，按当前CDN类型取对应字段）
     * @return array ['type'=>int, 'access_key'=>string, 'secret_key'=>string]
     */
    public static function config()
    {
        $type = intval(get_setting('cdn_type'));
        // 厂商与配置字段前缀的对应：如七牛取 cdn_qnoss_access_key / cdn_qnoss_secret_key
        $keyMap = [1 => 'qnoss', 2 => 'txcos', 3 => 'alioss'];
        $prefix = isset($keyMap[$type]) ? 'cdn_' . $keyMap[$type] . '_' : '';
        return [
            'type' => $type,
            'access_key' => $prefix !== '' ? (string)get_setting($prefix . 'access_key') : '',
            'secret_key' => $prefix !== '' ? (string)get_setting($prefix . 'secret_key') : '',
        ];
    }

    /**
     * CDN是否启用（启用且直连IP命中可信回源网段时get_real_ip才采信X-Forwarded-For）
     * @return bool
     */
    public static function isEnable()
    {
        return self::config()['type'] > 0;
    }

    /**
     * 直连IP是否属于CDN可信回源网段（网站设置cdn_trusted_proxy，逗号分隔，支持IP/CIDR/通配符）
     * 安全说明：不校验回源网段时任何客户端都能伪造X-Forwarded-For冒充他人IP，
     * 从而绕过IP白名单与登录限流；未配置网段时一律不采信XFF（安全默认）
     * @param string $remoteIp 直连IP（REMOTE_ADDR）
     * @return bool
     */
    public static function isTrustedProxy($remoteIp)
    {
        $remoteIp = trim((string)$remoteIp);
        if ($remoteIp === '' || !filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            return false;
        }
        // 可信网段未配置时视为无CDN回源，不信任任何XFF
        $rules = array_filter(array_map('trim', explode(',', (string)get_setting('cdn_trusted_proxy'))));
        if (!$rules) {
            return false;
        }
        return IpService::inRules($remoteIp, $rules);
    }

    /**
     * 刷新CDN缓存（按配置的CDN类型路由，未启用返回提示）
     * @param array $urls 需要刷新的完整URL列表
     * @param array $dirs 需要刷新的目录列表（以/结尾，腾讯/阿里支持，七牛转为目录刷新）
     * @return true|string 成功返回true，失败返回错误信息
     */
    public static function refresh(array $urls = [], array $dirs = [])
    {
        if (!$urls && !$dirs) {
            return '请提供需要刷新的URL或目录';
        }
        $config = self::config();
        if ($config['type'] == 1) {
            return self::qnRefresh($config, $urls, $dirs);
        } else if ($config['type'] == 2) {
            return self::txRefresh($config, $urls, $dirs);
        } else if ($config['type'] == 3) {
            return self::aliRefresh($config, $urls, $dirs);
        }
        return 'CDN未启用，请先在配置管理中选择CDN类型';
    }

    /**
     * 七牛云刷新（SDK的CdnManager）
     * @param array $config CDN配置
     * @param array $urls URL列表
     * @param array $dirs 目录列表
     * @return true|string
     */
    protected static function qnRefresh($config, $urls, $dirs)
    {
        try {
            $cdn = new CdnManager(new Auth($config['access_key'], $config['secret_key']));
            if ($urls) {
                list($ret, $err) = $cdn->refreshUrls($urls);
                if ($err !== null) {
                    return '七牛云刷新失败：' . $err->message();
                }
            }
            if ($dirs) {
                list($ret, $err) = $cdn->refreshDirs($dirs);
                if ($err !== null) {
                    return '七牛云刷新失败：' . $err->message();
                }
            }
            return true;
        } catch (\Exception $e) {
            return '七牛云刷新失败：' . $e->getMessage();
        }
    }

    /**
     * 阿里云刷新（alibabacloud SDK，URL走File、目录走Directory）
     * @param array $config CDN配置
     * @param array $urls URL列表
     * @param array $dirs 目录列表
     * @return true|string
     */
    protected static function aliRefresh($config, $urls, $dirs)
    {
        try {
            AlibabaCloud::accessKeyClient($config['access_key'], $config['secret_key'])->asGlobalClient();
            foreach ([['File', $urls], ['Directory', $dirs]] as $item) {
                list($type, $paths) = $item;
                if (!$paths) {
                    continue;
                }
                $result = \AlibabaCloud\Cdn\Cdn::v20180510()->refreshObjectCaches([
                    'query' => [
                        'ObjectPath' => implode("\n", $paths),
                        'Type' => $type,
                    ],
                ])->request();
                if (!$result->isSuccess()) {
                    return '阿里云刷新失败：' . json_encode($result->toArray(), JSON_UNESCAPED_UNICODE);
                }
            }
            return true;
        } catch (\Exception $e) {
            return '阿里云刷新失败：' . $e->getMessage();
        }
    }

    /**
     * 腾讯云刷新（项目无腾讯CDN SDK，走TC3-HMAC-SHA256签名裸调API：URL用PurgeUrlsCache、目录用PurgePathCache）
     * @param array $config CDN配置
     * @param array $urls URL列表
     * @param array $dirs 目录列表
     * @return true|string
     */
    protected static function txRefresh($config, $urls, $dirs)
    {
        try {
            foreach ([['PurgeUrlsCache', 'Urls', $urls], ['PurgePathCache', 'Paths', $dirs]] as $item) {
                list($action, $paramKey, $paths) = $item;
                if (!$paths) {
                    continue;
                }
                $res = self::txApi($config, $action, [$paramKey => array_values($paths)]);
                if ($res['Response'] && isset($res['Response']['Error'])) {
                    return '腾讯云刷新失败：' . $res['Response']['Error']['Code'] . ' ' . $res['Response']['Error']['Message'];
                }
            }
            return true;
        } catch (\Exception $e) {
            return '腾讯云刷新失败：' . $e->getMessage();
        }
    }

    /**
     * 腾讯云CDN API的TC3签名调用
     * @param array $config CDN配置
     * @param string $action 接口动作，如PurgeUrlsCache
     * @param array $payload 业务参数
     * @return array 响应JSON数组
     */
    protected static function txApi($config, $action, $payload)
    {
        $host = 'cdn.tencentcloudapi.com';
        $version = '2018-06-06';
        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);

        // TC3签名流程：拼接规范请求串 -> 派生签名密钥 -> 计算签名
        $canonicalRequest = "POST\n/\n\n"
            . "content-type:application/json; charset=utf-8\n"
            . "host:" . $host . "\n"
            . "x-tc-action:" . strtolower($action) . "\n"
            . "\n"
            . "content-type;host;x-tc-action\n"
            . hash('sha256', $body);
        $stringToSign = "TC3-HMAC-SHA256\n" . $timestamp . "\n" . $date . "/cdn/tc3_request\n" . hash('sha256', $canonicalRequest);
        $secretDate = hash_hmac('sha256', $date, 'TC3' . $config['secret_key'], true);
        $secretService = hash_hmac('sha256', 'cdn', $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $stringToSign, $secretSigning);
        $authorization = 'TC3-HMAC-SHA256 '
            . 'Credential=' . $config['access_key'] . '/' . $date . '/cdn/tc3_request, '
            . 'SignedHeaders=content-type;host;x-tc-action, '
            . 'Signature=' . $signature;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => 'https://' . $host,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Host: ' . $host,
                'X-TC-Action: ' . $action,
                'X-TC-Version: ' . $version,
                'X-TC-Timestamp: ' . $timestamp,
                'Authorization: ' . $authorization,
            ],
        ]);
        $ret = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno) {
            throw new \Exception('请求腾讯云CDN接口失败（curl错误' . $errno . '）');
        }
        return json_decode($ret, true) ?: [];
    }
}
