<?php

namespace app\common\command;

use app\common\service\ShopOrderService;
use app\common\service\UploadService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Argument;

/**
 * 定时任务入口（同步执行，不依赖队列）
 *
 * 约定：由系统计划任务每分钟执行一次 `php think cron`。
 * - sync：每分钟任务（关闭超时未支付订单）；
 * - daily：立即清理超期未使用的上传文件；
 * - all：执行 sync，命令在 0 点这一分钟启动时再执行 daily。
 *
 * 任务在本进程内顺序执行，单个任务失败会记录日志，不阻断其他任务，并以非零退出码报告。
 */
class Cron extends Command
{
    /** 注册定时任务命令和可选的任务类型。 */
    protected function configure()
    {
        $this->setName('cron')->setDescription('定时任务（同步执行，无需队列）');
        $this->addArgument('type', Argument::OPTIONAL, '任务类型(all/daily/sync)', 'all');
    }

    /** 按任务类型同步执行，合法任务全部成功才返回 0。 */
    protected function execute(Input $input, Output $output): int
    {
        $type = strtolower((string)$input->getArgument('type'));
        if (!in_array($type, ['all', 'sync', 'daily'], true)) {
            $output->writeln('未知的任务类型，可选 all/daily/sync');
            return 1;
        }

        // 在关单前确定是否要清理，避免关单耗时超过零点这一分钟而漏跑每日任务。
        $start = time();
        $shouldClean = $type === 'daily' || ($type === 'all' && date('H:i', $start) === '00:00');
        $output->writeln('[' . date('Y-m-d H:i:s', $start) . '] 定时任务启动，类型：' . $type);

        $closed = $type === 'daily' || $this->handleSyncTasks($output);
        $cleaned = !$shouldClean || $this->handleDailyTasks($output);
        $success = $closed && $cleaned;

        $output->writeln('[' . date('Y-m-d H:i:s') . '] ' . ($success ? '定时任务完成' : '定时任务执行失败，请检查日志'));
        return $success ? 0 : 1;
    }

    /**
     * 每日任务：清理超过 24 小时仍未投用的上传文件
     * 只清理 status=0（上传后从未在业务保存中标记使用）的文件。
     */
    protected function handleDailyTasks(Output $output): bool
    {
        try {
            $count = UploadService::cleanUnused(24);
        } catch (\Throwable $e) {
            trace('定时清理未使用上传文件失败: ' . $e->getMessage(), 'error');
            $output->writeln('清理未使用上传文件失败：' . $e->getMessage());
            return false;
        }

        $output->writeln('清理未使用上传文件：' . $count . ' 个');
        return true;
    }

    /**
     * 每分钟任务：关闭超时未支付订单（阈值后台可配，0=不关闭；关单时归还券次并释放占用卡）
     * 单笔异常已在服务内部记录并跳过，这里只处理整体异常，避免中断其他任务。
     */
    protected function handleSyncTasks(Output $output): bool
    {
        try {
            $count = ShopOrderService::closeExpired();
        } catch (\Throwable $e) {
            trace('定时关闭超时订单失败: ' . $e->getMessage(), 'error');
            $output->writeln('关闭超时未支付订单失败：' . $e->getMessage());
            return false;
        }

        if ($count > 0) {
            trace('定时关闭超时未支付订单：' . $count . '单', 'info');
        }
        $output->writeln('关闭超时未支付订单：' . $count . ' 单');
        return true;
    }
}
