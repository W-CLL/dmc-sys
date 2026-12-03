<?php

namespace app\common\library;

use jlqc\ViolationMaterialGateway;
use think\Db;
use think\Config;
use think\Env;
use think\Queue;

class ViolationMaterialScan
{
    const QUEUE = 'violationMaterialScan';
    const TASK_TABLE = 'violation_material_scan';
    const ACCOUNT_TABLE = 'violation_material_scan_account';
    const WATCH_TABLE = 'violation_material_watch';
    const HIT_TABLE = 'violation_material_watch_hit';

    protected $gateway;

    public function __construct(ViolationMaterialGateway $gateway = null)
    {
        $this->gateway = $gateway ?: new ViolationMaterialGateway();
    }

    public static function validId($value)
    {
        $value = (string)$value;
        $max = (string)PHP_INT_MAX;
        return preg_match('/^[1-9][0-9]*$/D', $value)
            && (strlen($value) < strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0));
    }

    protected function today()
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));
    }

    protected function now()
    {
        return time();
    }

    protected function scopeKey(array $scope)
    {
        return md5($scope['agent_id'] . ':' . $scope['material_id']);
    }

    protected function rescanInterval()
    {
        return max(3600, (int)(Config::get('violation_material_scan.rescan_interval') ?: 86400));
    }

    /** 先持久化跟踪，再投递队列；重复回调不顺延已经开始的 90 天周期。 */
    protected function track(array $violation, array $scope, $firstSeen = null)
    {
        $key = $this->scopeKey($scope);
        $now = $this->now();
        $firstSeen = $firstSeen === null ? $now : min($now, (int)$firstSeen);
        try {
            return Db::transaction(function () use ($key, $now, $firstSeen, $violation, $scope) {
                $watch = Db::name(self::WATCH_TABLE)->where('scope_key', $key)->find();
                $data = ['violation_id' => (int)$violation['id'],
                    'source_advertiser_id' => (string)$violation['advertiser_id'], 'update_time' => $now];
                if (!$watch || (int)$watch['monitor_until'] <= $now) {
                    $data += ['first_seen' => $firstSeen, 'monitor_until' => $firstSeen + 90 * 86400,
                        'next_scan_time' => $now, 'last_error' => '', 'schedule_lease_until' => 0];
                }
                if ($watch) {
                    // 比较旧截止时间，只有第一个重启周期的请求能写入新周期。
                    Db::name(self::WATCH_TABLE)->where('id', $watch['id'])
                        ->where('monitor_until', $watch['monitor_until'])->update($data);
                } else {
                    Db::name(self::WATCH_TABLE)->insert($data + $scope + ['scope_key' => $key, 'create_time' => $now]);
                }
                return Db::name(self::WATCH_TABLE)->where('scope_key', $key)->find();
            });
        } catch (\Exception $e) {
            $watch = Db::name(self::WATCH_TABLE)->where('scope_key', $key)->find();
            if ($watch) {
                return $watch;
            }
            throw $e;
        }
    }

    protected function rememberTask(array $scope, $id, $nextScanTime = null)
    {
        $data = [
            'last_task_id' => (int)$id,
            'last_error' => '', 'update_time' => $this->now(),
        ];
        // 只有新一轮任务才安排下一轮，重复回调不能不断推迟复查。
        if ($nextScanTime !== null) {
            $data['next_scan_time'] = (int)$nextScanTime;
        }
        Db::name(self::WATCH_TABLE)->where('scope_key', $this->scopeKey($scope))->update($data);
    }

    public function scope(array $violation)
    {
        if (!self::validId($violation['material_id'] ?? '') || !self::validId($violation['advertiser_id'] ?? '')) {
            throw new \RuntimeException('该记录缺少有效的素材 ID 或千川账户 ID');
        }
        $agentId = Db::name('company')->where('advertiser_id', (string)$violation['advertiser_id'])->value('agent_id');
        if (!self::validId($agentId)) {
            $agentId = Env::get('dmc_ad_config.advertiser_id');
        }
        if (!self::validId($agentId)) {
            throw new \RuntimeException('未找到所属代理，请维护账户的 agent_id 或配置代理账户 ID');
        }
        return ['agent_id' => (string)$agentId, 'material_id' => (string)$violation['material_id']];
    }

    public function start(array $violation, $trigger = 'manual')
    {
        $this->assertNewViolation($violation);
        return $this->startForScope($violation, $this->scope($violation), $trigger);
    }

    protected function assertNewViolation(array $violation)
    {
        if ((int)($violation['type'] ?? 0) !== 1) {
            throw new \RuntimeException('仅新增违规积分记录可发起关联账户排查，更新记录只展示已有结果');
        }
    }

    protected function startForScope(array $violation, array $scope, $trigger)
    {
        if ($trigger !== 'init' && $this->bootstrap()->active((bool)Config::get('violation_material_scan.initialize_history'))) {
            if ($trigger !== 'watch') {
                $this->track($violation, $scope);
            }
            // 先登记新违规，历史全部结束后由 watch 调度；回调无需等待平台。
            return null;
        }
        if ($trigger !== 'watch') {
            $this->track($violation, $scope, $trigger === 'init' ? (int)$violation['create_time'] : null);
        }
        if ($trigger === 'init') {
            $historical = Db::name(self::TASK_TABLE)->where($scope)->where('trigger_type', 'init')->order('id')->find();
            if ($historical) {
                return $historical;
            }
        }
        $activeKey = $this->scopeKey($scope);
        // 跨午夜也不能让同代理、同素材同时执行两轮。
        $active = Db::name(self::TASK_TABLE)->where($scope)->where('status', '<', 3)->order('id', 'desc')->find();
        if ($active) {
            if ($trigger === 'init') {
                Db::name(self::TASK_TABLE)->where('id', $active['id'])->update(['trigger_type' => 'init']);
                $active['trigger_type'] = 'init';
            }
            $this->rememberTask($scope, $active['id']);
            return $active;
        }
        $end = $this->today();
        // 包含今天在内的 90 个自然日。
        $startDate = $end->modify('-89 days')->format('Y-m-d');
        $endDate = $end->format('Y-m-d');
        $key = md5($scope['agent_id'] . ':' . $scope['material_id'] . ':' . $startDate . ':' . $endDate);
        $existing = Db::name(self::TASK_TABLE)->where('scope_key', $key)->order('id', 'desc')->find();
        if ($existing && ((int)$existing['status'] < 3 || in_array($trigger, ['auto', 'init'], true))) {
            if ($trigger === 'init') {
                Db::name(self::TASK_TABLE)->where('id', $existing['id'])->update(['trigger_type' => 'init']);
                $existing['trigger_type'] = 'init';
            }
            $this->rememberTask($scope, $existing['id']);
            return $existing;
        }
        $now = $this->now();
        try {
            $id = Db::name(self::TASK_TABLE)->insertGetId([
                'scope_key' => $key, 'active_key' => $activeKey,
                'violation_id' => (int)$violation['id'],
                'source_advertiser_id' => (string)$violation['advertiser_id'],
                'agent_id' => $scope['agent_id'], 'material_id' => $scope['material_id'],
                'start_date' => $startDate, 'end_date' => $endDate,
                'trigger_type' => in_array($trigger, ['auto', 'watch', 'init'], true) ? $trigger : 'manual',
                'status' => 0, 'create_time' => $now, 'update_time' => $now,
            ]);
        } catch (\Exception $e) {
            // 两个回调同时到达时，由 active_key 唯一约束合并正在执行的任务。
            $active = Db::name(self::TASK_TABLE)->where('active_key', $activeKey)->find();
            if ($active) {
                if ($trigger === 'init') {
                    Db::name(self::TASK_TABLE)->where('id', $active['id'])->update(['trigger_type' => 'init']);
                    $active['trigger_type'] = 'init';
                }
                $this->rememberTask($scope, $active['id']);
                return $active;
            }
            throw $e;
        }
        $this->rememberTask($scope, $id, $now + $this->rescanInterval());
        $this->dispatch($id);
        return Db::name(self::TASK_TABLE)->find($id);
    }

    protected function bootstrap()
    {
        return new ViolationMaterialBootstrap($this);
    }

    public function initializationState()
    {
        return $this->bootstrap()->status();
    }

    public function startHistorical(array $violation, array $scope)
    {
        $this->assertNewViolation($violation);
        return $this->startForScope($violation, $scope, 'init');
    }

    protected function dispatch($id)
    {
        try {
            if (!$this->enqueue($id)) {
                throw new \RuntimeException('排查任务入队失败，请检查 Redis 队列');
            }
        } catch (\Throwable $e) {
            // 保留待执行任务，Redis 恢复后由定时任务重新投递。
            Db::name(self::TASK_TABLE)->where('id', $id)->update(['last_error' => '入队失败，等待定时任务恢复，请检查 Redis 队列']);
            throw new \RuntimeException('任务已保存但入队失败，请检查 Redis 队列及恢复定时任务');
        }
    }

    /** 已完成的成功结果保留，只恢复失败账户；范围枚举失败则从已保存游标续查。 */
    public function retryFailed(array $violation, $taskId)
    {
        $this->assertNewViolation($violation);
        $scope = $this->scope($violation);
        $original = Db::name(self::TASK_TABLE)->where($scope)->where('id', (int)$taskId)->find();
        if (!$original) {
            throw new \RuntimeException('排查任务不属于该素材或所属代理');
        }
        $dispatch = false;
        try {
            $id = Db::transaction(function () use ($original, &$dispatch) {
                $task = Db::name(self::TASK_TABLE)->where('id', $original['id'])->find();
                if ((int)$task['status'] < 3) {
                    return $task['id'];
                }
                if (!in_array((int)$task['status'], [4, 5], true)) {
                    throw new \RuntimeException('该任务没有需要重试的失败项');
                }
                $active = Db::name(self::TASK_TABLE)->where(['agent_id' => $task['agent_id'], 'material_id' => $task['material_id']])
                    ->where('status', '<', 3)->find();
                if ($active) {
                    return $active['id'];
                }
                $claimed = Db::name(self::TASK_TABLE)->where('id', $task['id'])->where('status', $task['status'])->update([
                    'status' => (int)$task['status'] === 5 ? 1 : 2, 'active_key' => $this->scopeKey($task),
                    'attempts' => 0, 'last_error' => '', 'finish_time' => null, 'lease_until' => 0, 'update_time' => time(),
                ]);
                if (!$claimed) {
                    return $task['id'];
                }
                Db::name(self::ACCOUNT_TABLE)->where('task_id', $task['id'])->where('status', 3)->update([
                    'status' => 0, 'attempts' => 0, 'error_message' => '', 'update_time' => time(),
                ]);
                $this->updateCounts($task['id']);
                $dispatch = true;
                return $task['id'];
            });
        } catch (\Exception $e) {
            // 与新一轮任务竞争时由唯一键合并，不并行重查同一范围。
            $active = Db::name(self::TASK_TABLE)->where('active_key', $this->scopeKey($original))->find();
            if ($active) {
                return $active;
            }
            throw $e;
        }
        if ($dispatch) {
            $this->dispatch($id);
        }
        return Db::name(self::TASK_TABLE)->find($id);
    }

    protected function enqueue($id)
    {
        return Queue::push('app\job\violation\ScanMaterial', ['task_id' => (int)$id], self::QUEUE);
    }

    /** 每次获取一页账户，或并发排查一批账户；游标、页码和结果均持久化。 */
    public function step($id)
    {
        $task = Db::name(self::TASK_TABLE)->find($id);
        if (!$task || (int)$task['status'] >= 3) {
            return true;
        }
        if ($task['trigger_type'] !== 'init' && $this->bootstrap()->active((bool)Config::get('violation_material_scan.initialize_history'))) {
            Db::name(self::TASK_TABLE)->where('id', $id)->update(['update_time' => time()]);
            return false;
        }
        $now = time();
        $lease = $now + 90;
        $claimed = Db::name(self::TASK_TABLE)->where('id', $id)->where('status', '<', 3)
            ->where('lease_until', '<=', $now)->update(['lease_until' => $lease]);
        if (!$claimed) {
            $task = Db::name(self::TASK_TABLE)->find($id);
            return !$task || (int)$task['status'] >= 3;
        }
        try {
            $task = Db::name(self::TASK_TABLE)->find($id);
            if ((int)$task['status'] < 2) {
                $this->enumerateAccounts($task);
            } else {
                $this->scanAccounts($task);
            }
        } finally {
            Db::name(self::TASK_TABLE)->where('id', $id)->where('lease_until', $lease)
                ->update(['lease_until' => 0, 'update_time' => time()]);
        }
        return (int)Db::name(self::TASK_TABLE)->where('id', $id)->value('status') >= 3;
    }

    protected function enumerateAccounts(array $task)
    {
        try {
            $data = $this->gateway->accounts($task['agent_id'], $task['account_cursor']);
            if (!isset($data['advertiser_ids'], $data['cursor_page_info']['has_more']) || !is_array($data['advertiser_ids'])) {
                throw new \RuntimeException('代理账户列表响应格式异常');
            }
            $hasMore = (bool)$data['cursor_page_info']['has_more'];
            $cursor = (string)($data['cursor_page_info']['cursor'] ?? '');
            if ($hasMore && ($cursor === '' || $cursor === $task['account_cursor'])) {
                throw new \RuntimeException('代理账户列表分页游标未推进');
            }
            $ids = [];
            foreach ($data['advertiser_ids'] as $id) {
                if (!self::validId($id)) {
                    throw new \RuntimeException('代理账户列表包含无效账户 ID');
                }
                $ids[(string)$id] = (string)$id;
            }
            Db::transaction(function () use ($task, $ids, $hasMore, $cursor) {
                $known = $ids ? Db::name(self::ACCOUNT_TABLE)->where('task_id', $task['id'])
                    ->where('advertiser_id', 'in', array_values($ids))->column('advertiser_id') : [];
                $known = array_fill_keys($known, true);
                $rows = [];
                foreach ($ids as $id) {
                    if (!isset($known[$id])) {
                        $rows[] = [
                            'task_id' => $task['id'], 'advertiser_id' => $id,
                            'create_time' => time(), 'update_time' => time(),
                        ];
                    }
                }
                if ($rows) {
                    Db::name(self::ACCOUNT_TABLE)->insertAll($rows);
                }
                Db::name(self::TASK_TABLE)->where('id', $task['id'])->update([
                    'status' => $hasMore ? 1 : 2, 'account_cursor' => $cursor,
                    'account_total' => (int)$task['account_total'] + count($rows), 'attempts' => 0, 'last_error' => '',
                ]);
            });
        } catch (\RuntimeException $e) {
            $attempts = (int)$task['attempts'] + 1;
            if ($attempts >= 3) {
                $this->fail($task['id'], '账户范围获取失败：' . $e->getMessage());
            } else {
                Db::name(self::TASK_TABLE)->where('id', $task['id'])->update([
                    'status' => 1, 'attempts' => $attempts, 'last_error' => $this->errorText($e->getMessage()),
                ]);
            }
        }
    }

    protected function scanAccounts(array $task)
    {
        $concurrency = max(1, min(10, (int)Config::get('violation_material_scan.concurrency')));
        $concurrency = Config::has('violation_material_scan.concurrency') ? $concurrency : 5;
        // 每批最多两轮 20 秒请求，留出时间保存结果，低于 90 秒任务租约。
        $batchSize = max(1, min($concurrency * 2, (int)(Config::get('violation_material_scan.batch_size') ?: 10)));
        $accounts = Db::name(self::ACCOUNT_TABLE)->where(['task_id' => $task['id'], 'status' => 0])
            ->order('update_time,id')->limit($batchSize)->select();
        if (!$accounts) {
            $this->finish($task['id']);
            return;
        }
        try {
            $results = $this->gateway->videosBatch($accounts, $task['material_id'], $task['start_date'], $task['end_date'], $concurrency);
        } catch (\RuntimeException $e) {
            $results = [];
            foreach ($accounts as $account) {
                $results[$account['id']] = ['error' => $e->getMessage()];
            }
        }
        $updates = [];
        foreach ($accounts as $account) {
            try {
                $result = $results[$account['id']] ?? ['error' => '接口未返回该账户的查询结果'];
                if (isset($result['error'])) {
                    throw new \RuntimeException($result['error']);
                }
                $update = self::mergePage($account, $task, $result['data']);
            } catch (\RuntimeException $e) {
                $attempts = (int)$account['attempts'] + 1;
                $update = [
                    'status' => $attempts >= 3 || (isset($result['retryable']) && !$result['retryable']) ? 3 : 0, 'attempts' => $attempts,
                    'error_message' => $this->errorText($e->getMessage()),
                ];
            }
            // 数据库故障应让队列重投，不能计为平台查询失败。
            $update['update_time'] = time();
            $updates[$account['id']] = $update;
        }
        // 账户进度与增量计数一起提交，避免每批重新聚合整个大代理，也避免崩溃重投重复计数。
        Db::transaction(function () use ($task, $accounts, $updates) {
            $checked = $hit = $failed = 0;
            foreach ($accounts as $account) {
                $update = $updates[$account['id']];
                $saved = Db::name(self::ACCOUNT_TABLE)->where('id', $account['id'])->where('status', 0)
                    ->where('next_page', $account['next_page'])->where('attempts', $account['attempts'])->update($update);
                if ($saved && !empty($update['matches_json']) && $update['matches_json'] !== '[]') {
                    $this->saveHit($task, $account['advertiser_id'], $update['matches_json']);
                }
                if ($saved && $update['status'] > 0) {
                    $checked++;
                    $hit += $update['status'] === 1 ? 1 : 0;
                    $failed += $update['status'] === 3 ? 1 : 0;
                }
            }
            if ($checked) {
                Db::name(self::TASK_TABLE)->where('id', $task['id'])->update([
                    'checked_count' => Db::raw('checked_count+' . $checked),
                    'hit_count' => Db::raw('hit_count+' . $hit),
                    'failed_count' => Db::raw('failed_count+' . $failed),
                ]);
            }
        });
        if (!Db::name(self::ACCOUNT_TABLE)->where(['task_id' => $task['id'], 'status' => 0])->count()) {
            $this->finish($task['id']);
        }
    }

    /** 正式任务及只读验证工具复用相同的分页、日期和精确 ID 判断。 */
    public static function mergePage(array $account, array $task, array $data)
    {
        if (!isset($data['list'], $data['page_info']['total_page']) || !is_array($data['list'])
            || !ctype_digit((string)$data['page_info']['total_page'])) {
            throw new \RuntimeException('素材查询响应缺少列表或分页信息');
        }
        if (isset($data['page_info']['page']) && (int)$data['page_info']['page'] !== (int)$account['next_page']) {
            throw new \RuntimeException('素材查询返回的页码与请求不一致');
        }
        if ((int)($data['page_info']['total_number'] ?? 0) >= 10000) {
            throw new \RuntimeException('达到千川素材查询数量上限，无法确认该账户完整结果');
        }
        $matches = json_decode($account['matches_json'] ?: '[]', true) ?: [];
        foreach ($data['list'] as $video) {
            // 再次精确匹配，避免平台返回非目标素材或不符合上传日期的记录。
            if ((string)($video['material_id'] ?? '') !== (string)$task['material_id']) {
                continue;
            }
            $date = substr((string)($video['create_time'] ?? ''), 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
                throw new \RuntimeException('素材缺少有效上传日期，无法确认近 90 天范围');
            }
            if ($date < $task['start_date'] || $date > $task['end_date']) {
                continue;
            }
            $videoId = (string)($video['id'] ?? '');
            if ($videoId === '') {
                throw new \RuntimeException('素材查询结果缺少视频 ID');
            }
            $matches[$videoId] = [
                'video_id' => $videoId, 'material_id' => $task['material_id'],
                'filename' => (string)($video['filename'] ?? ''),
                'upload_time' => (string)$video['create_time'],
            ];
        }
        $hasMore = (int)$account['next_page'] < (int)$data['page_info']['total_page'];
        if ($hasMore && !$data['list']) {
            throw new \RuntimeException('素材分页结果提前为空，排查未完成');
        }
        if ($hasMore && (int)$account['next_page'] >= 500) {
            throw new \RuntimeException('达到千川素材查询数量上限，无法完成该账户排查');
        }
        return [
            'status' => $hasMore ? 0 : ($matches ? 1 : 2),
            'next_page' => (int)$account['next_page'] + 1,
            'matches_json' => json_encode($matches, JSON_UNESCAPED_UNICODE),
            'attempts' => 0, 'error_message' => '', 'update_time' => time(),
        ];
    }

    protected function updateCounts($id)
    {
        $counts = Db::name(self::ACCOUNT_TABLE)->where('task_id', $id)->field('status,COUNT(*) AS total')->group('status')->select();
        $group = array_column($counts, 'total', 'status');
        Db::name(self::TASK_TABLE)->where('id', $id)->update([
            'checked_count' => ($group[1] ?? 0) + ($group[2] ?? 0) + ($group[3] ?? 0),
            'hit_count' => $group[1] ?? 0, 'failed_count' => $group[3] ?? 0,
        ]);
    }

    protected function finish($id)
    {
        $this->updateCounts($id);
        $task = Db::name(self::TASK_TABLE)->find($id);
        Db::name(self::TASK_TABLE)->where('id', $id)->update([
            'status' => $task['failed_count'] ? 4 : 3, 'active_key' => null,
            'last_error' => $task['failed_count'] ? '部分账户查询失败，请查看失败账户后重新排查' : '',
            'finish_time' => time(),
        ]);
    }

    public function fail($id, $message)
    {
        Db::name(self::TASK_TABLE)->where('id', $id)->update([
            'status' => 5, 'active_key' => null, 'lease_until' => 0,
            'last_error' => $this->errorText($message), 'finish_time' => time(), 'update_time' => time(),
        ]);
    }

    protected function errorText($message)
    {
        return mb_substr((string)$message, 0, 500, 'UTF-8');
    }

    /** 命中一页就保存，后续删除素材或日期滑出范围不抹掉曾经检出的关联。 */
    protected function saveHit(array $task, $advertiserId, $matchesJson)
    {
        $where = ['scope_key' => $this->scopeKey($task), 'advertiser_id' => (string)$advertiserId];
        $existing = Db::name(self::HIT_TABLE)->where($where)->find();
        $matches = $existing ? (json_decode($existing['matches_json'] ?: '[]', true) ?: []) : [];
        foreach (json_decode($matchesJson, true) ?: [] as $video) {
            $matches[$video['video_id']] = $video;
        }
        $data = ['last_seen' => $this->now(), 'last_task_id' => (int)$task['id'],
            'matches_json' => json_encode($matches, JSON_UNESCAPED_UNICODE)];
        if ($existing) {
            Db::name(self::HIT_TABLE)->where('id', $existing['id'])->update($data);
        } else {
            Db::name(self::HIT_TABLE)->insert($where + $data + ['first_seen' => $this->now()]);
        }
    }

    /** 系统定时器每分钟调用；租约防止两个定时进程同时创建同一轮复查。 */
    public function scheduleDue($limit = 20)
    {
        $initialization = $this->bootstrap()->advance((bool)Config::get('violation_material_scan.initialize_history'));
        if ($initialization && $initialization['active']) {
            return 0;
        }
        $now = $this->now();
        $watches = Db::name(self::WATCH_TABLE)->where('monitor_until', '>', $now)
            ->where('next_scan_time', '<=', $now)->where('schedule_lease_until', '<=', $now)
            ->order('next_scan_time,id')->limit(max(1, min(100, (int)$limit)))->select();
        $count = 0;
        foreach ($watches as $watch) {
            $claimed = Db::name(self::WATCH_TABLE)->where('id', $watch['id'])
                ->where('next_scan_time', '<=', $now)->where('schedule_lease_until', '<=', $now)
                ->where('monitor_until', '>', $now)->update(['schedule_lease_until' => $now + 120]);
            if (!$claimed) {
                continue;
            }
            try {
                // 使用跟踪建立时的代理，源账户转代理后也不会误查其他代理。
                $this->startForScope(['id' => $watch['violation_id'], 'advertiser_id' => $watch['source_advertiser_id'],
                    'material_id' => $watch['material_id']],
                    ['agent_id' => $watch['agent_id'], 'material_id' => $watch['material_id']], 'watch');
                // 上轮尚在执行时稍后再检查，避免调度器每分钟重复处理同一素材。
                Db::name(self::WATCH_TABLE)->where('id', $watch['id'])->where('next_scan_time', '<=', $now)
                    ->update(['next_scan_time' => $now + 300]);
                $count++;
            } catch (\Throwable $e) {
                // 不因某个代理失败中断其他素材；保留下一分钟可重试的跟踪。
                Db::name(self::WATCH_TABLE)->where('id', $watch['id'])->update([
                    'next_scan_time' => $now + 60, 'last_error' => $this->errorText($e->getMessage()), 'update_time' => $now,
                ]);
            } finally {
                Db::name(self::WATCH_TABLE)->where('id', $watch['id'])->update(['schedule_lease_until' => 0]);
            }
        }
        return $count;
    }

    protected function presentWatch($watch)
    {
        if (!$watch) {
            return null;
        }
        $watch['agent_id'] = (string)$watch['agent_id'];
        $watch['material_id'] = (string)$watch['material_id'];
        $watch['active'] = (int)$watch['monitor_until'] > $this->now();
        $watch['rescan_interval'] = $this->rescanInterval();
        $watch['associated_count'] = (int)Db::name(self::HIT_TABLE)->where('scope_key', $watch['scope_key'])->count();
        unset($watch['scope_key'], $watch['schedule_lease_until']);
        return $watch;
    }

    protected function presentTask(array $task)
    {
        foreach (['agent_id', 'material_id', 'source_advertiser_id'] as $field) {
            $task[$field] = (string)$task[$field];
        }
        $total = (int)$task['account_total'];
        $checked = (int)$task['checked_count'];
        $task['progress_percent'] = $total ? min(100, (int)floor(100 * $checked / $total)) : 0;
        $task['eta_seconds'] = null;
        if ((int)$task['status'] === 2 && $total > $checked && $checked >= 20) {
            $elapsed = max(1, $this->now() - (int)$task['create_time']);
            $task['eta_seconds'] = (int)ceil($elapsed * ($total - $checked) / $checked);
        }
        unset($task['scope_key'], $task['active_key'], $task['lease_until']);
        return $task;
    }

    /** 列表一页统一获取公司、任务和累计命中数量，避免逐行平台查询或 N+1。 */
    public function decorateViolations(array $rows)
    {
        if (!$rows) {
            return [];
        }
        $companies = Db::name('company')->where('advertiser_id', 'in', array_column($rows, 'advertiser_id'))
            ->field('advertiser_id,agent_id,name,company_name')->select();
        $companies = array_column($companies, null, 'advertiser_id');
        $keys = [];
        foreach ($rows as &$row) {
            $company = $companies[$row['advertiser_id']] ?? [];
            $row['account_name'] = $company['name'] ?? '';
            $row['company_name'] = $company['company_name'] ?? '';
            $row['agent_id'] = (string)($company['agent_id'] ?? '');
            if (!self::validId($row['agent_id'])) {
                $row['agent_id'] = (string)Env::get('dmc_ad_config.advertiser_id', '');
            }
            $row['material_scan'] = null;
            if (self::validId($row['material_id']) && self::validId($row['agent_id'])) {
                $keys[] = $this->scopeKey($row);
            }
        }
        unset($row);
        if (!$keys) {
            return $rows;
        }
        try {
            $initializing = $this->bootstrap()->active();
            $watches = Db::name(self::WATCH_TABLE)->where('scope_key', 'in', array_unique($keys))->select();
            $watches = array_column($watches, null, 'scope_key');
            $counts = Db::name(self::HIT_TABLE)->where('scope_key', 'in', array_unique($keys))
                ->field('scope_key,COUNT(*) AS total')->group('scope_key')->select();
            $counts = array_column($counts, 'total', 'scope_key');
            $taskIds = array_filter(array_column($watches, 'last_task_id'));
            $tasks = $taskIds ? Db::name(self::TASK_TABLE)->where('id', 'in', $taskIds)->select() : [];
            $tasks = array_column($tasks, null, 'id');
            foreach ($rows as &$row) {
                $key = $this->scopeKey($row);
                $watch = $watches[$key] ?? null;
                if ($watch) {
                    $task = $tasks[$watch['last_task_id']] ?? null;
                    $row['material_scan'] = ['associated_count' => (int)($counts[$key] ?? 0),
                        'waiting_initialization' => $initializing && (!$task || $task['trigger_type'] !== 'init'),
                        'monitor_until' => (int)$watch['monitor_until'], 'active' => (int)$watch['monitor_until'] > $this->now(),
                        'task_status' => $task ? (int)$task['status'] : null, 'checked_count' => $task ? (int)$task['checked_count'] : 0,
                        'account_total' => $task ? (int)$task['account_total'] : 0,
                        'last_scan_time' => $task ? (int)($task['finish_time'] ?: $task['update_time']) : null];
                }
            }
            unset($row);
        } catch (\Exception $e) {
            // 尚未执行新增表 SQL 时列表仍可打开，不向页面暴露数据库异常。
            foreach ($rows as &$row) {
                $row['scan_unavailable'] = true;
            }
            unset($row);
        }
        return $rows;
    }

    /** 按账户+违规单取最新状态，不把重复回调和申诉更新重复加分。 */
    protected function attachPenalties(array $rows, $materialId)
    {
        if (!$rows) {
            return [];
        }
        $records = Db::name('violation')->where('material_id', (string)$materialId)
            ->where('advertiser_id', 'in', array_column($rows, 'advertiser_id'))
            ->order('create_time desc,id desc')->select();
        $events = [];
        $labels = ['1' => '已申诉（失效）', '2' => '申诉失败', '3' => '申诉中', '4' => '生效'];
        foreach ($records as $record) {
            $account = (string)$record['advertiser_id'];
            $key = (string)$record['event_id'];
            if (!self::validId($key)) {
                $key = 'record:' . $record['id'];
            }
            if (!isset($events[$account][$key])) {
                $events[$account][$key] = ['event_id' => (string)$record['event_id'], 'score' => (int)$record['score'],
                    'status' => (int)$record['status'], 'status_text' => $labels[$record['status']] ?? '未知',
                    'penalty_time' => null, 'latest_time' => (int)$record['create_time']];
            }
            if ((int)$record['type'] === 1) {
                $events[$account][$key]['penalty_time'] = (int)$record['create_time'];
            }
        }
        foreach ($rows as &$row) {
            $row['penalties'] = array_values($events[$row['advertiser_id']] ?? []);
        }
        unset($row);
        return $rows;
    }

    /** 供每分钟执行的定时命令恢复入队失败或进程退出的任务。 */
    public function recover($limit = 100)
    {
        $cutoff = time() - 180;
        $tasks = Db::name(self::TASK_TABLE)->where('status', '<', 3)->where('update_time', '<=', $cutoff)
            ->where('lease_until', '<=', time())->order('id')->limit(max(1, min(1000, (int)$limit)))->select();
        $count = 0;
        foreach ($tasks as $task) {
            $claimed = Db::name(self::TASK_TABLE)->where('id', $task['id'])->where('status', '<', 3)
                ->where('update_time', '<=', $cutoff)->where('lease_until', '<=', time())->update(['update_time' => time()]);
            if (!$claimed) {
                continue;
            }
            try {
                if (!$this->enqueue($task['id'])) {
                    throw new \RuntimeException('入队失败');
                }
                $count++;
            } catch (\Throwable $e) {
                Db::name(self::TASK_TABLE)->where('id', $task['id'])->update(['last_error' => '恢复入队失败，请检查 Redis 队列']);
            }
        }
        return $count;
    }

    public function delay($id)
    {
        $task = Db::name(self::TASK_TABLE)->find($id);
        if ($task && $task['trigger_type'] !== 'init' && $this->bootstrap()->active()) {
            return 30;
        }
        if ($task && (int)$task['lease_until'] > time()) {
            return 5;
        }
        $attempts = $task ? (int)$task['attempts'] : 0;
        if ($task && !$attempts) {
            $attempts = (int)Db::name(self::ACCOUNT_TABLE)->where('task_id', $id)->where('status', 0)->max('attempts');
        }
        return $attempts ? min(60, 10 * $attempts) : max(0, min(10, (int)Config::get('violation_material_scan.batch_delay')));
    }

    public function results(array $violation, $taskId = 0, $mode = 'hit', $offset = 0, $limit = 20)
    {
        $scope = $this->scope($violation);
        $query = Db::name(self::TASK_TABLE)->where($scope);
        $task = $taskId ? $query->where('id', $taskId)->find() : $query->order('id', 'desc')->find();
        if ($taskId && !$task) {
            throw new \RuntimeException('排查任务不属于该素材或所属代理');
        }
        $scopeKey = $this->scopeKey($scope);
        $watch = $this->presentWatch(Db::name(self::WATCH_TABLE)->where('scope_key', $scopeKey)->find());
        $initialization = $this->initializationState();
        if (!$task && $mode !== 'associated') {
            return ['task' => null, 'watch' => $watch, 'initialization' => $initialization, 'total' => 0, 'rows' => []];
        }
        if ($mode === 'associated') {
            $where = ['a.scope_key' => $scopeKey];
            $total = Db::name(self::HIT_TABLE)->alias('a')->where($where)->count();
            $rows = Db::name(self::HIT_TABLE)->alias('a')->where($where)->order('a.last_seen desc,a.id')
                ->limit(max(0, (int)$offset), min(100, max(1, (int)$limit)))->select();
            $current = $task && $rows ? Db::name(self::ACCOUNT_TABLE)->where('task_id', $task['id'])
                ->where('advertiser_id', 'in', array_column($rows, 'advertiser_id'))
                ->field('advertiser_id,status,error_message')->select() : [];
            $current = array_column($current, null, 'advertiser_id');
            foreach ($rows as &$row) {
                $account = $current[$row['advertiser_id']] ?? null;
                $row['status'] = $account ? (int)$account['status'] : 0;
                $row['detected_in_round'] = $task && (int)$row['last_task_id'] === (int)$task['id'];
                $row['historical_hit'] = !$row['detected_in_round'];
                $row['outside_current_scope'] = $task && (int)$task['status'] >= 2 && !$account;
                $row['error_message'] = $account ? $account['error_message'] : '';
            }
            unset($row);
        } else {
            $where = ['a.task_id' => $task['id']];
            if ($mode !== 'all') {
                $where['a.status'] = ['hit' => 1, 'safe' => 2, 'failed' => 3, 'pending' => 0][$mode] ?? 1;
            }
            $total = Db::name(self::ACCOUNT_TABLE)->alias('a')->where($where)->count();
            $rows = Db::name(self::ACCOUNT_TABLE)->alias('a')->where($where)
                ->order('a.id')->limit(max(0, (int)$offset), min(100, max(1, (int)$limit)))->select();
        }
        $ids = array_column($rows, 'advertiser_id');
        $companies = $ids ? Db::name('company')->where('advertiser_id', 'in', $ids)
            ->field('advertiser_id,name,company_name,kahuna')->select() : [];
        $companies = array_column($companies, null, 'advertiser_id');
        foreach ($rows as &$row) {
            $company = $companies[$row['advertiser_id']] ?? [];
            $row['advertiser_id'] = (string)$row['advertiser_id'];
            $row['account_name'] = $company['name'] ?? '';
            $row['company_name'] = $company['company_name'] ?? '';
            $row['kahuna'] = $company['kahuna'] ?? '';
            $row['matches'] = array_values(json_decode($row['matches_json'] ?: '[]', true) ?: []);
            if ($mode !== 'associated') {
                $row['detected_in_round'] = !empty($row['matches']);
            }
            unset($row['matches_json']);
        }
        unset($row);
        return ['task' => $task ? $this->presentTask($task) : null, 'watch' => $watch, 'initialization' => $initialization,
            'total' => $total, 'rows' => $this->attachPenalties($rows, $scope['material_id'])];
    }
}
