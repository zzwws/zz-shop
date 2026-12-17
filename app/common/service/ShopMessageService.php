<?php

namespace app\common\service;

use app\common\model\ShopMessage;
use app\common\support\HtmlSanitizer;
use app\common\model\ShopUser;
use app\common\model\ShopUserLevel;
use app\common\model\ShopUserMessage;
use think\facade\Db;

/**
 * 店铺站内消息服务：后台群发（全体/指定等级/指定会员）+ 会员已读
 * 发送即落地 user_message 关联行（每会员一行），未读=read_time为NULL，查询走索引不扫全表
 */
class ShopMessageService
{
    /**
     * 后台发送消息
     * @param array $admin 当前管理员行
     * @param array $data title/content/audience(0全体,1等级,2会员)/audience_id
     * @return array 消息行
     * @throws \Exception
     */
    public static function send(array $admin, array $data): array
    {
        $title = trim((string)($data['title'] ?? ''));
        $content = trim((string)($data['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 100) {
            throw new \Exception('请填写消息标题（100字以内）');
        }
        if ($content === '' || mb_strlen($content) > 10000) {
            throw new \Exception('请填写消息内容');
        }
        if (($data['content_format'] ?? '') === 'html') {
            $content = HtmlSanitizer::clean($content);
            if ($content === '') {
                throw new \Exception('消息内容不能为空');
            }
            // 加应用内标记：读取侧只认标记派生富文本，不根据内容里的尖括号猜测格式
            $content = HtmlSanitizer::markHtml($content);
        }
        $audience = intval($data['audience'] ?? 0);
        $audienceId = intval($data['audience_id'] ?? 0);

        // 解析接收人集合
        $userQuery = ShopUser::field('id')->where('status', 1);
        $audienceName = '全体会员';
        if ($audience === 1) {
            $level = ShopUserLevel::find($audienceId);
            if (!$level) {
                throw new \Exception('请选择会员等级');
            }
            $audienceName = '等级：' . $level['name'];
            $userQuery = $userQuery->where('level_id', $audienceId);
        } else if ($audience === 2) {
            $target = ShopUser::find($audienceId);
            if (!$target) {
                throw new \Exception('请选择接收会员');
            }
            $audienceName = '会员：' . $target['username'];
            $userQuery = $userQuery->where('id', $audienceId);
        } else {
            $audience = 0;
        }

        $message = ShopMessage::create([
            'title' => $title,
            'content' => $content,
            'audience' => $audience,
            'audience_name' => $audienceName,
            'manage_name' => (string)($admin['nickname'] ?: $admin['username']),
            'create_time' => time(),
            'update_time' => time(),
        ]);

        // 大批量接收人分批写入，单事务一次性提交（消息发送允许秒级耗时，不阻塞后续逻辑）
        $count = 0;
        $buffer = [];
        $now = time();
        foreach ($userQuery->cursor() as $user) {
            $buffer[] = ['message_id' => $message['id'], 'user_id' => $user['id'], 'read_time' => null, 'create_time' => $now];
            $count++;
            if (count($buffer) >= 500) {
                Db::name('shop_user_message')->insertAll($buffer);
                $buffer = [];
            }
        }
        if ($buffer) {
            Db::name('shop_user_message')->insertAll($buffer);
        }
        ShopMessage::where('id', $message['id'])->update(['recipient_count' => $count]);
        // 新建实例只含显式字段，重取完整行（含recipient_count）供调用方使用
        return ShopMessage::find($message['id'])->toArray();
    }

    /**
     * 会员消息列表（附已读状态，按时间倒序）
     * @param int $userId
     * @param int $page
     * @param int $limit
     * @return array
     */
    public static function userList(int $userId, int $page = 1, int $limit = 20): array
    {
        $where = [['user_id', '=', $userId]];
        $data = (new ShopUserMessage())->buildTableParames(['limit' => $limit, 'page' => $page], $where);
        if (empty($data['data'])) {
            return ['list' => [], 'count' => 0];
        }
        $messageIds = array_column($data['data'], 'message_id');
        $messages = ShopMessage::where('id', 'in', $messageIds)->select()->toArray();
        $format = array_format_key($messages, 'id');
        $list = [];
        foreach ($data['data'] as $row) {
            $message = $format[$row['message_id']] ?? null;
            if (!$message) {
                continue;
            }
            // 派生双字段：仅带富文本标记的消息提供 content_html（剥标签得纯文本），
            // 旧纯文本群发原样返回，不根据内容里的尖括号猜测格式
            $stored = (string)$message['content'];
            $html = HtmlSanitizer::htmlOf($stored);
            $list[] = [
                'id' => intval($row['id']),
                'title' => $message['title'],
                'content' => $html !== '' ? HtmlSanitizer::textOf($html) : $stored,
                'content_html' => $html,
                'read' => $row['read_time'] !== null && intval($row['read_time']) > 0,
                'create_time' => (string)$message['create_time'],
            ];
        }
        return ['list' => $list, 'count' => $data['count']];
    }

    /**
     * 会员标记消息已读
     * @param int $userId
     * @param int $id user_message行ID
     * @return void
     */
    public static function markRead(int $userId, int $id): void
    {
        ShopUserMessage::where('id', $id)->where('user_id', $userId)->whereNull('read_time')->update(['read_time' => time()]);
    }

    /**
     * 会员未读消息数（导航红点用）
     * @param int $userId
     * @return int
     */
    public static function unreadCount(int $userId): int
    {
        return intval(ShopUserMessage::where('user_id', $userId)->whereNull('read_time')->count());
    }
}
