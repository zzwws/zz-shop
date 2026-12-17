<?php

namespace app\common\service;

// TODO: 业绩导出是示例，待业务提供 PerformanceData 模型后接入。
use app\common\model\PerformanceData;
use think\facade\Db;

class ExportService
{
    /**
     * 生成业绩表（示例）
     * @param array $param 传入参数
     * @return bool
     */
    public static function performance($param)
    {
        DownloadService::save($param['id'], 3);
        
        $date = $param['date'];
        $header = ['日期', '姓名', '单数', '业绩', '添加时间'];
        $data = [];
        $rows = PerformanceData::where('transfer_date', '>=', strtotime($date . '-01'))->where('transfer_date', '<=', strtotime(date('Y-m-t', strtotime($date)) . ' 23:59:59'))->order('transfer_date', 'asc')->cursor();
        foreach ($rows as $v) {
            $data[] = [date('Y/n/j', $v['date']), $v['name'], $v['singular'], $v['performance'], $v['create_time']];
        }
        // halt($header,$data);
        $date2 = $param['date2'];
        $res = ExcelService::export([$date2 => $header], [$date2 => $data], true, $param['title'] . '_' . $param['id']);
        if (!empty($res['url'])) {
            DownloadService::save($param['id'], 1, '', $res['url']);
            return true;
        } else {
            DownloadService::save($param['id'], 2, $res ?? '获取数据失败或为空');
            return false;
        }
    }
}
