<?php

namespace app\command;

use app\common\library\ViolationMaterialBootstrap;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;

class InitializeViolationMaterialScan extends Command
{
    protected function configure()
    {
        $this->setName('violation:scan:init')->setDescription('初始化近90天历史违规素材，重复执行只续跑')
            ->addOption('status', null, Option::VALUE_NONE, '只查看进度，不创建或推进初始化');
    }

    protected function execute(Input $input, Output $output)
    {
        $bootstrap = new ViolationMaterialBootstrap();
        $state = $input->getOption('status') ? $bootstrap->status() : $bootstrap->advance();
        if (!$state) {
            $output->writeln('历史初始化尚未开始');
            return;
        }
        $labels = [1 => '登记历史', 2 => '历史排查中', 3 => '已完成'];
        $output->writeln('历史初始化：' . $labels[(int)$state['status']]
            . '；流水 ' . $state['processed_records'] . '/' . $state['record_total']
            . '；去重素材排查 ' . $state['task_finished'] . '/' . $state['task_total']
            . '；含失败项任务 ' . $state['task_failed'] . '；无效数据跳过 ' . $state['skipped_records']);
        if ($state['last_error']) {
            $output->writeln($state['last_error']);
        }
    }
}
