define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    function escapeText(value) {
        return $('<span>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'violation/index' + location.search,
                    view_url: 'violation/view',
                    table: 'violation',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                escape: false, // 各列自行转义，避免 Bootstrap Table 预转义后重复显示实体。
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: 'ID', sortable: true},
                        {field: 'company_name', title: '公司名称', operate: false, formatter: escapeText},
                        {field: 'advertiser_id', title: '千川账户', operate: 'LIKE', formatter: function (value, row) {
                            return escapeText(row.account_name) + '<br><span class="text-muted">' + escapeText(value) + '</span>';
                        }},
                        {field: 'ad_id', title: '广告ID', operate: 'LIKE', visible: false, formatter: escapeText},
                        {field: 'material_id', title: '违规素材ID', operate: 'LIKE', formatter: function (value, row) {
                            if (!Config.operateMaterialScan || !/^[1-9][0-9]*$/.test(String(value))) return escapeText(value);
                            return '<a href="javascript:;" class="btn-material-distribution" data-id="' + row.id + '">' + escapeText(value) + '</a>';
                        }},
                        {field: 'material_scan', title: '关联账户', operate: false, formatter: function (value, row) {
                            if (!/^[1-9][0-9]*$/.test(String(row.material_id))) return '<span class="text-muted">无素材ID</span>';
                            if (row.scan_unavailable) return '<span class="text-muted">待启用</span>';
                            var text = value ? '累计 ' + Number(value.associated_count) + ' 个账户' : (Number(row.type) === 1 ? '未排查' : '更新记录');
                            var detail = value && value.waiting_initialization ? '等待历史初始化' : (value && value.task_status !== null && value.task_status < 3
                                ? '排查中 ' + Number(value.checked_count) + '/' + Number(value.account_total)
                                : (value && value.active ? '90天跟踪中' : (value ? '跟踪已结束' : (Number(row.type) === 1 ? '点击查看或开始排查' : '不触发关联排查'))));
                            return '<a href="javascript:;" class="btn-material-distribution" data-id="' + row.id + '">' + text + '</a><br><small class="text-muted">' + detail + '</small>';
                        }},
                        {field: 'event_id', title: '违规单ID', operate: 'LIKE', formatter: escapeText},
                        {
                            field: 'type', 
                            title: '类型', 
                            searchList: {"1": "新增违规积分", "2": "更新违规积分"},
                            formatter: function (value, row, index) {
                                var typeClass = ['label-info', 'label-warning'][value - 1] || 'label-default';
                                var typeText = ['新增违规积分', '更新违规积分'][value - 1] || '';
                                return '<span class="label ' + typeClass + '">' + typeText + '</span>';
                            }
                        },
                        {
                            field: 'score', 
                            title: '扣罚分值', 
                            formatter: function (value, row, index) {
                                return '<span class="label label-danger">' + escapeText(value) + ' 分</span>';
                            }
                        },
                        {
                            field: 'status', 
                            title: '状态', 
                            searchList: {"1": "已申诉(失效)", "2": "申诉失败", "3": "申诉中", "4": "生效"},
                            formatter: function (value, row, index) {
                                var statusClass = {'1': 'label-default', '2': 'label-success', '3': 'label-warning', '4': 'label-primary'}[value] || 'label-default';
                                var statusText = {'1': '已申诉(失效)', '2': '申诉失败', '3': '申诉中', '4': '生效'}[value] || '';
                                return '<span class="label ' + statusClass + '">' + statusText + '</span>';
                            }
                        },
                        {
                            field: 'illegal_type', 
                            title: '违规类型', 
                            searchList: {"1": "一类违规", "2": "二类违规"},
                            formatter: function (value, row, index) {
                                if (!value) return '<span class="text-muted">-</span>';
                                var illegalTypeClass = ['label-danger', 'label-warning'][value - 1] || 'label-default';
                                var illegalTypeText = ['一类违规', '二类违规'][value - 1] || '';
                                return '<span class="label ' + illegalTypeClass + '">' + illegalTypeText + '</span>';
                            }
                        },
                        {
                            field: 'create_time', 
                            title: '变动入库时间',
                            operate:'RANGE', 
                            addclass:'datetimerange', 
                            autocomplete:false, 
                            formatter: Table.api.formatter.datetime
                        },
                        {
                            field: 'update_time', 
                            title: '更新时间', 
                            visible: false,
                            operate:'RANGE', 
                            addclass:'datetimerange', 
                            autocomplete:false, 
                            formatter: Table.api.formatter.datetime
                        },
                        {
                            field: 'operate', 
                            title: '操作', 
                            table: table, 
                            events: Table.api.events.operate, 
                            formatter: function (value, row, index) {
                                var buttons = [];
                                if (Config.operateView) {
                                    buttons.push('<a href="javascript:;" class="btn btn-xs btn-success btn-view-one" data-id="' + row.id + '"><i class="fa fa-eye"></i> 查看</a>');
                                }
                                if (Config.operateMaterialScan && /^[1-9][0-9]*$/.test(String(row.material_id))) {
                                    buttons.push('<a href="javascript:;" class="btn btn-xs btn-primary btn-material-distribution" data-id="' + row.id + '"><i class="fa fa-search"></i> 关联账户</a>');
                                }
                                return buttons.join(' ');
                            }
                        }
                    ]
                ]
            });

            // 为表格绑定事件
            Table.api.bindevent(table);

            // 标签页切换事件 - 状态筛选
            $(document).on('click', '.nav-tabs li a', function () {
                var value = $(this).data('value');
                var field = $(this).closest('ul').data('field');
                var params = {};
                
                // 获取其他筛选条件
                var advertiser_id = $('#advertiser_id').val();
                var ad_id = $('#ad_id').val();
                var material_id = $('#material_id').val();
                
                if (advertiser_id) {
                    params['advertiser_id'] = advertiser_id;
                }
                if (ad_id) {
                    params['ad_id'] = ad_id;
                }
                if (material_id) {
                    params['material_id'] = material_id;
                }
                
                // 状态筛选
                if (field === 'status' && value) {
                    params['status'] = value;
                }
                
                table.bootstrapTable('refresh', {query: params});
            });

            // 搜索按钮事件
            $(document).on('click', '.btn-search', function () {
                var params = {};
                var advertiser_id = $('#advertiser_id').val();
                var ad_id = $('#ad_id').val();
                var material_id = $('#material_id').val();
                
                if (advertiser_id) {
                    params['advertiser_id'] = advertiser_id;
                }
                if (ad_id) {
                    params['ad_id'] = ad_id;
                }
                if (material_id) {
                    params['material_id'] = material_id;
                }
                
                table.bootstrapTable('refresh', {query: params});
            });

            // 重置按钮事件
            $(document).on('click', '.btn-reset', function () {
                $('#advertiser_id').val('');
                $('#ad_id').val('');
                $('#material_id').val('');
                table.bootstrapTable('refresh', {query: {}});
            });

            // 回车搜索
            $(document).on('keypress', '#advertiser_id, #ad_id, #material_id', function (e) {
                if (e.which === 13) {
                    $('.btn-search').trigger('click');
                }
            });

            // 查看详情按钮事件
            $(document).on('click', '.btn-material-distribution', function () {
                Fast.api.open('violation/materialdistribution?id=' + encodeURIComponent($(this).attr('data-id')), '违规素材关联账户', {area: ['96%', '92%'], callback: function () {
                    table.bootstrapTable('refresh', {silent: true});
                }});
            });

            $(document).on('click', '.btn-view-one', function () {
                var id = $(this).data('id');
                Fast.api.open('violation/view?id=' + id, '违规详情', {
                    callback: function (data) {
                        table.bootstrapTable('refresh');
                    }
                });
            });

            // 工具栏查看按钮事件
            $(document).on('click', '.btn-view', function () {
                var ids = Table.api.selectedids(table);
                if (ids.length === 0) {
                    Layer.msg('请选择至少一条记录');
                    return false;
                }
                if (ids.length > 1) {
                    Layer.msg('只能查看一条记录');
                    return false;
                }
                Fast.api.open('violation/view?id=' + ids[0], '违规详情', {
                    callback: function (data) {
                        table.bootstrapTable('refresh');
                    }
                });
            });
        },
        view: function () {
            Controller.api.bindevent();
        },
        materialdistribution: function () {
            var table = $('#distribution-table');
            var startButton = $('#start-material-scan');
            var retryButton = $('#retry-material-scan');
            var taskId = 0;
            var followLatest = true;
            var pollTimer = null;
            var disposed = false;
            var active = false;
            var submitting = false;
            var initializing = false;
            var canStart = Config.scanCanStart === true;
            var taskStatus = {0: '排队中', 1: '获取代理账户中', 2: '排查中', 3: '本轮完成', 4: '本轮完成，部分账户失败', 5: '排查失败'};
            var accountStatus = {0: '待完成', 1: '检测到素材', 2: '安全／无检测', 3: '查询失败'};
            function escape(value) {
                return escapeText(value);
            }
            function timeText(value) {
                return value ? Table.api.formatter.datetime(value) : '—';
            }
            function stopPoll() {
                clearTimeout(pollTimer);
                pollTimer = null;
            }
            function refresh() {
                stopPoll();
                if (!disposed) {
                    table.bootstrapTable('refresh', {silent: true});
                }
            }
            function renderTask(task, watch, initialization) {
                stopPoll();
                active = !!task && Number(task.status) < 3;
                initializing = !!initialization && initialization.active;
                $('#initialization-summary').text(initialization ? (initializing ? '正在初始化近90天历史违规：' : '历史初始化已完成：')
                    + '流水 ' + initialization.processed_records + '/' + initialization.record_total
                    + '，去重素材排查 ' + initialization.task_finished + '/' + initialization.task_total
                    + '，含失败项 ' + initialization.task_failed + '，无效数据跳过 ' + initialization.skipped_records
                    + (initializing ? '。新违规已登记，历史排查结束后自动执行。' : '')
                    + (initialization.last_error ? ' ' + initialization.last_error : '') : '');
                startButton.prop('disabled', !canStart || active || submitting || initializing).text(!canStart ? '更新记录不发起排查' : (active ? '本轮排查中' : (initializing ? '等待历史初始化' : (watch && watch.active ? '立即重新排查' : '排查并跟踪90天'))));
                retryButton.prop('disabled', !canStart || submitting || !task || [4, 5].indexOf(Number(task.status)) < 0)
                    .text(task && Number(task.status) === 5 ? '重试获取账户' : '仅重试失败账户');
                $('#metric-associated').text(watch ? watch.associated_count : 0);
                $('#watch-summary').text(watch ? (watch.active ? '持续跟踪至 ' : '跟踪已于 ') + timeText(watch.monitor_until)
                    + (watch.active ? '。每 ' + Math.round(Number(watch.rescan_interval) / 3600) + ' 小时复查，下次 ' + timeText(watch.next_scan_time) : ' 结束。可手动重新开启。')
                    : (canStart ? '收到新违规后自动开始，首次排查后默认每天复查，持续90天。' : '更新违规积分记录不触发关联排查，可查看同素材已有的结果。'));
                if (!task) {
                    $('#scan-summary').text(!canStart ? '更新记录只展示已有结果，当前素材暂无排查记录。' : (initializing ? '历史初始化进行中，本素材等待排查。' : '暂无排查记录，点击“排查并跟踪90天”开始。'));
                    $('#scan-error').text(watch && watch.last_error ? watch.last_error : '');
                    $('#scan-verdict').text('');
                    $('#metric-hit, #metric-checked, #metric-failed').text('—');
                    $('#scan-eta').text('');
                    $('#scan-progress').css('width', '0%').attr('aria-valuenow', 0);
                    if (!disposed) pollTimer = setTimeout(refresh, initializing ? 3000 : 30000);
                    return;
                }
                taskId = Number(task.id);
                var total = Number(task.account_total);
                var checked = Number(task.checked_count);
                var percent = total ? Math.min(100, Math.floor(checked * 100 / total)) : (Number(task.status) === 3 ? 100 : 0);
                $('#metric-hit').text(Number(task.hit_count));
                $('#metric-checked').text(checked + ' / ' + total);
                $('#metric-failed').text(Number(task.failed_count));
                $('#scan-summary').text(taskStatus[task.status] + '，上传日期范围 ' + task.start_date + ' 至 ' + task.end_date
                    + '。安全／无检测 ' + Math.max(0, checked - Number(task.hit_count) - Number(task.failed_count)) + ' 个账户。');
                $('#scan-eta').text(active ? (task.eta_seconds ? '按当前速度预计还需约 ' + Math.max(1, Math.ceil(task.eta_seconds / 60)) + ' 分钟，随平台响应动态调整。'
                    : '正在估算剩余时间。万户代理全量排查通常需要数十分钟，命中结果会陆续显示。') : '本轮结束于 ' + timeText(task.finish_time));
                $('#scan-error').text(task.last_error || (watch && watch.last_error) || (active ? '任务由队列执行，结果自动刷新。' : ''));
                $('#scan-verdict').text(Number(task.status) === 3 && Number(task.hit_count) === 0
                    ? '本次查询范围内未检测到该素材，判定：安全／无检测。'
                    : (Number(task.hit_count) > 0 ? '已有 ' + task.hit_count + ' 个账户检测到该素材，可在下方查看。' : ''));
                $('#scan-progress').css('width', percent + '%').attr('aria-valuenow', percent);
                if (!disposed) {
                    // 跟随最新任务，复查启动后无需关窗重开。
                    pollTimer = setTimeout(refresh, active || initializing ? 3000 : 30000);
                }
            }
            startButton.prop('disabled', true);
            Table.api.init({extend: {index_url: 'violation/materialdistribution', table: 'violation_material_scan_account'}});
            table.bootstrapTable({
                url: Fast.api.fixurl('violation/materialdistribution?id=' + Config.scanViolationId),
                toolbar: '#distribution-toolbar', pk: 'id', pagination: true, sidePagination: 'server',
                escape: false,
                pageSize: 20, pageList: [20, 50, 100], search: false, commonSearch: false,
                showToggle: false, showColumns: false, showExport: false, showRefresh: false, sortName: 'id',
                queryParams: function (params) {
                    params.task_id = followLatest ? 0 : taskId;
                    params.mode = $('#distribution-mode').val();
                    return params;
                },
                responseHandler: function (res) {
                    if (!res || !Array.isArray(res.rows)) {
                        stopPoll();
                        $('#scan-error').text(res && res.msg ? res.msg : '排查结果加载失败，请刷新重试');
                        return {total: 0, rows: []};
                    }
                    followLatest = true;
                    renderTask(res.task, res.watch, res.initialization);
                    return res;
                },
                onLoadError: function () {
                    stopPoll();
                    $('#scan-error').text('排查结果加载失败，请检查连接后刷新。');
                },
                columns: [[
                    {field: 'advertiser_id', title: '千川账户 ID', formatter: escape},
                    {field: 'account_name', title: '账户名称', formatter: escape},
                    {field: 'company_name', title: '公司名称', formatter: escape},
                    {field: 'kahuna', title: '负责人', formatter: escape},
                    {field: 'status', title: '本轮查询', formatter: function (value, row) {
                        var label = {0: 'default', 1: 'danger', 2: 'success', 3: 'warning'}[value] || 'default';
                        var text = row.outside_current_scope ? '本轮范围未包含' : (Number(value) === 0 && row.detected_in_round ? '已检出，分页中' : accountStatus[value]);
                        return '<span class="label label-' + label + '">' + (text || '未知') + '</span>'
                            + (row.historical_hit ? '<br><small class="text-muted">历史曾检出</small>' : '');
                    }},
                    {field: 'penalties', title: '该账户扣分及日期', formatter: function (value) {
                        if (!value || !value.length) return '<span class="text-muted">无对应扣分记录</span>';
                        return value.map(function (item) {
                            return '<strong>' + escape(item.score) + ' 分</strong> ' + escape(item.status_text)
                                + '<br>' + (item.penalty_time ? timeText(item.penalty_time) : '仅更新记录，扣分日期未知')
                                + '<br><small class="text-muted">违规单 ' + escape(item.event_id) + '</small>';
                        }).join('<hr>');
                    }},
                    {field: 'last_seen', title: '最近检出时间', formatter: timeText},
                    {field: 'matches', title: '视频 ID / 文件名 / 上传日期', formatter: function (value) {
                        return (value || []).map(function (video) {
                            return escape(video.video_id) + '<br>' + escape(video.filename) + '<br>' + escape(video.upload_time);
                        }).join('<hr>');
                    }},
                    {field: 'error_message', title: '失败或重试原因', formatter: escape}
                ]]
            });
            $('#distribution-mode').on('change', function () {
                stopPoll();
                table.bootstrapTable('refresh', {pageNumber: 1});
            });
            $('#refresh-material-scan').on('click', refresh);
            function submitScan(retryFailed) {
                if (!canStart || active || submitting || (initializing && !retryFailed)) {
                    return;
                }
                submitting = true;
                startButton.prop('disabled', true);
                retryButton.prop('disabled', true);
                Fast.api.ajax({
                    url: 'violation/startmaterialscan', type: 'POST',
                    data: {id: Config.scanViolationId, scan_token: Config.scanToken,
                        retry_failed: retryFailed ? 1 : 0, task_id: taskId}
                }, function (data) {
                    submitting = false;
                    taskId = Number(data.task_id);
                    followLatest = false;
                    table.bootstrapTable('refresh', {pageNumber: 1});
                    return false;
                }, function () {
                    submitting = false;
                    startButton.prop('disabled', !canStart || active || initializing);
                    refresh();
                });
            }
            startButton.on('click', function () { submitScan(false); });
            retryButton.on('click', function () { submitScan(true); });
            $(window).on('unload', function () {
                disposed = true;
                stopPoll();
            });
        },
        api: {
            bindevent: function () {
                Form.api.bindevent($("form[role=form]"));
            }
        }
    };
    return Controller;
});
