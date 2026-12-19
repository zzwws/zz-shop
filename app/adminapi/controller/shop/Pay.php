<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\model\ShopPay;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/** @ControllerAnnotation(title="支付方式") */
class Pay extends CommonController
{
    /** 余额支付的系统保留 ID。 */
    const BALANCE_ID = 1;

    /** 初始化支付模型。 */
    public function __construct()
    {
        $this->model = new ShopPay();
    }

    /** 支付列表不返回渠道配置和密钥。 @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $fields = 'id,name,code,type,icon,channel,cost,cost_type,min_amount,max_amount,status,sort,create_time,update_time';
        $data = $this->model->buildTableParames($param, [], '', [], ['field', $fields]);
        foreach ($data['data'] as &$row) {
            $row['type_text'] = intval($row['type']) === 0 ? '余额' : '易支付协议';
            $row['channel_text'] = ['alipay' => '支付宝', 'wxpay' => '微信支付', 'qqpay' => 'QQ钱包'][$row['channel']] ?? $row['channel'];
            $row['cost_text'] = intval($row['cost_type']) === 1 ? $row['cost'] . '%' : '¥' . $row['cost'];
            // 列表直接展示图标缩略图，路径转可访问地址
            $row['icon_url'] = $row['icon'] ? zz_file_url($row['icon']) : '';
        }
        unset($row);
        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /** 新增在线支付方式。 @NodeAnotation(title="添加") */
    public function add()
    {
        $data = $this->buildData(input('post.'));
        if (!$this->model->save($data)) $this->fail('添加失败');
        // 图标标记为已使用，避免被定时任务当未使用文件清理。
        \app\common\service\UploadService::markUsed($data['icon']);
        add_log('添加支付方式：' . $data['name']);
        $this->ok('', '添加成功');
    }

    /** 编辑支付方式，回显不泄露密钥，留空时沿用原密钥。 @NodeAnotation(title="编辑") */
    public function edit()
    {
        $row = $this->model->field('id,name,code,type,icon,config,channel,cost,cost_type,min_amount,max_amount,status,sort,create_time,update_time')->find(intval(input('id')));
        if (!$row) $this->fail('支付方式不存在');
        $config = is_array($row['config'] ?? null) ? $row['config'] : (array)json_decode((string)$row['config'], true);
        if (request()->isGet()) {
            $data = $row->toArray();
            unset($data['config']);
            $this->ok(['row' => $data, 'config' => ['api_url' => $config['api_url'] ?? '', 'pid' => $config['pid'] ?? '', 'has_key' => !empty($config['key'])]]);
        }
        $param = input('post.');
        if (empty($param['config_key'])) $param['config_key'] = $config['key'] ?? '';
        // 余额支付同样要求图标：未上传时保留原值并按必选拦截，保证前台支付选项始终有图标可用
        $icon = zz_safe_file_path($param['icon'] ?? '');
        if ($icon === '' && (string)$row['icon'] === '') $this->fail('请上传支付图标');
        $data = intval($row['type']) === 0
            ? ['name' => $row['name'], 'icon' => $icon !== '' ? $icon : $row['icon'], 'sort' => intval($param['sort'] ?? $row['sort']), 'status' => intval($param['status'] ?? $row['status'])]
            : $this->buildData($param, intval($row['id']));
        if ($row->save($data) === false) $this->fail('修改失败');
        // 新上传的图标同样要标记已使用（与商品封面同一规则）。
        if (!empty($data['icon'])) \app\common\service\UploadService::markUsed($data['icon']);
        add_log('编辑支付方式：' . $row['name']);
        $this->ok('', '修改成功');
    }

    /** 删除支付方式，保留系统余额支付。 @NodeAnotation(title="删除")
     * TODO 增加引用计数提示：存在未支付订单引用时阻止删除。
     */
    public function del()
    {
        $param = input('post.');
        $ids = is_array($param['id'] ?? null) ? $param['id'] : [$param['id'] ?? 0];
        if (in_array(self::BALANCE_ID, array_map('intval', $ids))) $this->fail('余额支付为系统内置方式，不可删除');
        if (!$this->model->where('id', 'in', $ids)->delete()) $this->fail('删除失败');
        add_log('删除支付方式，ID：' . implode(',', $ids));
        $this->ok('', '删除成功');
    }

    /** 启用或停用支付方式。 @NodeAnotation(title="状态") */
    public function status()
    {
        $param = input('post.');
        if (!$this->saveExisting('id', intval($param['id'] ?? 0), ['status' => intval($param['status'] ?? 0)])) $this->fail('修改失败');
        $this->ok('', '修改成功');
    }

    /** 修改支付方式排序。 @NodeAnotation(title="排序") */
    public function sort()
    {
        $param = input('post.');
        if (!$this->saveExisting('id', intval($param['id'] ?? 0), ['sort' => intval($param['value'] ?? 0)])) $this->fail('修改失败');
        $this->ok('', '修改成功');
    }

    /** 校验并组装易支付渠道配置。 */
    protected function buildData(array $param, int $excludeId = 0): array
    {
        $name = trim((string)($param['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 32) $this->fail('请填写支付名称（32字以内）');
        $type = intval($param['type'] ?? 1);
        // 图标随支付方式一并展示给买家（前台支付选项的标识），必须上传；路径净化防注入img属性
        $icon = zz_safe_file_path($param['icon'] ?? '');
        if ($icon === '') $this->fail('请上传支付图标');
        $config = [];
        $channel = 'alipay';
        $code = '';
        if ($type === 1) {
            $code = strtolower(trim((string)($param['code'] ?? '')));
            if (!preg_match('/^[a-z0-9_]{2,32}$/', $code)) $this->fail('支付代码为2-32位小写字母、数字或下划线');
            $dup = $this->model->where('code', $code);
            if ($excludeId > 0) $dup = $dup->where('id', '<>', $excludeId);
            if ($dup->count()) $this->fail('支付代码已被使用');
            $config = ['api_url' => rtrim(trim((string)($param['config_api_url'] ?? '')), '/'), 'pid' => trim((string)($param['config_pid'] ?? '')), 'key' => trim((string)($param['config_key'] ?? ''))];
            if ($config['api_url'] === '' || $config['pid'] === '' || $config['key'] === '') $this->fail('易支付网关地址、商户ID（PID）、商户密钥（KEY）均必填');
            if (!preg_match('#^https?://#i', $config['api_url'])) $this->fail('网关地址须以 http(s):// 开头');
            $channel = in_array($param['channel'] ?? '', ['alipay', 'wxpay', 'qqpay']) ? $param['channel'] : 'alipay';
        }
        return ['name' => $name, 'code' => $code, 'type' => $type, 'channel' => $channel, 'icon' => $icon,
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'cost' => sprintf('%.3f', floatval($param['cost'] ?? 0)),
            'cost_type' => intval($param['cost_type'] ?? 0), 'min_amount' => sprintf('%.2f', floatval($param['min_amount'] ?? 0)),
            'max_amount' => sprintf('%.2f', floatval($param['max_amount'] ?? 0)), 'sort' => intval($param['sort'] ?? 0), 'status' => intval($param['status'] ?? 1)];
    }
}
