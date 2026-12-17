<?php

namespace app\common\service;

use app\common\model\ShopTicket;
use app\common\model\ShopTicketMessage;
use app\common\support\HtmlSanitizer;

/**
 * 店铺工单服务：会员建单/回复、客服回复/关单，未读数双向维护
 * 状态机：0待客服（用户最后发言） 1待用户（客服最后发言） 2已解决 3已关闭
 */
class ShopTicketService
{
    /**
     * 会员创建工单
     * @param array $user 会员行
     * @param array $data type/priority/title/content/order_trade_no(选填)
     * @return array 工单行
     * @throws \Exception
     */
    public static function create(array $user, array $data): array
    {
        $title = trim((string)($data['title'] ?? ''));
        $content = trim((string)($data['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 100) {
            throw new \Exception('请填写工单标题（100字以内）');
        }
        if ($content === '' || mb_strlen($content) > 3000) {
            throw new \Exception('请填写工单内容（3000字以内）');
        }
        $type = in_array(intval($data['type'] ?? 0), [0, 1]) ? intval($data['type']) : 0;
        $priority = in_array(intval($data['priority'] ?? 1), [0, 1, 2]) ? intval($data['priority']) : 1;
        $orderTradeNo = trim((string)($data['order_trade_no'] ?? ''));

        // 会员建单固定纯文本：会员输入绝不当富文本解析
        $ticket = ShopTicket::create([
            'ticket_no' => ShopService::ticketNo(),
            'user_id' => intval($user['id']),
            'username' => $user['username'],
            'type' => $type,
            'priority' => $priority,
            'status' => 0,
            'title' => $title,
            'order_trade_no' => mb_substr($orderTradeNo, 0, 18),
            // 会员内容固定纯文本：摘要只折叠空白，不调用 strip_tags（否则“价格 <100 元”会被吞掉半句）
            'last_content' => HtmlSanitizer::summary($content, false, 255),
            'last_sender' => 0,
            'last_time' => time(),
            'user_unread' => 0,
            'manage_unread' => 1,
            'create_time' => time(),
            'update_time' => time(),
        ]);
        // 会员建单固定纯文本：content_format 不对会员开放，会员输入绝不当富文本解析
        ShopTicketMessage::create([
            'ticket_id' => $ticket['id'],
            'sender' => 0,
            'sender_name' => $user['username'],
            'content' => $content,
            'create_time' => time(),
        ]);
        return $ticket->toArray();
    }

    /**
     * 用户侧取详情（打开即清零用户未读）
     * @param array $user 会员行
     * @param int $ticketId 工单ID
     * @return array ['ticket'=>工单行, 'messages'=>消息列表]，无权限返回空数组
     */
    public static function userDetail(array $user, int $ticketId): array
    {
        $ticket = ShopTicket::where('id', $ticketId)->where('user_id', $user['id'])->find();
        if (!$ticket) {
            return [];
        }
        if (intval($ticket['user_unread']) > 0) {
            ShopTicket::where('id', $ticketId)->update(['user_unread' => 0]);
        }
        $messages = ShopTicketMessage::where('ticket_id', $ticketId)->order('id', 'asc')->select()->toArray();
        // 派生双字段：仅带富文本标记的客服消息提供 content_html（剥标签得纯文本），
        // 其余（会员明文、旧客服纯文本）一律原样返回，不根据内容里的尖括号猜测格式
        foreach ($messages as &$message) {
            $message['content_html'] = '';
            if (intval($message['sender']) === 1 && HtmlSanitizer::isHtml((string)$message['content'])) {
                $message['content_html'] = HtmlSanitizer::htmlOf((string)$message['content']);
                $message['content'] = HtmlSanitizer::textOf($message['content_html']);
            }
        }
        unset($message);
        return ['ticket' => $ticket->toArray(), 'messages' => $messages];
    }

    /**
     * 用户回复（工单须属于自己的未关闭工单）
     * @param array $user 会员行
     * @param int $ticketId 工单ID
     * @param string $content 内容
     * @throws \Exception
     */
    public static function userReply(array $user, int $ticketId, string $content): void
    {
        // 会员回复固定纯文本，不接受 content_format 覆盖
        self::reply($ticketId, 0, $user['username'], $content, $user['id'], 'text');
    }

    /**
     * 客服回复（后台）：清零客服未读，工单转待用户
     * @param int $ticketId 工单ID
     * @param string $content 内容
     * @param array $admin 当前管理员
     * @throws \Exception
     */
    public static function adminReply(int $ticketId, string $content, array $admin, string $contentFormat = 'text'): void
    {
        self::reply($ticketId, 1, (string)($admin['nickname'] ?: $admin['username']), $content, 0, $contentFormat);
    }

    /**
     * 回调统一实现：插消息 -> 更新摘要/未读/状态
     * @param int $ticketId 工单ID
     * @param int $sender 0用户 1客服
     * @param string $name 发言方名称
     * @param string $content 内容
     * @param int $userId 用户发言时的会员ID（归属校验用）
     * @throws \Exception
     */
    protected static function reply(int $ticketId, int $sender, string $name, string $content, int $userId = 0, string $contentFormat = 'text'): void
    {
        $content = trim($content);
        if ($content === '' || mb_strlen($content) > 3000) {
            throw new \Exception('请填写回复内容（3000字以内）');
        }
        // content_format 是后台新页面传入的应用自有标记：只有明确传 html 才按富文本清洗，
        // 会员侧与旧调用不传即按纯文本，会员输入绝不会被当成富文本解析（避免把尖括号当标签）
        $isHtml = $contentFormat === 'html' && $sender === 1;
        if ($isHtml) {
            $content = HtmlSanitizer::clean($content);
            if ($content === '') {
                throw new \Exception('回复内容不能为空');
            }
            // 加应用内标记：读取侧只认标记派生富文本，不猜测内容（会员回复即使传 html 也按纯文本）
            $content = HtmlSanitizer::markHtml($content);
        }
        $ticket = ShopTicket::lock(true)->find($ticketId);
        if (!$ticket) {
            throw new \Exception('工单不存在');
        }
        if ($sender === 0) {
            if (intval($ticket['user_id']) !== $userId) {
                throw new \Exception('工单不存在');
            }
            if (intval($ticket['status']) === 3) {
                throw new \Exception('工单已关闭，如仍有问题请重新提交');
            }
        } elseif (intval($ticket['status']) === 3) {
            throw new \Exception('工单已关闭');
        }
        ShopTicketMessage::create([
            'ticket_id' => $ticketId,
            'sender' => $sender,
            'sender_name' => mb_substr($name, 0, 32),
            'content' => $content,
            'create_time' => time(),
        ]);
        $update = [
            // 摘要不带标签：富文本回复剥标签派生，纯文本只折叠空白（来源由 $isHtml 确定，不做猜测）
            'last_content' => HtmlSanitizer::summary($isHtml ? HtmlSanitizer::htmlOf($content) : $content, $isHtml, 255),
            'last_sender' => $sender,
            'last_time' => time(),
            'update_time' => time(),
        ];
        if ($sender === 0) {
            // 用户回复：待客服，客服未读+1
            $update['status'] = 0;
            $update['manage_unread'] = intval($ticket['manage_unread']) + 1;
            $update['user_unread'] = 0;
        } else {
            // 客服回复：待用户，用户未读+1；此前状态为待客服则转待用户，已解决/关闭保持原状
            $update['user_unread'] = intval($ticket['user_unread']) + 1;
            $update['manage_unread'] = 0;
            if (intval($ticket['status']) === 0) {
                $update['status'] = 1;
            }
        }
        ShopTicket::where('id', $ticketId)->update($update);
    }

    /**
     * 用户侧关闭工单（仅自己的工单）
     * @param array $user 会员行
     * @param int $ticketId 工单ID
     * @throws \Exception
     */
    public static function userClose(array $user, int $ticketId): void
    {
        $ticket = ShopTicket::where('id', $ticketId)->where('user_id', $user['id'])->find();
        if (!$ticket) {
            throw new \Exception('工单不存在');
        }
        ShopTicket::where('id', $ticketId)->update(['status' => 3, 'update_time' => time()]);
    }

    /**
     * 会员未读工单数（导航红点用）
     * @param int $userId
     * @return int
     */
    public static function userUnreadCount(int $userId): int
    {
        return intval(ShopTicket::where('user_id', $userId)->where('user_unread', '>', 0)->count());
    }
}
