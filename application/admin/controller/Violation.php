<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use app\common\model\Violation as ViolationModel;
use app\common\library\ViolationMaterialScan;
use think\Db;
use think\Session;

/**
 * 违规积分管理
 *
 * @icon fa fa-exclamation-triangle
 * @remark 管理违规积分记录，支持查看违规详情和申诉状态
 */
class Violation extends Backend
{
    /**
     * Violation模型对象
     * @var \app\common\model\Violation
     */
    protected $model = null;

    /**
     * 数据限制字段
     */
    protected $dataLimitField = 'id';

    /**
     * 无需鉴权的接口
     */
    protected $noNeedRight = ['view', 'materialdistribution', 'startmaterialscan'];

    public function _initialize()
    {
        parent::_initialize();
        // 两个新动作沿用菜单权限，不要求额外安装权限节点。
        if (in_array(strtolower($this->request->action()), ['materialdistribution', 'startmaterialscan'], true)
            && !$this->auth->check('violation/index')) {
            $this->error('没有违规积分变动菜单的访问权限');
        }
        $this->model = new ViolationModel;

        $this->view->assign("typeList", $this->model->getTypeList());
        $this->view->assign("statusList", $this->model->getStatusList());
        $this->view->assign("illegalTypeList", $this->model->getIllegalTypeList());
    }

    /**
     * 查看
     */
    public function index()
    {
        //当前是否为关联查询
        $this->relationSearch = false;
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {
                return $this->selectpage();
            }
            
            // 获取搜索参数 - 使用param方法获取
            $searchParams = $this->request->param();
            $advertiserId = isset($searchParams['advertiser_id']) ? trim($searchParams['advertiser_id']) : '';
            $adId = isset($searchParams['ad_id']) ? trim($searchParams['ad_id']) : '';
            $materialId = isset($searchParams['material_id']) ? trim($searchParams['material_id']) : '';
            $status = isset($searchParams['status']) ? $searchParams['status'] : '';

            // 使用Db类构建查询条件
            $where = function ($query) use ($advertiserId, $adId, $materialId, $status) {
                if (!empty($advertiserId)) {
                    $query->where('advertiser_id', 'like', "%{$advertiserId}%");
                }
                if (!empty($adId)) {
                    $query->where('ad_id', 'like', "%{$adId}%");
                }
                if (!empty($materialId)) {
                    $query->where('material_id', 'like', "%{$materialId}%");
                }
                if ($status !== '') {
                    $query->where('status', '=', $status);
                }
            };

            // 获取排序参数
            $sort = $this->request->get('sort', 'id');
            $order = $this->request->get('order', 'desc');
            $offset = $this->request->get('offset', 0);
            $limit = $this->request->get('limit', 10);

            $list = $this->model
                ->where($where)
                ->order($sort, $order)
                ->limit($offset, $limit)
                ->select();

            $typeList = $this->model->getTypeList();
            $statusList = $this->model->getStatusList();
            $illegalTypeList = $this->model->getIllegalTypeList();
            
            foreach ($list as $row) {
                foreach (['advertiser_id', 'ad_id', 'material_id', 'event_id'] as $field) {
                    $row[$field] = (string)$row[$field];
                }
                $row->visible(['id', 'advertiser_id', 'ad_id', 'material_id', 'event_id', 'type', 'score', 'status', 'illegal_type', 'create_time', 'update_time']);
                $row->type_text = $typeList[$row->type] ?? '';
                $row->status_text = $statusList[$row->status] ?? '';
                $row->illegal_type_text = $illegalTypeList[$row->illegal_type] ?? '';
            }
            $rows = array_map(function ($row) { return $row->toArray(); }, $list);
            $rows = (new ViolationMaterialScan())->decorateViolations($rows);
            $result = array("total" => $this->model->where($where)->count(), "rows" => $rows);

            return json($result);
        }
        
        // 传递权限配置到视图
        $this->assignconfig('operateView', $this->auth->check('violation/view'));
        $this->assignconfig('operateMaterialScan', $this->auth->check('violation/index'));
        
        return $this->view->fetch();
    }

    /**
     * 查看详情
     */
    public function view()
    {
        $id = $this->request->param('id', 0, 'intval');
        $row = $this->model->find($id);
        
        if (!$row) {
            $this->error('记录不存在');
        }
        
        $typeList = $this->model->getTypeList();
        $statusList = $this->model->getStatusList();
        $illegalTypeList = $this->model->getIllegalTypeList();
        
        $this->view->assign('row', $row);
        $this->view->assign('typeList', $typeList);
        $this->view->assign('statusList', $statusList);
        $this->view->assign('illegalTypeList', $illegalTypeList);
        
        return $this->view->fetch();
    }

    public function materialdistribution()
    {
        $row = $this->scanViolation();
        $service = new ViolationMaterialScan();
        try {
            if ($this->request->isAjax()) {
                return json($service->results($row, $this->request->get('task_id/d', 0),
                    $this->request->get('mode/s', 'associated'), $this->request->get('offset/d', 0), $this->request->get('limit/d', 20)));
            }
            $scope = $service->scope($row);
        } catch (\Exception $e) {
            $this->error($this->scanErrorMessage($e));
        }
        $token = Session::get('__violation_material_token__');
        if (!$token) {
            $token = bin2hex(random_bytes(24));
            Session::set('__violation_material_token__', $token);
        }
        $this->assignconfig('scanViolationId', (int)$row['id']);
        $this->assignconfig('scanCanStart', (int)$row['type'] === 1);
        $this->assignconfig('scanToken', $token);
        $this->view->assign('row', $row);
        $this->view->assign('scope', $scope);
        $company = Db::name('company')->where('advertiser_id', (string)$row['advertiser_id'])->field('name,company_name')->find();
        $this->view->assign('sourceCompany', $company ?: ['name' => '', 'company_name' => '']);
        $this->view->assign('sourceStatus', $this->model->getStatusList()[$row['status']] ?? '未知');
        $this->view->assign('sourcePenaltyTime', empty($row['create_time']) ? '未知' : date('Y-m-d H:i:s', $row['create_time']));
        return $this->view->fetch();
    }

    public function startmaterialscan()
    {
        if (!$this->request->isPost()) {
            $this->error('请通过 POST 提交排查任务');
        }
        $token = $this->request->post('scan_token');
        $stored = Session::get('__violation_material_token__');
        if (!is_string($token) || !is_string($stored) || !hash_equals($stored, $token)) {
            $this->error('页面校验已失效，请重新打开素材分布窗口');
        }
        $row = $this->scanViolation();
        try {
            $service = new ViolationMaterialScan();
            $task = $this->request->post('retry_failed/d', 0) === 1
                ? $service->retryFailed($row, $this->request->post('task_id/d', 0))
                : $service->start($row, 'manual');
        } catch (\Exception $e) {
            $this->error($this->scanErrorMessage($e));
        }
        $this->success($task ? '排查任务已提交' : '已登记，历史初始化完成后自动排查', null, ['task_id' => $task ? (int)$task['id'] : 0]);
    }

    protected function scanViolation()
    {
        $id = $this->request->param('id/d', 0);
        $row = $id > 0 ? $this->model->find($id) : null;
        if (!$row) {
            $this->error('违规记录不存在');
        }
        return $row->toArray();
    }

    protected function scanErrorMessage(\Exception $e)
    {
        if ($e instanceof \think\exception\DbException || $e instanceof \PDOException) {
            return '排查数据暂不可用，请确认已部署违规素材排查的五张数据表及数据库连接正常';
        }
        return $e->getMessage();
    }
}
