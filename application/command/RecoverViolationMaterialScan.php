<?php

namespace app\command;

use app\common\library\ViolationMaterialScan;
use think\console\Command;
use think\console\Input;
use think\console\Output;

class RecoverViolationMaterialScan extends Command
{
    protected function configure()
    {
        $this->setName('violation:scan:recover')->setDescription('恢复超过三分钟未推进的违规素材排查任务');
    }

    protected function execute(Input $input, Output $output)
    {
        $count = (new ViolationMaterialScan())->recover();
        $output->writeln('重新投递违规素材排查任务：' . $count);
    }
}
