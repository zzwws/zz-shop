<?php

namespace app\adminapi\controller\shop;

use app\common\controller\CommonController;
use app\common\model\ShopUserBill;
use app\common\model\ShopUser;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

/**
 * @ControllerAnnotation(title="账单管理")
 * 只读核对视图：流水由 changeBalance() 唯一入口产生，后台不提供编辑/删除，防资金记录被篡改
 */
class Bill extends CommonController
{
    /** 业务场景白名单（与 ShopUserService::changeBalance 调用方一一对应） */
    const SCENES = [
        'order' => '购买商品',
        'order_refund' => '购买退款',
        'recharge' => '余额充值',
        'gift' => '充值赠送',
        'commission' => '推广佣金',
        'withdraw' => '余额提现',
        'withdraw_refund' => '提现退回',
        'adjust' => '后台调整',
    ];

    /** 初始化业务模型。 */
    public function __construct()
    {
        $this->model = new ShopUserBill();
    }

    /**
     * 流水列表（联会员表展示用户名，数据权限不适用：shop表无admin uid字段）
     */
    public function index()
    {
        if (request()->isPost()) {
            $param = input('post.');
            $param['page'] = max(1, intval($param['page'] ?? 1));
            $param['limit'] = max(1, min(100, intval($param['pageSize'] ?? $param['limit'] ?? 20)));
            try {
                $where = $this->billFilters($param);
            } catch (\InvalidArgumentException $e) {
                $this->fail($e->getMessage());
            }

            $param['sortField'] = 'b.id';
            $param['sortType'] = 'desc';
            // join会员表取用户名；两表均有id/create_time，必须显式field防歧义列
            $fields = 'b.id,b.user_id,b.amount,b.balance,b.type,b.scene,b.log,b.relation_id,b.create_time,u.username';
            $data = $this->model->buildTableParames($param, $where, 'b', ['zz_shop_user u', 'u.id = b.user_id', 'LEFT'], ['field', $fields]);
            $list = [];
            foreach ($data['data'] as $row) {
                $row['type_text'] = intval($row['type']) === 1 ? '收入' : '支出';
                $row['scene_text'] = self::SCENES[$row['scene']] ?? $row['scene'];
                $row['create_time_text'] = (string)$row['create_time'];
                $list[] = $row;
            }
            $data['data'] = $list;
            $this->ok(['items' => $data['data'], 'total' => $data['count']]);
        }
        $this->fail('请求方法不受支持');
    }

    /**
     * 导出筛选命中的流水（CSV，跟随列表口径，不随分页截断；多读一条检测超限）
     * @NodeAnotation(title="导出")
     */
    public function export()
    {
        if (!request()->isPost()) {
            $this->fail('请从账单列表提交导出请求');
        }
        try {
            $where = $this->billFilters(input('post.'));
        } catch (\InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }
        $limit = 5000;
        $fields = 'b.id,b.user_id,b.amount,b.balance,b.type,b.scene,b.log,b.relation_id,b.create_time,u.username';
        $rows = $this->model->alias('b')
            ->leftJoin(['zz_shop_user' => 'u'], 'u.id = b.user_id')
            ->field($fields)->where($where)->order('b.id', 'desc')->limit($limit + 1)->select();
        if ($rows->isEmpty()) {
            $this->fail('当前筛选条件下没有可导出的流水');
        }
        if ($rows->count() > $limit) {
            $this->fail('单次最多导出5000条流水，请缩小筛选范围后重试');
        }

        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['ID', '会员ID', '用户名', '收支', '业务场景', '变动金额', '变动后余额', '说明', '关联单据ID', '时间'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, [
                $row['id'],
                $row['user_id'],
                $this->csvText((string)($row['username'] ?? '')),
                intval($row['type']) === 1 ? '收入' : '支出',
                self::SCENES[$row['scene']] ?? $row['scene'],
                (intval($row['type']) === 1 ? '+' : '-') . $row['amount'],
                $row['balance'],
                $this->csvText((string)$row['log']),
                $row['relation_id'] ?: '',
                $row['create_time'],
            ], ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="bills_' . date('YmdHis') . '.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * 列表与导出共用筛选；白名单校验防手拼参数拖全表
     * @return array
     * @throws \InvalidArgumentException 条件非法时抛出（调用方转提示）
     */
    protected function billFilters(array $param): array
    {
        $search = $param['search'] ?? [];
        if (!is_array($search)) {
            throw new \InvalidArgumentException('筛选条件格式错误');
        }
        $where = [];
        foreach (['user_id', 'username', 'type', 'scene', 'relation_id', 'time'] as $field) {
            $value = $search[$field] ?? '';
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException('筛选条件格式错误');
            }
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            if ($field === 'username') {
                $where[] = ['u.username', 'like', '%' . $value . '%'];
            } elseif ($field === 'time') {
                $range = explode(' - ', $value, 2);
                $start = strtotime($range[0]);
                $end = strtotime($range[1] ?? '');
                if ($start === false || $end === false || $end < $start) {
                    throw new \InvalidArgumentException('请选择有效的时间范围');
                }
                $where[] = ['b.create_time', 'between', [$start, $end]];
            } elseif ($field === 'type') {
                if (!in_array($value, ['0', '1'], true)) {
                    throw new \InvalidArgumentException('收支类型不正确');
                }
                $where[] = ['b.type', '=', intval($value)];
            } elseif ($field === 'scene') {
                if (!isset(self::SCENES[$value])) {
                    throw new \InvalidArgumentException('业务场景不正确');
                }
                $where[] = ['b.scene', '=', $value];
            } else {
                if (!ctype_digit($value)) {
                    throw new \InvalidArgumentException('筛选条件格式错误');
                }
                $where[] = ['b.' . $field, '=', intval($value)];
            }
        }
        return $where;
    }

    /** 保护可编辑文本列，避免表格软件把导出内容当公式执行 */
    protected function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|[\s\x00-\x1F]*[=+@-])/u', $value) === 1 ? "'" . $value : $value;
    }
}
