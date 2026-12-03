<?php

namespace app\job\violation;

use app\common\library\ViolationMaterialScan;
use think\Log;
use think\queue\Job;

class ScanMaterial
{
    public function fire(Job $job, $data)
    {
        $id = (int)($data['task_id'] ?? 0);
        if (!$id) {
            $job->delete();
            return;
        }
        try {
            $service = new ViolationMaterialScan();
            $complete = $service->step($id);
            if ($complete) {
                $job->delete();
            } else {
                // 正常分页同样会 release，重试上限在数据库按接口请求单独记录。
                $job->release($service->delay($id));
            }
        } catch (\Throwable $e) {
            Log::error('违规素材排查任务 ' . $id . ' 执行异常：' . $e->getMessage());
            // 数据库等基础设施异常保留任务，恢复后继续已有游标。
            $job->release(30);
        }
    }
}
