<?php
/** 只读验证，不连接业务数据库、不写入队列。Token 只从标准输入读取。 */
define('APP_PATH', dirname(__DIR__) . '/application/');
require dirname(__DIR__) . '/thinkphp/base.php';
\think\Loader::addNamespace('app', APP_PATH);

use app\common\library\ViolationMaterialScan;
use jlqc\ViolationMaterialGateway;

$options = getopt('', ['advertiser:', 'material:', 'agent:', 'max-accounts:', 'concurrency:', 'enumerate-only']);
$sourceId = $options['advertiser'] ?? '';
$materialId = $options['material'] ?? '';
$agentId = $options['agent'] ?? '';
if (!ViolationMaterialScan::validId($sourceId) || !ViolationMaterialScan::validId($materialId)
    || ($agentId !== '' && !ViolationMaterialScan::validId($agentId))) {
    fwrite(STDERR, "用法：php scripts/violation-material-probe.php --advertiser=账户ID --material=素材ID [--agent=代理ID --max-accounts=20] [--concurrency=5]\n");
    exit(1);
}
fwrite(STDERR, "Access Token (stdin):\n");
$token = trim(fgets(STDIN));
if ($token === '') {
    fwrite(STDERR, "未提供 Access Token\n");
    exit(1);
}
$gateway = new ViolationMaterialGateway($token);
$started = microtime(true);
$limit = max(0, (int)($options['max-accounts'] ?? 20));
$concurrency = max(1, min(10, (int)($options['concurrency'] ?? 5)));
$end = new DateTimeImmutable('today', new DateTimeZone('Asia/Shanghai'));
$task = ['material_id' => $materialId, 'start_date' => $end->modify('-89 days')->format('Y-m-d'), 'end_date' => $end->format('Y-m-d')];
$ids = [$sourceId => $sourceId];
$enumerated = 0;
$scopeComplete = !$agentId;
try {
    if ($agentId !== '') {
        $ids = [];
        $cursor = '';
        $seen = [];
        do {
            if (isset($seen[$cursor])) {
                throw new RuntimeException('代理账户列表分页游标重复');
            }
            $seen[$cursor] = true;
            $data = $gateway->accounts($agentId, $cursor);
            if (!isset($data['advertiser_ids'], $data['cursor_page_info']['has_more']) || !is_array($data['advertiser_ids'])) {
                throw new RuntimeException('代理账户列表响应格式异常');
            }
            foreach ($data['advertiser_ids'] as $id) {
                if (!ViolationMaterialScan::validId($id)) {
                    throw new RuntimeException('代理返回无效账户 ID');
                }
                $ids[(string)$id] = (string)$id;
            }
            $hasMore = (bool)$data['cursor_page_info']['has_more'];
            $cursor = (string)($data['cursor_page_info']['cursor'] ?? '');
            if ($hasMore && $cursor === '') {
                throw new RuntimeException('代理账户列表缺少下一页游标');
            }
            fwrite(STDERR, '已获取代理账户：' . count($ids) . "\n");
            if ($limit > 0 && count($ids) >= $limit && $hasMore) {
                break;
            }
        } while ($hasMore);
        $enumerated = count($ids);
        $scopeComplete = !$hasMore && ($limit === 0 || count($ids) <= $limit);
        $sourceInScope = isset($ids[$sourceId]);
        // 优先验证已知源账户，但不将不在代理返回范围内的账户混入代理结果。
        if (isset($ids[$sourceId])) {
            $ids = [$sourceId => $sourceId] + $ids;
        }
        if ($limit > 0) {
            $ids = array_slice($ids, 0, $limit, true);
        }
    }
    if (isset($options['enumerate-only'])) {
        echo json_encode(['agent_id' => (string)$agentId, 'enumerated_accounts' => $enumerated,
            'scope_complete' => $scopeComplete, 'source_in_scope' => $sourceInScope ?? true,
            'elapsed_seconds' => round(microtime(true) - $started, 3)], JSON_PRETTY_PRINT) . "\n";
        exit(0);
    }
    $pending = [];
    foreach ($ids as $id) {
        $pending[$id] = ['id' => (string)$id, 'advertiser_id' => (string)$id, 'next_page' => 1, 'matches_json' => '[]', 'attempts' => 0];
    }
    $hits = [];
    $failed = [];
    $requests = 0;
    while ($pending) {
        $batch = array_slice($pending, 0, $concurrency * 2, true);
        $results = $gateway->videosBatch(array_values($batch), $materialId, $task['start_date'], $task['end_date'], $concurrency);
        $requests += count($batch);
        foreach ($batch as $id => $account) {
            $result = $results[$account['id']] ?? ['error' => '缺少接口结果'];
            try {
                if (isset($result['error'])) {
                    throw new RuntimeException($result['error']);
                }
                $update = ViolationMaterialScan::mergePage($account, $task, $result['data']);
                if ($update['status'] === 0) {
                    unset($pending[$id]);
                    $pending[$id] = array_merge($account, $update);
                } else {
                    unset($pending[$id]);
                    if ($update['status'] === 1) {
                        $hits[] = ['advertiser_id' => (string)$id, 'matches' => array_values(json_decode($update['matches_json'], true))];
                    }
                }
            } catch (RuntimeException $e) {
                $failed[] = ['advertiser_id' => (string)$id, 'error' => $e->getMessage()];
                unset($pending[$id]);
            }
        }
        fwrite(STDERR, '已完成账户：' . (count($ids) - count($pending)) . '/' . count($ids) . '，素材请求：' . $requests . "\n");
    }
    echo json_encode([
        'agent_id' => (string)$agentId, 'source_advertiser_id' => (string)$sourceId,
        'material_id' => (string)$materialId, 'start_date' => $task['start_date'], 'end_date' => $task['end_date'],
        'scope_complete' => $scopeComplete, 'enumerated_accounts' => $enumerated,
        'source_in_scope' => $sourceInScope ?? true,
        'queried_accounts' => count($ids), 'video_requests' => $requests, 'concurrency' => $concurrency,
        'elapsed_seconds' => round(microtime(true) - $started, 3),
        'hit_accounts' => count($hits), 'safe_accounts' => count($ids) - count($hits) - count($failed),
        'hits' => $hits, 'failed' => $failed,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($failed ? 2 : 0);
} catch (Throwable $e) {
    // 不输出堆栈、请求 headers 或 token。
    fwrite(STDERR, "验证未完成：" . str_replace($token, '[redacted]', $e->getMessage()) . "\n");
    exit(1);
}
