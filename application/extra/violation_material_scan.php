<?php

use think\Env;

return [
    'auto_enabled' => Env::get('violation_material_scan.auto_enabled', true),
    // 首次运行建立近90天历史快照，完成后处理新增；状态持久化，更新代码不重复初始化。
    'initialize_history' => Env::get('violation_material_scan.initialize_history', true),
    // 单个任务最多 10 并发；每批最多两轮请求，服务内会再次限制。
    'concurrency' => (int)Env::get('violation_material_scan.concurrency', 5),
    'batch_size' => (int)Env::get('violation_material_scan.batch_size', 10),
    'batch_delay' => (int)Env::get('violation_material_scan.batch_delay', 0),
    // 每个违规素材立即查一轮，此后默认每天复查，持续 90 天。
    'rescan_interval' => (int)Env::get('violation_material_scan.rescan_interval', 86400),
    // 专用 worker 内每秒最多发起 10 个素材请求；默认仅运行一个 worker。
    'max_requests_per_second' => (int)Env::get('violation_material_scan.max_requests_per_second', 10),
];
