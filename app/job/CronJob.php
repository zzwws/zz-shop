<?php

namespace app\job;

use app\common\service\UploadService;
use think\queue\Job;

class CronJob
{
    /**
     * 队列任务处理方法
     * @param Job $job 当前任务实例
     * @param array $data 任务数据
     */
    public function fire(Job $job, array $data)
    {
        try {
            $type = $data['type'] ?? '';
            switch ($type) {
                case 'daily':
                    $this->handleDailyTasks();
                    break;
                case 'sync':
                    $this->handleSyncTasks();
                    break;
                default:
                    throw new \Exception('未知的任务类型: ' . $type);
            }
            
            // 任务执行成功，删除任务
            $job->delete();
            
        } catch (\Exception $e) {
            // 记录错误日志
            trace('队列任务执行失败: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine().'，执行类型：'.($data['type'] ?? ''), 'error');
            
            // 是否需要再次执行
            $repeat = $data['repeat'] ?? false;
            if($repeat){
                // 如果任务失败次数超过3次，删除任务
                if ($job->attempts() > 3) {
                    $job->delete();
                } else {
                    // 重新发布任务，延迟60秒执行
                    $job->release(60);
                }
            }else{
                // 任务执行失败，删除任务
                $job->delete();
            }
        }
    }

    /**
     * 每日执行任务（只在每天晚上12点执行）
     */
    protected function handleDailyTasks()
    {
        $this->cleanUnusedUploads();
    }

    /**
     * 清理超过24小时仍未使用的上传文件
     * 只清理status=0（上传后从未在添加/编辑等业务保存中投用）的文件，投用过的在保存时已标记已使用
     */
    protected function cleanUnusedUploads()
    {
        try {
            $count = UploadService::cleanUnused(24);
            if ($count > 0) {
                // trace('定时清理未使用上传文件完成，共' . $count . '个', 'info');
            }
        } catch (\Exception $e) {
            // 清理失败不影响其他每日任务，记录日志便于排查
            trace('定时清理未使用上传文件失败: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * 同步任务（每分钟执行）
     */
    protected function handleSyncTasks()
    {
        // 关闭超时未支付订单（阈值后台可配，0=不关闭；券次归还、订单置已关闭）
        try {
            $count = \app\common\service\ShopOrderService::closeExpired();
            if ($count > 0) {
                trace('定时关闭超时未支付订单：' . $count . '单', 'info');
            }
        } catch (\Exception $e) {
            trace('定时关闭超时订单失败: ' . $e->getMessage(), 'error');
        }
    }
}
