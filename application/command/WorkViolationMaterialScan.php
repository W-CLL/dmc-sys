<?php

namespace app\command;

use app\common\library\ViolationMaterialScan;
use think\Config;
use think\console\Input;
use think\console\Output;
use think\queue\command\Work;

class WorkViolationMaterialScan extends Work
{
    protected function configure()
    {
        parent::configure();
        $this->setName('violation:scan:work')->setDescription('运行违规素材分布排查队列');
        $this->getDefinition()->getOption('queue')->setDefault(ViolationMaterialScan::QUEUE);
    }

    protected function initialize(Input $input, Output $output)
    {
        // 当前 think-queue 1.1.6 使用 expire 作为保留任务超时，retry_after 不生效。
        // 仅本专用 worker 使用 180 秒，避免全局 expire=0 使并发 worker 立即重复消费。
        Config::set('queue.expire', 180);
        parent::initialize($input, $output);
    }
}
