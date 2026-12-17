<?php

namespace app\common\service;

/** 获取并保存可信服务端配置来源的发布说明，不参与更新包安装。 */
class ReleaseInfoService
{
    private const MAX_BYTES = 262144;
    private const CACHE_SECONDS = 3600;

    /** 返回发布记录及检查状态；失败时保留缓存，但不据此判断最新版本。 */
    public static function info(string $current, bool $enabled, string $url, string $directory, ?callable $http = null): array
    {
        $cache = self::readCache($directory);
        $source = hash('sha256', $url);
        $fresh = $cache && $cache['source'] === $source && $cache['fetched_at'] <= time()
            && time() - $cache['fetched_at'] < self::CACHE_SECONDS;
        $state = 'disabled';
        if ($enabled) {
            $state = 'failed';
            if (self::validUrl($url)) {
                if ($fresh) {
                    $state = 'cached';
                } else {
                    try {
                        $body = $http ? $http($url) : self::fetch($url);
                        if (!is_string($body) || strlen($body) > self::MAX_BYTES) {
                            throw new \RuntimeException('发布信息响应过大');
                        }
                        $releases = self::validate(json_decode($body, true, 32, JSON_THROW_ON_ERROR));
                        $newCache = ['source' => $source, 'fetched_at' => time(), 'releases' => $releases];
                        self::writeCache($directory, $newCache);
                        $cache = $newCache;
                        $state = 'fresh';
                    } catch (\Throwable $error) {
                        // 失败时沿用旧缓存供阅读，不把旧数据当作当前检查结果。
                    }
                }
            } else {
                $state = 'unconfigured';
            }
        }
        $releases = $cache['releases'] ?? [];
        $status = in_array($state, ['fresh', 'cached'], true) && $releases
            ? (version_compare($releases[0]['version'], $current, '>') ? 'update' : 'latest')
            : 'unchecked';
        return ['currentVersion' => $current, 'status' => $status, 'releases' => $releases,
            'cacheStatus' => $state, 'cacheTime' => $cache['fetched_at'] ?? null];
    }

    /** 只允许服务端配置普通 HTTPS 地址，禁止凭据、片段和控制字符。 */
    private static function validUrl(string $url): bool
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    /** 通过受限 HTTPS 请求读取发布信息，不转发请求头或跟随跳转。 */
    private static function fetch(string $url): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('缺少 cURL 扩展');
        }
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
                throw new \RuntimeException('发布信息请求失败');
            }
        } finally {
            curl_close($curl);
        }
        return $body;
    }

    /** 整体校验接口及缓存，避免部分无效记录被误认为完整发布列表。 */
    private static function validate($data): array
    {
        if (!is_array($data) || !isset($data['releases']) || !is_array($data['releases'])
            || !array_is_list($data['releases']) || count($data['releases']) > 100) {
            throw new \RuntimeException('发布信息格式错误');
        }
        $result = [];
        $versions = [];
        foreach ($data['releases'] as $item) {
            if (!is_array($item) || !is_string($item['version'] ?? null) || strlen($item['version']) > 64
                || !preg_match('/\A[0-9]+(?:\.[0-9]+){0,3}\z/D', $item['version'])
                || !is_string($item['notes'] ?? null) || strlen($item['notes']) > 16384
                || isset($versions[$item['version']])) {
                throw new \RuntimeException('发布记录格式错误');
            }
            $versions[$item['version']] = true;
            $result[] = ['version' => $item['version'], 'notes' => $item['notes']];
        }
        usort($result, static fn ($a, $b) => version_compare($b['version'], $a['version']));
        return $result;
    }

    /** 本地缓存也按接口规则校验，避免损坏文件影响响应。 */
    private static function readCache(string $directory): ?array
    {
        $file = $directory . DIRECTORY_SEPARATOR . 'releases.json';
        $raw = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 4096);
        if ($raw === false || strlen($raw) >= self::MAX_BYTES + 4096) return null;
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !is_string($data['source'] ?? null)
                || !preg_match('/\A[0-9a-f]{64}\z/D', $data['source'])
                || !is_int($data['fetched_at'] ?? null) || $data['fetched_at'] < 0) return null;
            $data['releases'] = self::validate($data);
            return $data;
        } catch (\Throwable $error) {
            return null;
        }
    }

    /** 同目录临时文件写完整后原子替换，避免并发读取半截 JSON。 */
    private static function writeCache(string $directory, array $cache): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建缓存目录');
        }
        $temporary = tempnam($directory, 'release-');
        if ($temporary === false) throw new \RuntimeException('无法创建缓存文件');
        try {
            $json = json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                || !@rename($temporary, $directory . DIRECTORY_SEPARATOR . 'releases.json')) {
                throw new \RuntimeException('无法保存发布信息');
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }
}
