<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemLog;
use app\common\model\SystemUser;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;
use app\common\service\IpService;

/**
 * 日志管理（vben端）
 * 响应改用vben分页与API格式
 *
 * @ControllerAnnotation(title="日志管理")
 */
class Log extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemLog();
    }

    /**
     * 日志列表（数据权限：非超管仅可见自身范围内账号的日志）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        // 数据权限：非超管仅可见自身范围内账号的日志（uid=0系统/uid=-1游客日志仅超管可见），
        // uid搜索条件与之AND叠加，超范围uid检索自然查不到数据
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
            $where[] = ['uid', 'in', $this->model->getScopeUids()];
        }

        if (!empty($param['search']['time'])) {
            $time = explode(' - ', $param['search']['time']);
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }

        if (isset($param['search']['uid']) && $param['search']['uid'] != '') {
            $where[] = ['uid', '=', $param['search']['uid']];
        }

        if (!empty($param['search']['content'])) {
            $where[] = ['content', 'like', '%' . $param['search']['content'] . '%'];
        }

        if (!empty($param['search']['ip'])) {
            // IP搜索：IPv4转数字精确匹配ip字段，IPv6精确匹配ip_v6字段，其余按IPv6模糊匹配
            $ipKw = trim($param['search']['ip']);
            if (filter_var($ipKw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $where[] = ['ip', '=', sprintf('%u', ip2long($ipKw))];
            } else if (filter_var($ipKw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $where[] = ['ip_v6', '=', $ipKw];
            } else {
                $where[] = ['ip_v6', 'like', '%' . $ipKw . '%'];
            }
        }

        if (!empty($param['search']['title'])) {
            $where[] = ['title', 'like', '%' . $param['search']['title'] . '%'];
        }

        if (!empty($param['search']['route_url'])) {
            $where[] = ['route_url', 'like', '%' . $param['search']['route_url'] . '%'];
        }

        // 指定字段查询，排除请求数据、回调数据等大字段
        $data = $this->model->buildTableParames($param, $where, '', [], [['field', 'id,uid,content,title,ip,ip_v6,region,isp,os,browser,equipment,route_type,route_url,create_time']]);
        $username = [];
        $parsed = [];
        $updateRegion = [];
        foreach ($data['data'] as &$v) {
            if ($v['uid'] == 0) {
                $v['username'] = 'system';
            } else if ($v['uid'] == -1) {
                $v['username'] = 'tourist';
            } else {
                if (empty($username[$v['uid']])) {
                    $v['username'] = SystemUser::where('id', $v['uid'])->value('username');
                    $username[$v['uid']] = $v['username'];
                } else {
                    $v['username'] = $username[$v['uid']];
                }
            }
            $v['ip'] = $v['ip_v6'] ?: long2ip($v['ip']);
            // 地区、运营商懒解析：同页同IP去重，解析结果回写库避免重复解析
            if (empty($v['region'])) {
                if (!isset($parsed[$v['ip']])) {
                    $parsed[$v['ip']] = IpService::region($v['ip']);
                }
                if ($parsed[$v['ip']]['region'] !== '') {
                    $v['region'] = $parsed[$v['ip']]['region'];
                    $v['isp'] = $parsed[$v['ip']]['isp'];
                    $updateRegion[] = ['id' => $v['id'], 'region' => $v['region'], 'isp' => $v['isp']];
                }
            }
        }
        unset($v);
        // 使用独立变量回写地区信息，避免覆盖列表循环的最后一行。
        foreach ($updateRegion as $regionUpdate) {
            $this->model->where('id', $regionUpdate['id'])->update([
                'region' => $regionUpdate['region'],
                'isp' => $regionUpdate['isp'],
            ]);
        }

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 日志详情（含请求/回调参数，数据权限同列表且更严格）
     */
    /** @NodeAnotation(title="详情") */
    public function detail()
    {
        $row = $this->model->field('id,uid,content,title,ip,ip_v6,region,isp,os,browser,equipment,route_type,route_url,request_data,callback_data,create_time')->find(input('id'));
        if (!$row) {
            $this->fail('获取失败');
        }
        // 数据权限：非超管仅可查看自身范围内账号的日志详情（含请求/回调参数，泄露面更大）
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE && !in_array(intval($row['uid']), $this->model->getScopeUids())) {
            $this->fail('当前数据不属于当前用户');
        }
        $data = $row->toArray();
        $data['ip'] = $data['ip_v6'] ?: long2ip($data['ip']);
        $data['username'] = SystemUser::where('id', $data['uid'])->value('username');
        $this->ok($data, '获取成功');
    }

    /**
     * 删除日志：支持按天数（7/30）批量清理与按id删除，非超管仅作用于自身范围内日志
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        // 数据权限：非超管的删除（按时间/按id）同样只作用于自身范围内日志
        $scoped = request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE;
        if (array_key_exists('time', $param)) {
            $days = filter_var($param['time'], FILTER_VALIDATE_INT);
            if (!in_array($days, [7, 30], true)) {
                $this->fail('清理天数不受支持');
            }
            $query = $this->model->where('create_time', '<=', strtotime('-' . $days . ' days'));
            if ($scoped) {
                $query->where('uid', 'in', $this->model->getScopeUids());
            }
            // delete 返回 0 表示没有匹配日志，属于成功清理而不是数据库错误。
            $deleted = $query->delete();
            $this->ok(['deleted' => (int)$deleted], '清理完成，共删除 ' . (int)$deleted . ' 条');
        }
        if (empty($param['id'])) {
            $this->fail('请选择要删除的日志');
        }
        // 按id删除：非超管逐条校验归属，防止越权清理他人操作痕迹
        if ($scoped) {
            $own = $this->model->getScopeUids();
            $rows = $this->model->field('id,uid')->where('id', 'in', $param['id'])->select();
            foreach ($rows as $v) {
                if (!in_array(intval($v['uid']), $own)) {
                    $this->fail('当前数据不属于当前用户');
                }
            }
        }
        $res = $this->model->where('id', 'in', $param['id'])->delete();
        if ($res) {
            $this->ok('', '删除成功');
        } else {
            $this->fail('删除失败');
        }
    }
}
