<?php

namespace app\common\service;

use think\facade\Cache;

/** 官网公告与站内通知分离；接口地址仅由服务端配置，默认不请求外部服务。 */
class OfficialNoticeService
{
    private const CACHE_SECONDS = 600;
    private const MAX_BYTES = 65536;

    /** 获取公告并缓存成功或失败状态，避免官网故障时每次打开控制台都重试。 */
    public static function get(string $url, ?callable $http = null): array
    {
        if ($url === '') return ['status' => 'unconfigured', 'notices' => []];
        $parts = parse_url($url);
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return ['status' => 'unconfigured', 'notices' => []];
        }
        $key = 'official_notices_' . hash('sha256', $url);
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;
        try {
            $body = $http ? $http($url) : self::fetch($url);
            if (!is_string($body) || strlen($body) > self::MAX_BYTES) throw new \RuntimeException('公告响应过大');
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            // TODO: 官网公告接口正式发布后，按实际协议调整字段映射及详情展示。
            if (!is_array($data) || !isset($data['notices']) || !is_array($data['notices'])
                || !array_is_list($data['notices']) || count($data['notices']) > 100) {
                throw new \RuntimeException('公告格式错误');
            }
            $notices = [];
            foreach ($data['notices'] as $item) {
                if (!is_array($item) || !is_string($item['title'] ?? null)
                    || trim($item['title']) === '' || strlen($item['title']) > 512
                    || !is_string($item['date'] ?? null) || strlen($item['date']) > 64) {
                    throw new \RuntimeException('公告内容格式错误');
                }
                $notices[] = ['title' => $item['title'], 'date' => $item['date']];
            }
            $result = ['status' => 'ok', 'notices' => array_slice($notices, 0, 5)];
        } catch (\Throwable $error) {
            $result = ['status' => 'failed', 'notices' => []];
        }
        Cache::set($key, $result, self::CACHE_SECONDS);
        return $result;
    }

    /** 限制响应大小及超时，不转发用户请求头、不跟随重定向。 */
    private static function fetch(string $url): string
    {
        if (!function_exists('curl_init')) throw new \RuntimeException('缺少 cURL 扩展');
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
                throw new \RuntimeException('公告请求失败');
            }
        } finally {
            curl_close($curl);
        }
        return $body;
    }
}
