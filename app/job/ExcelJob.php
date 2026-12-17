<?php

namespace app\job;

use app\common\service\ExportService;
use think\queue\Job;

class ExcelJob
{
    public function fire(Job $job, $data)
    {
        try {
            $res = ExportService::{$data['type']}($data);
        } catch (\Exception $e) {
            trace('队列任务执行失败: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine().'，执行类型：'.($data['type'] ?? ''), 'error');
            $res = false;
        }
        // 导出文件逻辑
        if ($res) {
            // 导出成功

            $job->delete(); // 成功删除任务
        } else {
            if ($job->attempts() > 3) {
                //通过这个方法可以检查这个任务已经重试了几次了

                $job->delete(); // 任务达到最大重试次数后删除任务
            } else {
                $job->release(60); // 60秒后重试
            }
        }
    }
}
