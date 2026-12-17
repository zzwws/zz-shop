<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\model\ShopTicket;
use app\common\support\HtmlSanitizer;
use app\common\service\ShopTicketService;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/**
 * @ControllerAnnotation(title="工单管理")
 */
class Ticket extends CommonController
{
    /** 初始化业务模型。 */
    public function __construct()
    {
        $this->model = new ShopTicket();
    }

    /**
     * 工单列表
     
     * @NodeAnotation(title="列表", auth=true)
     */
    public function index()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $param['page'] = max(1, intval($param['page'] ?? 1));
            $param['limit'] = max(1, min(100, intval($param['pageSize'] ?? $param['limit'] ?? 20)));
            $where = [];
            if (!empty($param['search']['ticket_no'])) {
                $where[] = ['ticket_no', 'like', '%' . trim($param['search']['ticket_no']) . '%'];
            }
            if (!empty($param['search']['username'])) {
                $where[] = ['username', 'like', '%' . trim($param['search']['username']) . '%'];
            }
            if (isset($param['search']['status']) && $param['search']['status'] !== '') {
                $where[] = ['status', '=', intval($param['search']['status'])];
            }
            $data = $this->model->buildTableParames($param, $where, '', [], ['field', 'id,ticket_no,user_id,username,type,priority,status,title,order_trade_no,last_content,last_sender,last_time,user_unread,manage_unread,create_time,update_time']);
            foreach ($data['data'] as &$row) {
                $row['status_name'] = ['待客服处理', '等待用户回复', '已解决', '已关闭'][$row['status']] ?? $row['status'];
                $row['type_name'] = intval($row['type']) === 1 ? '售后' : '售前';
                $row['priority_name'] = ['低', '中', '高'][$row['priority']] ?? '中';
                $row['last_time_text'] = $row['last_time'] ? date('Y-m-d H:i:s', intval($row['last_time'])) : '-';
                $row['create_time_text'] = mb_substr((string)$row['create_time'], 0, 16);
            }
            unset($row);
            $this->ok(['items' => $data['data'], 'total' => $data['count']]);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 工单详情（对话视图 + 回复）
     
     * @NodeAnotation(title="详情", auth=true)
     */
    public function detail()
    {
        $row = $this->model->field('id,ticket_no,user_id,username,type,priority,status,title,order_trade_no,last_content,last_sender,last_time,user_unread,manage_unread,create_time,update_time')->find(input('id'));
        if (!$row) {
            $this->fail('工单不存在');
        }
        // 打开详情即清零客服侧未读
        if (intval($row['manage_unread']) > 0) {
            ShopTicket::where('id', $row['id'])->update(['manage_unread' => 0]);
        }
        $messages = (new \app\common\model\ShopTicketMessage())->field('id,ticket_id,sender,sender_name,content,create_time')->where('ticket_id', $row['id'])->order('id', 'asc')->select()->toArray();
        $row['manage_unread'] = 0;
        // 派生双字段：仅带富文本标记的客服消息提供 content_html，其余原样返回（不猜测内容格式）
        foreach ($messages as &$message) {
            $message['content_html'] = '';
            if (intval($message['sender']) === 1 && HtmlSanitizer::isHtml((string)$message['content'])) {
                $message['content_html'] = HtmlSanitizer::htmlOf((string)$message['content']);
                $message['content'] = HtmlSanitizer::textOf($message['content_html']);
            }
        }
        unset($message);
        $this->ok(['row' => $row, 'messages' => $messages]);
    }

    /**
     * 客服回复
     
     * @NodeAnotation(title="回复", auth=true)
     */
    public function reply()
    {
        if (request()->isPost()) {
            $param = input('post.');
            try {
                // 新页面额外传 content_format=html 才按富文本保存；不传按纯文本（旧调用兼容）
                ShopTicketService::adminReply(intval($param['id']), (string)($param['content'] ?? ''), request()->userInfo, (string)($param['content_format'] ?? 'text'));
            } catch (\Throwable $e) {
                $this->fail($e->getMessage());
            }
            add_log('回复工单，ID：' . $param['id']);
            $this->ok(null, '回复成功');
        }
    }

    /**
     * 关闭工单
     
     * @NodeAnotation(title="关闭工单", auth=true)
     */
    public function close()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $res = $this->model->where('id', intval($param['id']))->save(['status' => 3, 'update_time' => time()]);
            if ($res !== false) {
                add_log('关闭工单，ID：' . $param['id']);
                $this->ok(null, '工单已关闭');
            }
            $this->fail('操作失败');
        }
    }

    /**
     * 删除工单（连同消息）
     
     * @NodeAnotation(title="删除", auth=true)
     */
    public function del()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
            // 消息与主单同事务删除，避免中途失败留下不完整工单。
            try {
                $res = \think\facade\Db::transaction(function () use ($ids) {
                    (new \app\common\model\ShopTicketMessage())->where('ticket_id', 'in', $ids)->delete();
                    return $this->model->where('id', 'in', $ids)->delete();
                });
            } catch (\Throwable $e) {
                $this->fail('删除失败，请重试');
            }
            if ($res) {
                add_log('删除工单，ID：' . implode(',', $ids));
                $this->ok(null, '删除成功');
            }
            $this->fail('删除失败');
        }
    }
}
