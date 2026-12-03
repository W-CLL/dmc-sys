<?php

namespace app\command;

use app\common\library\ViolationMaterialScan;
use think\console\Command;
use think\console\Input;
use think\console\Output;

class WatchViolationMaterial extends Command
{
    protected function configure()
    {
        $this->setName('violation:scan:watch')->setDescription('调度90天跟踪周期内到期的违规素材复查');
    }

    protected function execute(Input $input, Output $output)
    {
        $scan = new ViolationMaterialScan();
        $output->writeln('已调度违规素材复查：' . $scan->scheduleDue());
        $state = $scan->initializationState();
        if ($state && $state['active']) {
            $output->writeln('历史初始化中：流水 ' . $state['processed_records'] . '/' . $state['record_total']
                . '，素材排查 ' . $state['task_finished'] . '/' . $state['task_total'] . '；新违规已登记等待');
        }
    }
}
