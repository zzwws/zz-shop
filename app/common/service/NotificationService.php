<?php

namespace app\common\service;

use InvalidArgumentException;
use think\facade\Db;

/** 面向每个收件人保存独立收件箱，业务方无需维护已读状态。 */
class NotificationService
{
    /**
     * 发送通知；收件人由可信业务代码明确指定，不提供面向前端的发送接口。
     * @param int|int[] $recipients 管理员ID或ID数组
     * @return int 写入的收件人数
     */
    public static function send($recipients, string $type, string $title, string $content, string $url = ''): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$recipients), static fn($id) => $id > 0)));
        if (!$ids || $type === '' || mb_strlen($type) > 32 || $title === '' || mb_strlen($title) > 150 || mb_strlen($url) > 2048 || !self::isSafeUrl($url)) {
            throw new InvalidArgumentException('通知参数不合法');
        }
        $time = time();
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['user_id' => $id, 'type' => $type, 'title' => $title, 'content' => $content, 'url' => $url, 'is_read' => 0, 'create_time' => $time];
        }
        return Db::name('system_notification')->insertAll($rows);
    }

    /** 仅接受站内绝对路径或完整HTTP(S)地址，拒绝协议相对地址及控制字符。 */
    public static function isSafeUrl(string $url): bool
    {
        if ($url === '') {
            return true;
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        if ($url[0] === '/') {
            return !str_starts_with($url, '//');
        }
        return (bool)preg_match('~^https?://[^/?#]+(?:[/?#]|$)~i', $url) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
}
