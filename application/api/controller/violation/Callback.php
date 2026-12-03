<?php

namespace app\api\controller\violation;

use app\api\controller\fission\AuthTokenUtil;
use app\common\library\ViolationMaterialScan;
use jlqc\FundManagement;
use qywx\Api;
use think\Cache;
use think\Config;
use think\Db;
use think\Env;
use think\Exception;
use think\response\Json;

class Callback
{

    protected $status = [
        "APPEAL" => 1,
        "FAILAPPEAL" => 2,
        "ONAPPEAL" => 3,
        "VALID" => 4,
    ];

    protected $illegal_type = [
        "ONECLASS" => 1,
        "TWOTHREECLASS" => 2,
    ];


    protected $event = [
        "INSERT" => 1,
        "UPDATE" => 2,
    ];

    /**
     * 违规积分回调
     * 类型：adv.violation.score_qianchuan
     * url:https://open.oceanengine.com/labels/12/docs/1809815674614937?origin=left_nav
     *
     * @return Json
     */
    public function violation(): Json
    {
        $params = input();

        // 验证webhook
        if (isset($params['event']) && $params['event'] == "verify_webhook") {
            $challenge = $_GET['challenge'];
            return $this->responseJson(200, "ok", ["challenge" => (int)$challenge]);
        }

        // 获取签名密钥
        $secret_key = Env::get('dmc_spi.material_violation_api');
        if (!$secret_key) {
            \think\Log::error("千川spi密钥没设置");
            return $this->responseJson(400, "invalid signature");
        }

        // 验证签名
        $util = new AuthTokenUtil($secret_key);
        $request = \think\Request::instance();
        $headers = $request->header();
        $body = $request->getInput();
        $signature = $headers['x-open-signature'] ?? '';

        $is_valid_token = $util->is_valid_token($body, $signature);

        if (!$is_valid_token) {
            return $this->responseJson(400, "invalid signature");
        }


        $data = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        $info = json_decode($data['data'], true, 512, JSON_BIGINT_AS_STRING);
        $content = json_decode($info['content'], true, 512, JSON_BIGINT_AS_STRING);
        \think\Log::write("违规积分回调参数：".json_encode($data), 'wgjf');
        $insert = [
            "advertiser_id" => $content['advertiser_id'] ?? 0,
            "ad_id" => $content['ad_id'] ?? 0,
            "material_id" => $content['material_id'] ?? 0,
            "event_id" => $content['event_id'] ?? 0,
            "violation_evidence_img" => $content['violation_evidence_img'] ?? NULL,
            "type" => $this->event[$info['event']] ?? 0,
            "score" => $content['score'],
            "reject_reason" => $content['reject_reason'],
            "status" => $this->status[$content['status']] ?? 0,
            "illegal_type" => $this->illegal_type[$content['illegal_type']] ?? 0,
            "create_time" => time()
        ];
        $violationId = Db::name('violation')->insertGetId($insert);
        // 回调只创建本地任务，跨账户接口查询由队列执行。
        if (Config::get('violation_material_scan.auto_enabled')
            && (int)$insert['type'] === 1 && (int)$insert['status'] === 4
            && ViolationMaterialScan::validId($insert['material_id'])
            && ViolationMaterialScan::validId($insert['advertiser_id'])) {
            try {
                (new ViolationMaterialScan())->start($insert + ['id' => $violationId], 'auto');
            } catch (\Throwable $e) {
                \think\Log::error('违规素材自动排查创建异常，记录 ' . $violationId . '：' . $e->getMessage());
            }
        }
        try {
            if (in_array($insert['status'],[1,4])){
                $prefix = $insert['status'] == 4 ? '扣分' : '撤销';
                $subject_name = Db::name('company')->where(['advertiser_id'=>$insert['advertiser_id']])->value('company_name');
                $type = $insert['illegal_type'] == 1 ? '一类违规' : '二类违规';
                $msg = "主体名称：".$subject_name."\n千川ID：".$insert['advertiser_id']."\n积分变动($prefix)：".$insert['score']."\n违规类型：".$type;
                $res = FundManagement::get_score_total([
                    'advertiser_id' => $insert['advertiser_id'],
                    'business_line' => 'QIANCHUAN'
                ]);
                if ($res['code'] === 0){
                    $one_class = 0;
                    $two_three_class = 0;
                    foreach ($res['data']['score_info_list'] as $key){
                        if ($key['year'] != date('Y')){
                            continue;
                        }
                        if ($key['illegal_type'] == 'ONECLASS'){
                            $one_class += $key['score'];
                        }else{
                            $two_three_class += $key['score'];
                        }
                    }
                    $msg .= "\n一类违规累计：".$one_class."分\n二类违规累计：".$two_three_class."分";
                }
                Api::send_application_messages('WuZhongJie|wzj|duanli|TanHuiTing', $msg);
            }
        }catch (Exception $e){
            \think\Log::error("违规积分消息推送异常: " . $e->getMessage());
        }



        return $this->responseJson(200, "ok");
    }

    /**
     * 返回标准JSON响应
     *
     * @param int $statusCode
     * @param string $statusMessage
     * @param array $data
     * @return Json
     */
    private function responseJson(int $statusCode, string $statusMessage, array $data = []): Json
    {
        $responseData = [
            "base_resp" => [
                "status_code" => $statusCode,
                "status_message" => $statusMessage
            ]
        ];
        $responseData = array_merge($responseData, $data);
        return json($responseData);
    }


}
