<?php

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Argument;
use think\facade\Queue;

class Cron extends Command
{
    protected function configure()
    {
        // 指令配置
        $this->setName('cron')->setDescription('定时任务调度器');
        // 设置参数
        $this->addArgument('type', Argument::OPTIONAL, '任务类型(all/daily/sync)', 'all');
    }

    protected function execute(Input $input, Output $output)
    {
        $type = $input->getArgument('type') ?: 'all';
        
        $output->writeln('[' . date('Y-m-d H:i:s') . '] 定时任务调度器启动...');
        
        // 已安装Swoole扩展，使用定时器（不优先使用）
        if (extension_loaded('swoole')) {
            $output->writeln('使用Swoole定时器模式');
            
            // 每5秒执行的任务
            \Swoole\Timer::tick(5 * 1000, function () use ($output) {

            });

            // 每10秒执行的任务
            \Swoole\Timer::tick(10 * 1000, function () use ($output) {

            });
            
            // 每60秒执行的任务
            \Swoole\Timer::tick(60 * 1000, function () use ($output) {
                $this->pushTask('sync', $output);

                // 每日任务（每天0点执行）
                if (date('H:i') == '00:00') {
                    $this->pushTask('daily', $output);
                }
            });

            $output->writeln('定时器已设置，保持运行中...');
            // 保持事件循环
            \Swoole\Event::wait();
            
        } else {
            // 未安装Swoole扩展，执行单次任务
            $output->writeln('使用单次执行模式');
            
            if ($type === 'all') {
                $this->executeAllTasks($output);
            } else {
                $this->pushTask($type, $output);
            }
        }
    }
    
    /**
     * 推送队列任务
     */
    protected function pushTask($type, $output, $delay = 0)
    {
        try {
            if($delay == 0){
                Queue::push('app\job\CronJob@fire', ['type' => $type], 'default');
                $output->writeln('[' . date('Y-m-d H:i:s') . '] 推送任务: ' . $type . ' - 成功');
            }else{
                Queue::later($delay,'app\job\CronJob@fire', ['type' => $type], 'default');
                $output->writeln('[' . date('Y-m-d H:i:s') . '] 推送任务: ' . $type . ' - 延时：'.$delay.' - 成功');
            }
        } catch (\Exception $e) {
            $output->writeln('[' . date('Y-m-d H:i:s') . '] 推送任务: ' . $type . ' - 失败: ' . $e->getMessage());
        }
    }
    
    /**
     * 执行所有任务（按时间规律，每分钟执行一次）
     */
    protected function executeAllTasks($output)
    {
        // 每5秒执行的任务
        for ($i = 0; $i < 60/5; $i++) {
            // $this->pushTask('task1', $output,$i*5);
        }
        
        // 每10秒执行的任务
        for ($i = 0; $i < 60/10; $i++) {
            // $this->pushTask('task2', $output,$i*10);
        }
        
        // 每60秒执行的任务
        $this->pushTask('sync', $output);
        
        // 每日任务（每天0点执行）
        if (date('H:i') == '00:00') {
            $this->pushTask('daily', $output);
        }
        
        $output->writeln('[' . date('Y-m-d H:i:s') . '] 任务调度完成');
    }
}
