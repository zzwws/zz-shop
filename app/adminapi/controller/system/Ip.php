<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemIp;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\service\IpService;

/**
 * IP白名单（vben端）
 *
 * @ControllerAnnotation(title="IP白名单")
 */
class Ip extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemIp();
    }

    /**
     * IP白名单列表
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['time'])) {
            $time = explode(' - ', $param['search']['time']);
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }

        if (!empty($param['search']['ip'])) {
            $where[] = ['ip', 'like', '%' . $param['search']['ip'] . '%'];
        }

        if (!empty($param['search']['remarks'])) {
            $where[] = ['remarks', 'like', '%' . $param['search']['remarks'] . '%'];
        }

        $data = $this->model->buildTableParames($param, $where);

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 添加白名单：先校验IP规则格式（单IP/通配符/CIDR），再查重，成功后清白名单缓存
     */
    /** @NodeAnotation(title="添加") */
    public function add()
    {
        $param = input('post.');

        // 校验IP规则格式（单IP/通配符/CIDR）
        $check = IpService::checkFormat($param['ip']);
        if ($check !== true) {
            $this->fail($check);
        }

        $ip = trim($param['ip']);
        $user = $this->model->field('id')->where('ip', $ip)->find();
        if ($user) {
            add_log('添加IP白名单失败，原因：IP已存在，IP：' . $ip);
            $this->fail('该IP已存在');
        }

        $data = [
            'ip' => $ip,
            'status' => $param['status'],
            'remarks' => $param['remarks'],
        ];
        $res = $this->model->save($data);
        if ($res) {
            cache('zz_ip_white', null);
            add_log('添加IP白名单成功，IP：' . $ip);
            $this->ok('', '添加成功');
        } else {
            add_log('添加IP白名单失败，IP：' . $ip);
            $this->fail('添加失败');
        }
    }

    /**
     * 编辑白名单：GET返回原始记录（表单回显），POST保存（格式/查重校验同添加，成功后清白名单缓存）
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 编辑回显：返回原始记录（vben表单用）
            $row = $this->model->find(input('id'));
            if (!$row) {
                $this->fail('获取失败');
            }
            $this->ok(['row' => $row->toArray()]);
        }

        $param = input('post.');

        // 校验IP规则格式（单IP/通配符/CIDR）
        $check = IpService::checkFormat($param['ip']);
        if ($check !== true) {
            $this->fail($check);
        }

        $ip = trim($param['ip']);
        $user = $this->model->field('id')->where('ip', $ip)->where('id', '<>', $param['id'])->find();
        if ($user) {
            add_log('修改IP白名单失败，原因：IP已存在，IP：' . $ip);
            $this->fail('该IP已存在');
        }

        $data = [
            'ip' => $ip,
            'status' => $param['status'],
            'remarks' => $param['remarks'],
        ];
        $res = $this->saveExisting('id', $param['id'], $data);
        if ($res) {
            cache('zz_ip_white', null);
            add_log('修改IP白名单成功，IP：' . $ip);
            $this->ok('', '修改成功');
        } else {
            add_log('修改IP白名单失败，IP：' . $ip);
            $this->fail('修改失败');
        }
    }

    /**
     * 删除（id支持批量）：成功后清白名单缓存
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $ip = $this->model->getFieldData('ip', $param['id']);
        $res = $this->model->where('id', 'in', $param['id'])->delete();
        if ($res) {
            cache('zz_ip_white', null);
            add_log('删除IP白名单成功，IP：' . $ip);
            $this->ok('', '删除成功');
        } else {
            add_log('删除IP白名单失败，IP：' . $ip);
            $this->fail('删除失败');
        }
    }

    /**
     * 状态切换：成功后清白名单缓存（停用规则立即退出白名单）
     */
    /** @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        $ip = $this->model->getFieldData('ip', $param['id']);
        $res = $this->saveExisting('id', $param['id'], ['status' => $param['status']]);
        if ($res) {
            cache('zz_ip_white', null);
            add_log('修改IP白名单状态成功，IP：' . $ip);
            $this->ok('', '修改成功');
        } else {
            add_log('修改IP白名单状态失败，IP：' . $ip);
            $this->fail('修改失败');
        }
    }
}
