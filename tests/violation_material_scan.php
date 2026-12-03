<?php
/** php tests/violation_material_scan.php — 内存 SQLite + 假接口，不访问业务库和平台。 */
define('APP_PATH', dirname(__DIR__) . '/application/');
require dirname(__DIR__) . '/thinkphp/base.php';
require dirname(__DIR__) . '/thinkphp/helper.php';
\think\Loader::addNamespace('app', APP_PATH);
$passed = false;
register_shutdown_function(function () use (&$passed) {
    if (!$passed) {
        exit(1);
    }
});

use app\common\library\ViolationMaterialScan;
use app\common\library\ViolationMaterialBootstrap;
use jlqc\ViolationMaterialGateway;
use think\Config;
use think\Db;

function verify($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class FakeMaterialGateway extends ViolationMaterialGateway
{
    public $batches = [];
    public $cursors = [];
    public $brokenEnumeration = false;
    public $omitHits = false;
    public $permanentFailure = false;

    public function accounts($agentId, $cursor)
    {
        $this->cursors[] = $cursor;
        if ($this->brokenEnumeration) {
            throw new RuntimeException('无代理权限');
        }
        return $cursor === ''
            ? ['advertiser_ids' => ['1882796981988555', '1002'], 'cursor_page_info' => ['has_more' => true, 'cursor' => 'next']]
            : ['advertiser_ids' => ['1002', '1003', '1004'], 'cursor_page_info' => ['has_more' => false, 'cursor' => '']];
    }

    public function videosBatch(array $accounts, $materialId, $startDate, $endDate, $concurrency = 5)
    {
        $this->batches[] = array_column($accounts, 'advertiser_id');
        $results = [];
        foreach ($accounts as $account) {
            if ($account['advertiser_id'] === '1003') {
                $results[$account['id']] = ['error' => '千川接口错误 400154'];
                if ($this->permanentFailure) {
                    $results[$account['id']]['retryable'] = false;
                }
                continue;
            }
            $videos = [];
            $pages = 1;
            if ($account['advertiser_id'] === '1882796981988555' && !$this->omitHits) {
                $pages = 2;
                $videos = [
                    ['id' => 'video-A', 'material_id' => $materialId, 'filename' => '<素材>', 'create_time' => $startDate],
                    ['id' => 'unrelated', 'material_id' => '999', 'create_time' => $endDate],
                ];
                if ($account['next_page'] == 2) {
                    $videos[] = ['id' => 'video-B', 'material_id' => $materialId, 'create_time' => $endDate . ' 23:59:59'];
                }
            } elseif ($account['advertiser_id'] === '1002') {
                $videos = [['id' => 'old', 'material_id' => $materialId, 'create_time' => '2026-09-04']];
            }
            $results[$account['id']] = ['data' => ['list' => $videos,
                'page_info' => ['total_page' => $pages, 'page' => $account['next_page'], 'total_number' => count($videos)]]];
        }
        return $results;
    }
}

class TestMaterialScan extends ViolationMaterialScan
{
    public $queued = [];
    public $queueAvailable = true;
    public $testDay = '2026-12-03';
    public $clock = null;
    protected function today()
    {
        return new DateTimeImmutable($this->testDay, new DateTimeZone('Asia/Shanghai'));
    }
    protected function now()
    {
        return $this->clock === null ? time() : $this->clock;
    }
    protected function enqueue($id)
    {
        $this->queued[] = (int)$id;
        return $this->queueAvailable;
    }
    protected function bootstrap()
    {
        return new TestMaterialBootstrap($this);
    }
}

class TestMaterialBootstrap extends ViolationMaterialBootstrap
{
    protected function now()
    {
        return $this->scan->clock === null ? time() : $this->scan->clock;
    }
    protected function today()
    {
        return new DateTimeImmutable($this->scan->testDay, new DateTimeZone('Asia/Shanghai'));
    }
}

Config::set('database', ['type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fa_', 'debug' => false]);
Config::set('violation_material_scan', ['concurrency' => 2, 'batch_size' => 4]);
// 复用正式迁移的所有列、默认值与唯一约束，只转换 SQLite 不支持的 MySQL 声明。
$sql = file_get_contents(APP_PATH . 'admin/dbfile/violation_material_scan.sql');
$sql = preg_replace('/^--.*$/m', '', $sql);
$sql = preg_replace("/ COMMENT '[^']*'/", '', $sql);
$sql = str_replace('`id` int unsigned NOT NULL AUTO_INCREMENT', '`id` INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
$sql = preg_replace('/^\s*PRIMARY KEY \(`id`\),?\s*$/m', '', $sql);
$sql = preg_replace('/UNIQUE KEY `\w+` (\([^\n]+\))/', 'UNIQUE $1', $sql);
$sql = preg_replace('/^\s*KEY `[^\n]+\n/m', '', $sql);
$sql = preg_replace('/\) ENGINE=[^;]+;/', ');', $sql);
$sql = preg_replace('/,\s*\)/', ')', $sql);
foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
    Db::execute($statement);
}
Db::execute('CREATE TABLE fa_company (advertiser_id TEXT, agent_id TEXT, name TEXT, company_name TEXT, kahuna TEXT)');
Db::execute('CREATE TABLE fa_violation (id INTEGER PRIMARY KEY, advertiser_id TEXT, material_id TEXT, event_id TEXT, score INTEGER, status INTEGER, type INTEGER, create_time INTEGER)');
Db::name('company')->insert(['advertiser_id' => '1882796981988555', 'agent_id' => '1739518270441480', 'name' => '测试账户', 'company_name' => '测试主体']);
$violation = ['id' => 1, 'advertiser_id' => '1882796981988555', 'material_id' => '7683478094251425838', 'type' => 1];
$gateway = new FakeMaterialGateway();
$service = new TestMaterialScan($gateway);
$updatedViolation = array_merge($violation, ['type' => 2]);
foreach (['auto', 'manual'] as $trigger) {
    $rejectedUpdate = false;
    try {
        $service->start($updatedViolation, $trigger);
    } catch (RuntimeException $e) {
        $rejectedUpdate = strpos($e->getMessage(), '仅新增') !== false;
    }
    verify($rejectedUpdate, '更新违规积分仍可从 ' . $trigger . ' 入口发起关联排查');
}
$rejectedUpdate = false;
try {
    $service->startHistorical($updatedViolation, $service->scope($updatedViolation));
} catch (RuntimeException $e) {
    $rejectedUpdate = strpos($e->getMessage(), '仅新增') !== false;
}
verify($rejectedUpdate && !Db::name(ViolationMaterialScan::TASK_TABLE)->count()
    && !Db::name(ViolationMaterialScan::WATCH_TABLE)->count() && !Db::name(ViolationMaterialBootstrap::TABLE)->count()
    && !$service->queued && !$gateway->cursors && !$gateway->batches, '更新类型触发了初始化、跟踪、入队或平台请求');
$task = $service->start($violation, 'auto');
$id = $task['id'];
verify($task['start_date'] === '2026-09-05' && $task['end_date'] === '2026-12-03', '90 天日期边界不正确');
verify((string)$service->start($violation, 'manual')['id'] === (string)$id && count($service->queued) === 1, '运行中任务未合并');
Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $id)->update(['lease_until' => time() + 90]);
verify(!$service->step($id) && !$gateway->cursors, '重复投递未被租约阻止');
Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $id)->update(['lease_until' => 0]);
for ($steps = 0; $steps < 20 && !$service->step($id); $steps++) {
}
verify($steps < 20, '任务未结束');
$result = $service->results($violation, $id, 'all');
verify($result['task']['status'] == 4 && $result['task']['account_total'] == 4, '代理分页或去重不正确');
verify($gateway->cursors === ['', 'next'], '代理账户没有遍历所有游标页');
verify($result['task']['checked_count'] == 4 && $result['task']['hit_count'] == 1 && $result['task']['failed_count'] == 1, '统计不正确');
verify(max(array_map('count', $gateway->batches)) > 1, '队列未批量调用接口');
$hit = $service->results($violation, $id, 'hit');
verify($hit['total'] == 1 && count($hit['rows'][0]['matches']) == 2, '分页素材没有合并去重');
verify($hit['rows'][0]['matches'][0]['material_id'] === '7683478094251425838', '素材大整数 ID 精度丢失');
verify($hit['rows'][0]['account_name'] === '测试账户', '本地账户信息没有补充');
$failed = $service->results($violation, $id, 'failed');
verify($failed['total'] == 1 && $failed['rows'][0]['attempts'] == 3, '接口错误没有独立重试三次');
$queueBeforeUpdateRetry = count($service->queued);
$rejectedUpdate = false;
try {
    $service->retryFailed($updatedViolation, $id);
} catch (RuntimeException $e) {
    $rejectedUpdate = strpos($e->getMessage(), '仅新增') !== false;
}
verify($rejectedUpdate && count($service->queued) === $queueBeforeUpdateRetry
    && $service->results($updatedViolation, $id, 'failed')['rows'][0]['attempts'] == 3,
    '更新记录无法只读查看已有结果，或从失败重试入口触发了查询');
$safe = $service->results($violation, $id, 'safe');
verify($safe['total'] == 2 && $safe['rows'][0]['status'] == 2, '成功未检出的账户未归入安全／无检测');
verify($service->step($id) && $service->results($violation, $id)['task']['checked_count'] == 4, '重复消费使计数翻倍');
verify($service->start($violation, 'auto')['id'] == $id, '自动排查没有按日去重');
$beforeRetry = count($gateway->batches);
$retried = $service->retryFailed($violation, $id);
verify($retried['id'] == $id && $retried['status'] == 2 && $retried['checked_count'] == 3 && $retried['hit_count'] == 1, '失败重试没有保留成功结果及修正进度');
$service->step($id);
verify($service->delay($id) === 10, '第一次失败没有延迟 10 秒重试');
$service->step($id);
verify($service->delay($id) === 20, '第二次失败没有延迟 20 秒重试');
$queuedBeforeDuplicate = count($service->queued);
verify($service->retryFailed($violation, $id)['id'] == $id && count($service->queued) === $queuedBeforeDuplicate, '重复点击重试产生重复任务');
for ($retrySteps = 0; $retrySteps < 10 && !$service->step($id); $retrySteps++) {
}
foreach (array_slice($gateway->batches, $beforeRetry) as $retryBatch) {
    verify($retryBatch === ['1003'], '仅重试失败账户时查询了已成功账户');
}
verify($retrySteps < 10 && $service->results($violation, $id)['task']['failed_count'] == 1, '手动失败重试没有正确结束');
$next = $service->start($violation, 'manual');
verify($next['id'] != $id, '手动重查没有创建新一轮任务');
verify($service->results($violation)['task']['id'] == $next['id'], '最新任务选择错误');
try {
    $service->results(array_merge($violation, ['material_id' => '123']), $id);
    throw new LogicException('应拒绝不同素材的任务');
} catch (RuntimeException $e) {
    verify(strpos($e->getMessage(), '不属于') !== false, '任务范围校验不正确');
}
Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $next['id'])->update(['update_time' => time() - 181]);
verify($service->recover() === 1 && $service->recover() === 0, '定时恢复没有防止重复入队');
$service->fail($next['id'], '测试结束');
$service->queueAvailable = false;
try {
    $service->start($violation);
    throw new LogicException('应报告入队失败');
} catch (RuntimeException $e) {
    verify(strpos($e->getMessage(), '已保存') !== false, '入队失败没有保留可恢复任务');
}
$waiting = $service->results($violation)['task'];
verify($waiting['status'] == 0, '入队失败任务无法被定时恢复');
Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $waiting['id'])->update(['update_time' => time() - 181]);
$service->queueAvailable = true;
verify($service->recover() === 1, 'Redis 恢复后未重新投递');
$service->fail($waiting['id'], '测试结束');
$gateway->brokenEnumeration = true;
$broken = $service->start($violation);
$service->step($broken['id']);
$service->step($broken['id']);
$service->step($broken['id']);
verify($service->results($violation, $broken['id'])['task']['status'] == 5, '代理范围失败不应显示排查完成');
$gateway->brokenEnumeration = false;
verify($service->retryFailed($violation, $broken['id'])['status'] == 1, '代理范围失败无法手动恢复');
$service->step($broken['id']);
verify($service->results($violation, $broken['id'])['task']['account_total'] == 2, '范围重试没有继续获取账户');

// 使用可控异步 Promise 验证 Pool 的在途数量确实重叠并遵守并发上限。
$inflight = 0;
$peak = 0;
$seenRequests = [];
$handler = function ($request, $options) use (&$inflight, &$peak, &$seenRequests) {
    $inflight++;
    $peak = max($peak, $inflight);
    parse_str($request->getUri()->getQuery(), $params);
    $seenRequests[] = $params;
    $promise = null;
    $promise = new \GuzzleHttp\Promise\Promise(function () use (&$promise, &$inflight) {
        $inflight--;
        $promise->resolve(new \GuzzleHttp\Psr7\Response(200, [], '{"code":0,"data":{"list":[],"page_info":{"total_page":0}}}'));
    });
    return $promise;
};
$client = new \GuzzleHttp\Client(['handler' => $handler]);
$poolGateway = new ViolationMaterialGateway('fake-token', $client);
$poolAccounts = [];
for ($i = 1; $i <= 7; $i++) {
    $poolAccounts[] = ['id' => $i, 'advertiser_id' => '1882796981988555', 'next_page' => 1];
}
$poolResults = $poolGateway->videosBatch($poolAccounts, $violation['material_id'], '2026-09-05', '2026-12-03', 3);
verify(count($poolResults) === 7 && $peak === 3 && $inflight === 0, 'Pool 没有执行受限并发');
verify(strpos($seenRequests[0]['filtering'], '7683478094251425838') !== false, '请求的素材 ID 精度丢失');
verify(ViolationMaterialScan::validId('7683478094251425838') && !ViolationMaterialScan::validId('99999999999999999999'), '整数范围校验不正确');
// 使用正式模板引擎验证模板可编译，来自数据库的账户和素材文本必须转义。
$view = new \think\View(['type' => 'Think', 'tpl_cache' => false, 'cache_path' => RUNTIME_PATH . 'temp/']);
$html = $view->fetch(APP_PATH . 'admin/view/violation/materialdistribution.html', [
    'row' => ['material_id' => '<script>alert(1)</script>', 'advertiser_id' => '1882796981988555', 'score' => 4],
    'scope' => ['agent_id' => '1739518270441480'],
    'sourceCompany' => ['name' => '<img src=x onerror=alert(1)>', 'company_name' => '<script>company</script>'],
    'sourceStatus' => '生效',
    'sourcePenaltyTime' => '2026-12-03 09:40:15',
]);
verify(strpos($html, '<script>alert(1)</script>') === false && strpos($html, '&lt;script&gt;') !== false, '模板没有正确转义文本');

$badGateway = new ViolationMaterialGateway('fake-token', new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
    new \GuzzleHttp\Psr7\Response(200, [], '{"code":40100,"message":"rate limit fake-token"}'),
    new \GuzzleHttp\Psr7\Response(200, [], 'invalid json'),
    new \GuzzleHttp\Psr7\Response(200, [], '{"code":0,"data":{"list":[],"page_info":{"total_page":0}}}'),
]))]));
$mixed = $badGateway->videosBatch(array_slice($poolAccounts, 0, 3), $violation['material_id'], '2026-09-05', '2026-12-03', 3);
verify(isset($mixed[1]['error'], $mixed[2]['error'], $mixed[3]['data']), '一账户失败影响了整批成功结果');
verify(strpos($mixed[1]['error'], 'fake-token') === false && strpos($mixed[1]['error'], '40100') !== false, '平台错误没有保留错误码或泄露 token');
$deniedGateway = new ViolationMaterialGateway('fake-token', new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
    new \GuzzleHttp\Psr7\Response(200, [], '{"code":40002,"message":"no permission"}'),
]))]));
$denied = $deniedGateway->videosBatch(array_slice($poolAccounts, 0, 1), $violation['material_id'], '2026-09-05', '2026-12-03');
verify($denied[1]['retryable'] === false && strpos($denied[1]['error'], '40002') !== false, '平台无权限响应没有标记为永久失败');

// 新素材从首次收到时开始 90 天跟踪，跨天复查并保留历史关联。
Db::name(ViolationMaterialScan::WATCH_TABLE)->where('id', '>', 0)->update(['monitor_until' => 0]);
$watchGateway = new FakeMaterialGateway();
$watchGateway->permanentFailure = true;
$watchService = new TestMaterialScan($watchGateway);
$watchService->clock = (new DateTimeImmutable('2026-12-03 12:00:00', new DateTimeZone('Asia/Shanghai')))->getTimestamp();
$watchedViolation = ['id' => 100, 'advertiser_id' => '1882796981988555', 'material_id' => '123456789', 'type' => 1];
$watched = $watchService->start($watchedViolation, 'auto');
$watch = Db::name(ViolationMaterialScan::WATCH_TABLE)->where('material_id', '123456789')->find();
verify((int)$watch['monitor_until'] === $watchService->clock + 90 * 86400, '跟踪期不是从收到违规起90天');
$watchService->clock += 60;
verify($watchService->start($watchedViolation, 'auto')['id'] == $watched['id'], '重复违规回调没有复用任务');
verify(Db::name(ViolationMaterialScan::WATCH_TABLE)->where('id', $watch['id'])->value('monitor_until') == $watch['monitor_until'], '重复回调延长了跟踪期');
verify(Db::name(ViolationMaterialScan::WATCH_TABLE)->where('id', $watch['id'])->value('next_scan_time') == $watch['next_scan_time'], '重复回调推迟了复查时间');
$watchService->step($watched['id']);
$watchService->step($watched['id']);
$watchService->step($watched['id']);
$live = $watchService->results($watchedViolation, $watched['id'], 'associated');
verify($live['total'] == 1 && $live['watch']['associated_count'] == 1 && $live['task']['status'] == 2, '未完成全量排查时不能看到命中');
verify($live['rows'][0]['detected_in_round'] && !$live['rows'][0]['historical_hit'], '本轮分页中的命中被误标为历史命中');
for ($n = 0; $n < 20 && !$watchService->step($watched['id']); $n++) {}
verify($n < 20, '跟踪首轮未完成');
$failedOnce = $watchService->results($watchedViolation, $watched['id'], 'failed');
verify($failedOnce['rows'][0]['attempts'] == 1, '永久无权限错误仍无效重试');
Db::name('violation')->insertAll([
    ['id' => 1001, 'advertiser_id' => '1882796981988555', 'material_id' => '123456789', 'event_id' => 'event-A', 'score' => 4, 'status' => 4, 'type' => 1, 'create_time' => 1796250000],
    ['id' => 1002, 'advertiser_id' => '1882796981988555', 'material_id' => '123456789', 'event_id' => 'event-A', 'score' => 4, 'status' => 3, 'type' => 2, 'create_time' => 1796250100],
    ['id' => 1003, 'advertiser_id' => '1882796981988555', 'material_id' => '123456789', 'event_id' => 'event-A', 'score' => 4, 'status' => 1, 'type' => 2, 'create_time' => 1796250200],
    ['id' => 1004, 'advertiser_id' => '1002', 'material_id' => '123456789', 'event_id' => 'event-B', 'score' => 8, 'status' => 4, 'type' => 1, 'create_time' => 1796250000],
]);
$penalties = $watchService->results($watchedViolation, $watched['id'], 'associated')['rows'][0]['penalties'];
verify(count($penalties) === 3, '无有效违规单号的记录不应错误合并');
// 正常数字违规单号应合并更新，且不能串到其他账户。
Db::name('violation')->where('id', 'in', [1001, 1002, 1003])->update(['event_id' => '11429300']);
$penalties = $watchService->results($watchedViolation, $watched['id'], 'associated')['rows'][0]['penalties'];
verify(count($penalties) === 1 && $penalties[0]['status'] === 1 && $penalties[0]['score'] === 4 && $penalties[0]['penalty_time'] === 1796250000, '扣分去重、最新申诉状态或扣分入库日期不正确');
$decorated = $watchService->decorateViolations([$watchedViolation]);
verify($decorated[0]['company_name'] === '测试主体' && $decorated[0]['material_scan']['associated_count'] === 1, '列表缺少公司或累计关联账户数');
// 未到复查时间不创建新任务，跨午夜手动提交也复用正在执行的同素材任务。
Db::name(ViolationMaterialScan::WATCH_TABLE)->where('id', $watch['id'])->update(['next_scan_time' => $watchService->clock + 86400]);
verify($watchService->scheduleDue() === 0, '未到复查时间仍调度');
$watchService->testDay = '2026-12-04';
$watchService->clock += 86400;
$watchGateway->omitHits = true;
Db::name('company')->where('advertiser_id', $watchedViolation['advertiser_id'])->update(['agent_id' => '9999']);
verify($watchService->scheduleDue() === 1, '次日未自动创建复查任务');
verify(Db::name(ViolationMaterialScan::TASK_TABLE)->order('id desc')->value('agent_id') === '1739518270441480', '源账户转代理导致定时复查错误的代理');
Db::name('company')->where('advertiser_id', $watchedViolation['advertiser_id'])->update(['agent_id' => '1739518270441480']);
$second = $watchService->results($watchedViolation)['task'];
verify($second['id'] != $watched['id'] && $second['trigger_type'] === 'watch' && $second['start_date'] === '2026-09-06' && $second['end_date'] === '2026-12-04', '复查没有滚动近90天上传日期');
$watchService->testDay = '2026-12-05';
verify($watchService->start($watchedViolation, 'manual')['id'] == $second['id'], '跨午夜启动了同素材并行任务');
for ($n = 0; $n < 20 && !$watchService->step($second['id']); $n++) {}
$history = $watchService->results($watchedViolation, $second['id'], 'associated');
verify($history['total'] == 1 && $history['rows'][0]['historical_hit'] && $history['rows'][0]['status'] === 2, '素材删除后累计关联账户丢失');
verify($watchService->results($watchedViolation, $second['id'], 'hit')['total'] == 0, '本轮无命中仍显示历史命中');
$watchService->clock = (int)$watch['monitor_until'];
Db::name(ViolationMaterialScan::WATCH_TABLE)->where('id', $watch['id'])->update(['next_scan_time' => 0]);
verify($watchService->scheduleDue() === 0 && !$watchService->results($watchedViolation)['watch']['active'], '90天到期后仍自动复查');
// 显式手动重开新周期，累计关联仍保留。
$restart = $watchService->start($watchedViolation, 'manual');
verify($restart['id'] != $second['id'] && $watchService->results($watchedViolation)['watch']['active'], '到期后无法手动重新开启跟踪');

$pageAccount = ['next_page' => 1, 'matches_json' => '[]'];
$pageTask = ['material_id' => $violation['material_id'], 'start_date' => '2026-09-05', 'end_date' => '2026-12-03'];
foreach ([
    ['list' => [], 'page_info' => ['total_page' => 1, 'page' => 2]],
    ['list' => [], 'page_info' => ['total_page' => 500, 'total_number' => 10000]],
    ['list' => [['id' => 'v', 'material_id' => $violation['material_id'], 'create_time' => '2026-09-31']], 'page_info' => ['total_page' => 1]],
] as $badPage) {
    $rejected = false;
    try {
        ViolationMaterialScan::mergePage($pageAccount, $pageTask, $badPage);
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    verify($rejected, '错误页码、查询截断或无效日期被当作有效结果');
}
$worker = new \app\command\WorkViolationMaterialScan();
verify($worker->getDefinition()->getOption('queue')->getDefault() === ViolationMaterialScan::QUEUE, '专用 worker 队列名不正确');
Config::set('queue.expire', 0);
$workerInit = new ReflectionMethod($worker, 'initialize');
$workerInit->setAccessible(true);
$workerInit->invoke($worker, new \think\console\Input([]), new \think\console\Output());
verify(Config::get('queue.expire') === 180, '专用 worker 没有修正 Redis 保留超时');

// 首次近90天初始化：持久化快照、代理+素材去重、按批续跑，先历史再新增。
foreach ([ViolationMaterialScan::ACCOUNT_TABLE, ViolationMaterialScan::TASK_TABLE, ViolationMaterialScan::WATCH_TABLE,
    ViolationMaterialScan::HIT_TABLE, ViolationMaterialBootstrap::TABLE, 'violation'] as $testTable) {
    Db::name($testTable)->where('id', '>', 0)->delete();
}
Db::name('company')->where('advertiser_id', '<>', '')->delete();
Db::name('company')->insertAll([
    ['advertiser_id' => '1882796981988555', 'agent_id' => '1739518270441480', 'name' => '测试账户', 'company_name' => '测试主体'],
    ['advertiser_id' => '1002', 'agent_id' => '1739518270441480', 'name' => '同代理账户', 'company_name' => '测试主体'],
    ['advertiser_id' => '1005', 'agent_id' => '1739518270441481', 'name' => '其他代理账户', 'company_name' => '其他主体'],
]);
$initGateway = new FakeMaterialGateway();
$initGateway->permanentFailure = true;
$initScan = new TestMaterialScan($initGateway);
$initScan->clock = (new DateTimeImmutable('2026-12-03 12:00:00', new DateTimeZone('Asia/Shanghai')))->getTimestamp();
$historyStart = (new DateTimeImmutable('2026-09-05', new DateTimeZone('Asia/Shanghai')))->getTimestamp();
$base = ['advertiser_id' => '1882796981988555', 'material_id' => '8001', 'event_id' => '10001', 'score' => 4, 'status' => 4, 'type' => 1];
Db::name('violation')->insertAll([
    array_merge($base, ['id' => 10, 'create_time' => $historyStart - 1]),
    array_merge($base, ['id' => 11, 'create_time' => $historyStart]),
    array_merge($base, ['id' => 12, 'create_time' => $historyStart + 10]),
    array_merge($base, ['id' => 13, 'create_time' => $historyStart + 20, 'material_id' => '8002', 'type' => 2]),
    array_merge($base, ['id' => 14, 'create_time' => $initScan->clock - 100, 'advertiser_id' => '1002']),
    array_merge($base, ['id' => 15, 'create_time' => $initScan->clock - 50, 'advertiser_id' => '1005']),
    array_merge($base, ['id' => 16, 'create_time' => $initScan->clock - 20, 'material_id' => '0']),
    array_merge($base, ['id' => 17, 'create_time' => $initScan->clock + 1, 'material_id' => '8003']),
]);
Config::set('violation_material_scan.initialize_history', false);
$preexisting = $initScan->start(['id' => 100, 'advertiser_id' => '1882796981988555', 'material_id' => '9002', 'type' => 1]);
Config::set('violation_material_scan.initialize_history', true);
$initializer = new TestMaterialBootstrap($initScan);
verify($initializer->status() === null, '查看状态不应创建初始化快照');
verify(!$initScan->step($preexisting['id']) && !$initGateway->cursors && $initializer->status()['active'],
    'worker 先于定时器启动时没有先建立历史初始化屏障');
$init = $initializer->advance(true, 2);
verify($init['status'] == 1 && $init['record_total'] == 5 && $init['processed_records'] == 2 && $init['task_total'] == 1,
    '初始化近90天范围、快照时间或批量登记不正确');
verify($init['snapshot_max_id'] == 17 && $init['cursor_id'] == 12, '初始化快照或持久化游标不正确');
verify($init['skipped_records'] == 0, '第一批错误跳过记录');
$initialWatch = Db::name(ViolationMaterialScan::WATCH_TABLE)->where('material_id', '8001')->where('agent_id', '1739518270441480')->find();
verify((int)$initialWatch['first_seen'] === $historyStart && (int)$initialWatch['monitor_until'] === $historyStart + 90 * 86400,
    '历史违规跟踪期限没有使用原始入库日期');
verify(!$initScan->step($preexisting['id']) && !$initGateway->cursors && $initScan->delay($preexisting['id']) === 30,
    '历史未完成时普通任务提前执行');
Db::name(ViolationMaterialBootstrap::TABLE)->where('id', 1)->update(['lease_until' => $initScan->clock + 120]);
verify($initializer->advance(true, 2)['cursor_id'] == 12, '重复初始化进程没有被租约阻止');
Db::name(ViolationMaterialBootstrap::TABLE)->where('id', 1)->update(['lease_until' => 0]);
$fresh = ['id' => 18, 'create_time' => $initScan->clock, 'material_id' => '9001'] + $base;
Db::name('violation')->insert($fresh);
verify($initScan->start($fresh, 'auto') === null, '初始化期间新违规未暂缓');
verify(Db::name(ViolationMaterialScan::WATCH_TABLE)->where('material_id', '9001')->count() == 1
    && !Db::name(ViolationMaterialScan::TASK_TABLE)->where('material_id', '9001')->count(), '暂缓新违规没有可靠登记或提前查询');
verify($initScan->decorateViolations([$fresh])[0]['material_scan']['waiting_initialization'], '列表未显示新增等待初始化');
$pendingResult = $initScan->results($fresh, 0, 'associated');
verify($pendingResult['task'] === null && $pendingResult['initialization']['active'], '弹窗没有返回初始化等待状态');
Config::set('violation_material_scan.initialize_history', false);
verify($initScan->start($fresh, 'manual') === null && $initializer->active(), '关闭自动初始化后错误放行已经开始的初始化');
Config::set('violation_material_scan.initialize_history', true);
$init = (new TestMaterialBootstrap($initScan))->advance(true, 1);
verify($init['cursor_id'] == 14 && $init['task_total'] == 1, '进程重启后未从游标续跑，或同代理跨账户素材没有去重');
verify($init['skipped_records'] == 0, '第二批错误跳过记录');
verify(!Db::name(ViolationMaterialScan::WATCH_TABLE)->where('material_id', '8002')->count()
    && !Db::name(ViolationMaterialScan::TASK_TABLE)->where('material_id', '8002')->count(), '历史初始化为更新违规积分建立了跟踪或排查任务');
$initScan->queueAvailable = false;
$init = $initializer->advance(true, 2);
verify($init['cursor_id'] == 14 && $init['last_error'] && $init['task_total'] == 2, '历史任务入队失败丢失游标或未保留任务');
$initScan->queueAvailable = true;
$init = $initializer->advance(true, 2);
verify($init['processed_records'] == 5 && $init['skipped_records'] == 1 && $init['task_total'] == 2,
    '历史去重、失败恢复、不同代理隔离或无效素材跳过不正确：' . json_encode($init, JSON_UNESCAPED_UNICODE));
$init = $initializer->advance(true, 2);
verify($init['status'] == 2 && $init['task_finished'] == 0 && $init['record_total'] == 5,
    '初始化未等待历史平台排查完成，或新流水被加入固定快照');
verify($initScan->scheduleDue() === 0 && !Db::name(ViolationMaterialScan::TASK_TABLE)->where('material_id', '9001')->count(),
    '历史未完成前调度了新增素材');
$initialTasks = Db::name(ViolationMaterialScan::TASK_TABLE)->where('trigger_type', 'init')->select();
foreach ($initialTasks as $initialTask) {
    for ($n = 0; $n < 20 && !$initScan->step($initialTask['id']); $n++) {}
    verify($n < 20, '历史平台排查无法完成');
}
$init = $initializer->advance();
verify($init['status'] == 3 && $init['task_finished'] == 2 && $init['task_failed'] == 2,
    '历史失败项没有保留结果，或重试耗尽后永久阻塞新违规');
$countBefore = Db::name(ViolationMaterialScan::TASK_TABLE)->count();
verify($initScan->scheduleDue() === 1 && Db::name(ViolationMaterialScan::TASK_TABLE)->count() == $countBefore + 1
    && Db::name(ViolationMaterialScan::TASK_TABLE)->where('material_id', '9001')->value('trigger_type') === 'watch',
    '初始化完成后没有自动衔接期间新增的违规');
$queuedBefore = count($initScan->queued);
$initScan->clock += 86400;
$initScan->testDay = '2026-12-04';
$resumed = (new TestMaterialBootstrap($initScan))->advance();
verify($resumed['status'] == 3 && $resumed['snapshot_max_id'] == 17 && $resumed['snapshot_until'] == $init['snapshot_until']
    && count($initScan->queued) === $queuedBefore, '更新或次日运行重复初始化了历史快照');
$initScan->step($preexisting['id']);
verify(Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $preexisting['id'])->value('status') == 1,
    '初始化完成后普通任务仍被阻塞');

// 更新前同一素材正在排查时，初始化接管已有任务，不能产生第二轮。
foreach ([ViolationMaterialScan::ACCOUNT_TABLE, ViolationMaterialScan::TASK_TABLE, ViolationMaterialScan::WATCH_TABLE,
    ViolationMaterialScan::HIT_TABLE, ViolationMaterialBootstrap::TABLE, 'violation'] as $testTable) {
    Db::name($testTable)->where('id', '>', 0)->delete();
}
Config::set('violation_material_scan.initialize_history', false);
$promotionRecord = array_merge($base, ['id' => 20, 'create_time' => $initScan->clock - 100]);
Db::name('violation')->insert($promotionRecord);
$beforeInit = $initScan->start($promotionRecord, 'auto');
Config::set('violation_material_scan.initialize_history', true);
$promoted = (new TestMaterialBootstrap($initScan))->advance();
verify($promoted['status'] == 2 && $promoted['task_total'] == 1
    && Db::name(ViolationMaterialScan::TASK_TABLE)->count() == 1
    && Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $beforeInit['id'])->value('trigger_type') === 'init',
    '初始化没有接管已有的同代理同素材任务');
$initScan->step($beforeInit['id']);
verify(Db::name(ViolationMaterialScan::TASK_TABLE)->where('id', $beforeInit['id'])->value('status') == 1,
    '被初始化接管的任务仍被阻塞');

// 空历史应直接完成，不能使所有新增一直等待。
foreach ([ViolationMaterialScan::ACCOUNT_TABLE, ViolationMaterialScan::TASK_TABLE, ViolationMaterialScan::WATCH_TABLE,
    ViolationMaterialScan::HIT_TABLE, ViolationMaterialBootstrap::TABLE, 'violation'] as $testTable) {
    Db::name($testTable)->where('id', '>', 0)->delete();
}
$emptyInit = (new TestMaterialBootstrap($initScan))->advance();
verify($emptyInit['status'] == 3 && $emptyInit['record_total'] == 0 && $emptyInit['task_total'] == 0,
    '没有历史记录时初始化未正常完成');
Db::name(ViolationMaterialBootstrap::TABLE)->where('id', 1)->delete();
Db::name('violation')->insert(array_merge($base, ['id' => 21, 'type' => 2, 'create_time' => $initScan->clock - 100]));
$queuedBefore = count($initScan->queued);
$updateOnlyInit = (new TestMaterialBootstrap($initScan))->advance();
verify($updateOnlyInit['status'] == 3 && $updateOnlyInit['record_total'] == 0 && $updateOnlyInit['task_total'] == 0
    && count($initScan->queued) === $queuedBefore && !Db::name(ViolationMaterialScan::WATCH_TABLE)->count(),
    '只有更新违规积分时仍进行了历史关联排查或阻塞了初始化完成');
$passed = true;
echo "PASS: 代理全量分页、90天边界、并发上限、分页去重、大整数ID、延迟重试、失败重试、永久权限错误、范围恢复、自动去重、90天跟踪与到期、跨天复查、实时与累计关联、扣分账户隔离、申诉去重、模板转义、重复消费与定时恢复、历史初始化快照与续跑、存量去重、先历史后新增、初始化失败恢复与重启不重扫、仅新增类型触发排查与更新记录只读查看。\n";
