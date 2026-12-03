<?php

namespace app\common\library;

use think\Db;
use think\Log;

/** 一次性历史快照：先处理存量，完成后再放行新增与日常复查。 */
class ViolationMaterialBootstrap
{
    const TABLE = 'violation_material_bootstrap';
    protected $scan;

    public function __construct(ViolationMaterialScan $scan = null)
    {
        $this->scan = $scan ?: new ViolationMaterialScan();
    }

    protected function now()
    {
        return time();
    }

    protected function today()
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));
    }

    protected function ensure()
    {
        $state = Db::name(self::TABLE)->find(1);
        if ($state) {
            return $state;
        }
        $now = $this->now();
        $start = $this->today()->modify('-89 days')->getTimestamp();
        $maxId = (int)Db::name('violation')->max('id');
        $total = Db::name('violation')->where('type', 1)->where('id', '<=', $maxId)
            ->where('create_time', '>=', $start)->where('create_time', '<=', $now)->count();
        try {
            Db::name(self::TABLE)->insert([
                'id' => 1, 'status' => 1, 'history_start' => $start, 'snapshot_until' => $now,
                'snapshot_max_id' => $maxId, 'record_total' => (int)$total,
                'create_time' => $now, 'update_time' => $now,
            ]);
        } catch (\Exception $e) {
            // 首个回调与定时器可能同时初始化；只认唯一 id=1 的快照。
            if (!Db::name(self::TABLE)->find(1)) {
                throw $e;
            }
        }
        return Db::name(self::TABLE)->find(1);
    }

    public function active($create = false)
    {
        $state = $create ? $this->ensure() : Db::name(self::TABLE)->find(1);
        return $state && (int)$state['status'] < 3;
    }

    public function status()
    {
        $state = Db::name(self::TABLE)->find(1);
        if (!$state) {
            return null;
        }
        $counts = Db::name(ViolationMaterialScan::TASK_TABLE)->where('trigger_type', 'init')
            ->field('status,COUNT(*) AS total')->group('status')->select();
        $state['task_total'] = $state['task_finished'] = $state['task_failed'] = 0;
        foreach ($counts as $count) {
            $state['task_total'] += (int)$count['total'];
            $state['task_finished'] += (int)$count['status'] >= 3 ? (int)$count['total'] : 0;
            $state['task_failed'] += (int)$count['status'] >= 4 ? (int)$count['total'] : 0;
        }
        $state['active'] = (int)$state['status'] < 3;
        unset($state['lease_until']);
        return $state;
    }

    /** 每分钟最多登记一批历史流水；平台查询仍由专用 worker 执行。 */
    public function advance($create = true, $limit = 100)
    {
        $state = $create ? $this->ensure() : Db::name(self::TABLE)->find(1);
        if (!$state || (int)$state['status'] >= 3) {
            return $this->status();
        }
        $now = $this->now();
        $lease = $now + 120;
        $claimed = Db::name(self::TABLE)->where('id', 1)->where('status', '<', 3)
            ->where('lease_until', '<=', $now)->update(['lease_until' => $lease]);
        if (!$claimed) {
            return $this->status();
        }
        try {
            $state = Db::name(self::TABLE)->find(1);
            if ((int)$state['status'] === 1) {
                $limit = max(1, min(500, (int)$limit));
                $records = Db::name('violation')->where('type', 1)->where('id', '>', $state['cursor_id'])
                    ->where('id', '<=', $state['snapshot_max_id'])->where('create_time', '>=', $state['history_start'])
                    ->where('create_time', '<=', $state['snapshot_until'])->order('id')->limit($limit)->select();
                $processed = 0;
                foreach ($records as $record) {
                    // 为下一次调度留出余量，不在租约过期后继续推进旧游标。
                    if ($this->now() >= $lease - 15) {
                        break;
                    }
                    $skipped = false;
                    try {
                        $scope = $this->scan->scope($record);
                    } catch (\RuntimeException $e) {
                        // 缺少有效素材、账户或代理的数据不调用平台，单独计数。
                        $skipped = true;
                    }
                    if (!$skipped) {
                        $this->scan->startHistorical($record, $scope);
                    }
                    // 创建任务后才推进游标；进程中断重放由代理+素材去重。
                    Db::name(self::TABLE)->where('id', 1)->update([
                        'cursor_id' => (int)$record['id'], 'processed_records' => Db::raw('processed_records+1'),
                        'skipped_records' => Db::raw('skipped_records+' . ($skipped ? 1 : 0)),
                        'last_error' => '', 'update_time' => $this->now(),
                    ]);
                    $processed++;
                }
                if ($processed === count($records) && count($records) < $limit) {
                    Db::name(self::TABLE)->where('id', 1)->update(['status' => 2, 'update_time' => $this->now()]);
                }
            }
            if ((int)Db::name(self::TABLE)->where('id', 1)->value('status') === 2
                && !Db::name(ViolationMaterialScan::TASK_TABLE)->where('trigger_type', 'init')->where('status', '<', 3)->count()) {
                // 已耗尽重试的任务明确保留失败结果，不让新违规永久阻塞。
                Db::name(self::TABLE)->where('id', 1)->update([
                    'status' => 3, 'finish_time' => $this->now(), 'last_error' => '', 'update_time' => $this->now(),
                ]);
            }
        } catch (\Throwable $e) {
            Db::name(self::TABLE)->where('id', 1)->update([
                'last_error' => '历史初始化暂未完成，等待下次调度恢复；请检查队列和数据库日志', 'update_time' => $this->now(),
            ]);
            Log::error('违规素材历史初始化异常：' . $e->getMessage());
        } finally {
            Db::name(self::TABLE)->where('id', 1)->where('lease_until', $lease)->update(['lease_until' => 0]);
        }
        return $this->status();
    }
}
