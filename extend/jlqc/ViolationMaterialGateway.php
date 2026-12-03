<?php

namespace jlqc;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Pool;
use think\Cache;
use think\Config;

/**
 * 违规素材分布查询，只读取平台数据。
 */
class ViolationMaterialGateway
{
    protected $client;
    protected $token;
    protected static $nextRequestAt = 0;

    public function __construct($token = null, ClientInterface $client = null)
    {
        $this->token = $token;
        $this->client = $client ?: new Client();
    }

    public function accounts($agentId, $cursor)
    {
        $params = ['advertiser_id' => (int)$agentId, 'count' => 100];
        if ($cursor !== '') {
            $params['cursor'] = $cursor;
        }
        return $this->request('/open_api/2/agent/advertiser/select/', $params);
    }

    public function videos($advertiserId, $materialId, $startDate, $endDate, $page)
    {
        return $this->request('/open_api/v1.0/qianchuan/video/get/', $this->videoParams($advertiserId, $materialId, $startDate, $endDate, $page));
    }

    protected function videoParams($advertiserId, $materialId, $startDate, $endDate, $page)
    {
        return [
            'advertiser_id' => (int)$advertiserId,
            'filtering' => json_encode([
                'material_ids' => [(int)$materialId],
                'start_time' => $startDate,
                'end_time' => $endDate,
            ]),
            'page' => (int)$page,
            'page_size' => 20,
        ];
    }

    /** 每个账户只取一页，Pool 限制同时在途请求数；单个账户失败不会丢弃整批结果。 */
    public function videosBatch(array $accounts, $materialId, $startDate, $endDate, $concurrency = 5)
    {
        $token = $this->accessToken();
        $results = [];
        $requests = function () use ($accounts, $materialId, $startDate, $endDate, $token) {
            foreach ($accounts as $account) {
                yield $account['id'] => function () use ($account, $materialId, $startDate, $endDate, $token) {
                    $this->throttle();
                    return $this->client->requestAsync('GET', 'https://api.oceanengine.com/open_api/v1.0/qianchuan/video/get/',
                        $this->options($this->videoParams($account['advertiser_id'], $materialId, $startDate, $endDate, $account['next_page']), $token));
                };
            }
        };
        $pool = new Pool($this->client, $requests(), [
            'concurrency' => max(1, min(10, (int)$concurrency)),
            'fulfilled' => function ($response, $key) use (&$results, $token) {
                try {
                    $results[$key] = ['data' => $this->decode((string)$response->getBody(), $token)];
                } catch (\RuntimeException $e) {
                    // 账户无权限不能靠重复请求恢复，保留失败状态供媒介查看。
                    $results[$key] = ['error' => $e->getMessage(), 'retryable' => !in_array((int)$e->getCode(), [40002], true)];
                }
            },
            'rejected' => function ($reason, $key) use (&$results) {
                $results[$key] = ['error' => $this->networkError($reason)];
            },
        ]);
        $pool->promise()->wait();
        return $results;
    }

    protected function accessToken()
    {
        $token = $this->token === null ? Cache::get('qc_access_token') : $this->token;
        if (!$token) {
            throw new \RuntimeException('千川授权令牌不存在，请先刷新授权');
        }
        return $token;
    }

    protected function throttle()
    {
        $rate = max(0, min(50, (int)Config::get('violation_material_scan.max_requests_per_second')));
        if (!$rate) {
            return;
        }
        $wait = self::$nextRequestAt - microtime(true);
        if ($wait > 0) {
            usleep((int)ceil($wait * 1000000));
        }
        self::$nextRequestAt = microtime(true) + 1 / $rate;
    }

    protected function options(array $params, $token)
    {
        return [
            'headers' => ['Access-Token' => $token], 'query' => $params,
            'connect_timeout' => 5, 'timeout' => 20,
            // 禁止带授权头跳转到其他域名。
            'allow_redirects' => false,
        ];
    }

    protected function request($path, array $params)
    {
        $token = $this->accessToken();
        try {
            $response = $this->client->request('GET', 'https://api.oceanengine.com' . $path, $this->options($params, $token));
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            // 异常中的请求信息可能包含授权头，不写入原始异常。
            throw new \RuntimeException($this->networkError($e));
        }
        return $this->decode((string)$response->getBody(), $token);
    }

    protected function decode($body, $token)
    {
        // 平台素材 ID 超出 JavaScript 安全整数范围，入库和输出始终保留字符串。
        $result = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($result) || !isset($result['code'])) {
            throw new \RuntimeException('千川接口响应格式异常');
        }
        if ((string)$result['code'] !== '0') {
            $message = '千川接口错误 ' . $result['code'] . '：' . ($result['message'] ?? '查询失败');
            throw new \RuntimeException(mb_substr(str_replace($token, '[redacted]', $message), 0, 500, 'UTF-8'), (int)$result['code']);
        }
        if (!isset($result['data']) || !is_array($result['data'])) {
            throw new \RuntimeException('千川接口缺少查询结果');
        }
        return $result['data'];
    }

    protected function networkError($reason)
    {
        $context = is_object($reason) && method_exists($reason, 'getHandlerContext') ? $reason->getHandlerContext() : [];
        $errno = (int)($context['errno'] ?? 0);
        if (in_array($errno, [60, 77], true)) {
            return '千川接口 TLS 证书校验失败，请配置 PHP 的 curl.cainfo（cURL ' . $errno . '）';
        }
        if (is_object($reason) && method_exists($reason, 'getResponse') && $reason->getResponse()) {
            return '千川接口 HTTP ' . (int)$reason->getResponse()->getStatusCode() . '，请稍后重试';
        }
        return '千川接口网络请求失败' . ($errno ? '（cURL ' . $errno . '）' : '') . '，请稍后重试';
    }
}
