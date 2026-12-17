<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\support\HtmlSanitizer;
use app\common\model\ShopMessage;
use app\common\model\ShopUserLevel;
use app\common\service\ShopMessageService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/**
 * @ControllerAnnotation(title="消息群发")
 */
class Message extends CommonController
{
    public function __construct()
    {
        $this->model = new ShopMessage();
    }

    /**
     * 消息列表
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
            $param = input('post.');
            $where = [];
            if (!empty($param['search']['title'])) {
                $where[] = ['title', 'like', '%' . trim($param['search']['title']) . '%'];
            }
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', 'id,title,content,audience,audience_name,recipient_count,manage_name,create_time,update_time']);
            foreach ($data['data'] as &$row) {
                $row['audience_name_display'] = [0 => '全体会员', 1 => '按等级', 2 => '指定会员'][$row['audience']] ?? '-';
                $row['create_time_text'] = (string)$row['create_time'];
            // 派生双字段：仅带富文本标记的消息提供 content_html（剥标签得纯文本），旧纯文本原样返回
            $stored = (string)$row['content'];
            $html = HtmlSanitizer::htmlOf($stored);
            $row['content'] = $html !== '' ? HtmlSanitizer::textOf($html) : $stored;
            $row['content_html'] = $html;
            }
            unset($row);
            $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
        
    }

    /**
     * 发送消息（全体/指定等级/指定会员）
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
            $param = input('post.');
            try {
                $message = ShopMessageService::send(request()->userInfo, $param);
            } catch (\Throwable $e) {
                $this->fail($e->getMessage());
            }
            add_log('发送站内消息：' . $message['title'] . '，接收 ' . $message['recipient_count'] . ' 人');
            $this->ok('', '发送成功，接收 ' . $message['recipient_count'] . ' 人');
        
    }

    /**
     * 删除消息（连同会员已读关联）
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            (new \app\common\model\ShopUserMessage())->where('message_id', 'in', $ids)->delete();
            $res = $this->model->where('id', 'in', $ids)->delete();
            if ($res) {
                add_log('删除站内消息，ID：' . implode(',', $ids));
                $this->ok('', '删除成功');
            }
            $this->fail('删除失败');
        
    }
}
