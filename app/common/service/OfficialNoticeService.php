<?php

namespace app\common\service;

use think\facade\Cache;

/**
 * 官网公告与站内通知分离。
 * 公告接口由官方固定提供，不走用户配置，避免站点被改成任意地址；
 * 公告标题允许官网标记颜色与加粗，但只按白名单解析为文本片段，不直接输出 HTML。
 */
class OfficialNoticeService
{
    private const CACHE_SECONDS = 600;
    private const MAX_BYTES = 65536;
    private const MAX_SEGMENTS = 60;
    private const SOURCE_URL = 'https://www.zzwws.cn/api.php?q=zz-shop';

    /** 只接受十六进制、rgb()/rgba() 与 CSS 颜色名，其余声明一律忽略。 */
    private const COLOR_PATTERN = '/\A(?:#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})'
        . '|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)'
        . '|[a-z]{3,20})\z/i';

    /** 获取公告并缓存成功或失败状态，避免官网故障时每次打开控制台都重试。 */
    public static function get(?callable $http = null): array
    {
        // 片段结构升级后换键名，避免旧缓存缺少样式字段导致首屏渲染异常。
        $key = 'official_notices_v2_' . hash('sha256', self::SOURCE_URL);
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;
        try {
            $body = $http ? $http(self::SOURCE_URL) : self::fetch(self::SOURCE_URL);
            if (!is_string($body) || strlen($body) > self::MAX_BYTES) throw new \RuntimeException('公告响应过大');
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            // 官网接口约定：{code:0, msg, data:[{title, url, create_time, status}]}。
            if (!is_array($data) || ($data['code'] ?? null) !== 0 || !isset($data['data'])
                || !is_array($data['data']) || !array_is_list($data['data']) || count($data['data']) > 100) {
                throw new \RuntimeException('公告格式错误');
            }
            $notices = [];
            foreach ($data['data'] as $item) {
                if (!is_array($item) || !is_scalar($item['title'] ?? null)
                    || !is_scalar($item['create_time'] ?? null)
                    || !preg_match('/\A\d{4}-\d{2}-\d{2}/', trim((string)$item['create_time']))) {
                    throw new \RuntimeException('公告内容格式错误');
                }
                $segments = self::parseTitle((string)$item['title']);
                $title = implode('', array_column($segments, 'text'));
                if ($title === '' || mb_strlen($title) > 200) throw new \RuntimeException('公告内容格式错误');
                if ((int)($item['status'] ?? 1) !== 1) continue;
                $link = trim((string)($item['url'] ?? ''));
                if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL)
                    || !in_array(strtolower((string)parse_url($link, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                    $link = '';
                }
                $createdAt = trim((string)$item['create_time']);
                $notices[] = [
                    'title' => $title, 'segments' => $segments, 'date' => substr($createdAt, 0, 10),
                    'url' => $link, 'sort' => $createdAt,
                ];
            }
            // 官网按发布时间正序返回，控制台优先展示最近公告；sort 仅用于排序，不对外返回。
            usort($notices, static fn ($a, $b) => strcmp($b['sort'], $a['sort']));
            $notices = array_map(static fn ($notice) => [
                'title' => $notice['title'], 'segments' => $notice['segments'],
                'date' => $notice['date'], 'url' => $notice['url'],
            ], $notices);
            $result = ['status' => 'ok', 'notices' => array_slice($notices, 0, 5)];
        } catch (\Throwable $error) {
            $result = ['status' => 'failed', 'notices' => []];
        }
        Cache::set($key, $result, self::CACHE_SECONDS);
        return $result;
    }

    /**
     * 把官网标题拆成纯文本片段：保留颜色、加粗、斜体、下划线，
     * 其余标签与样式丢弃；DOM 不可用或结构异常时退回整段纯文本。
     */
    private static function parseTitle(string $html): array
    {
        $plain = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(
            strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'
        )));
        if ($plain === '' || !class_exists(\DOMDocument::class)) return self::plainSegments($plain);
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            // 显式声明 UTF-8，避免中文片段被当作 Latin-1 解析。
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        } catch (\Throwable $error) {
            $loaded = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $wrapper = $loaded ? $document->getElementsByTagName('div')->item(0) : null;
        if (!$wrapper) return self::plainSegments($plain);
        $segments = [];
        self::collectSegments($wrapper, [], $segments);
        if (!$segments || count($segments) > self::MAX_SEGMENTS) return self::plainSegments($plain);
        $result = [];
        foreach ($segments as $segment) {
            $result[] = [
                'text' => $segment['text'],
                'color' => $segment['style']['color'] ?? null,
                'bold' => !empty($segment['style']['bold']),
                'italic' => !empty($segment['style']['italic']),
                'underline' => !empty($segment['style']['underline']),
            ];
        }
        // 片段按块拼接，统一去掉首尾空白并丢弃空片段。
        $result[0]['text'] = ltrim($result[0]['text']);
        $result[count($result) - 1]['text'] = rtrim($result[count($result) - 1]['text']);
        return array_values(array_filter($result, static fn ($item) => $item['text'] !== ''));
    }

    /** 递归收集文本节点，样式沿父级继承；仅加粗、斜体、下划线、颜色会被保留。 */
    private static function collectSegments(\DOMNode $node, array $style, array &$segments): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $text = preg_replace('/\s+/u', ' ', $child->nodeValue);
                if (is_string($text) && $text !== '') self::appendSegment($segments, $text, $style);
                continue;
            }
            if (!($child instanceof \DOMElement)) continue;
            $tag = strtolower($child->nodeName);
            if (in_array($tag, ['script', 'style', 'template'], true)) continue;
            if ($tag === 'br') {
                self::appendSegment($segments, ' ', $style);
                continue;
            }
            $next = $style;
            if (in_array($tag, ['b', 'strong'], true)) $next['bold'] = true;
            if (in_array($tag, ['i', 'em'], true)) $next['italic'] = true;
            if ($tag === 'u') $next['underline'] = true;
            $color = self::parseColor($child->getAttribute('style'));
            if ($color === null && $tag === 'font') $color = self::parseColor('color:' . $child->getAttribute('color'));
            if ($color !== null) $next['color'] = $color;
            self::collectSegments($child, $next, $segments);
        }
    }

    /** 合并相邻同样式文本，避免官网标签零散导致片段过多。 */
    private static function appendSegment(array &$segments, string $text, array $style): void
    {
        $last = count($segments) - 1;
        if ($last >= 0 && $segments[$last]['style'] === $style) {
            $segments[$last]['text'] .= $text;
            return;
        }
        $segments[] = ['text' => $text, 'style' => $style];
    }

    /** 从内联样式中读取合法颜色，非法值按未设置处理，保证前端不被注入任意 CSS。 */
    private static function parseColor(string $style): ?string
    {
        if (!preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)/i', $style, $match)) return null;
        $value = trim($match[1]);
        return preg_match(self::COLOR_PATTERN, $value) ? $value : null;
    }

    /** 无样式兜底：整段文字按默认样式输出一个片段。 */
    private static function plainSegments(string $plain): array
    {
        if ($plain === '') return [];
        return [['text' => $plain, 'color' => null, 'bold' => false, 'italic' => false, 'underline' => false]];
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
