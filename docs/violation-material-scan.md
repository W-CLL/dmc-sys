# 违规素材关联账户排查

## 业务行为

- 违规积分列表可点击素材 ID 或“关联账户”打开弹窗。列表补充公司名称、账户名称、累计关联账户数和排查状态；弹窗展示公司、账户、负责人、素材视频、扣分分值、申诉状态和变动入库日期。
- 首次启动自动初始化 `fa_violation` 近 90 天中 `type=1`（新增违规积分）的历史流水，以启动时的入库时间上限和最大记录 ID 固定快照。分批登记并按“代理＋素材 ID”去重，查询代理旗下所有千川账户。`type=2`（更新违规积分）不参与初始化、不创建排查或跟踪任务；缺少有效素材、账户或代理的数据单独计数跳过。
- 手动排查和失败重试也仅允许从新增违规积分记录发起。更新记录可查看同素材已有的关联结果及最新扣分状态，排查按钮禁用；更新流水继续用于展示申诉状态和积分变动。
- 历史初始化完成后才执行新违规和日常复查。初始化期间，新回调先保存流水并登记跟踪；普通排查任务等待，历史任务结束后由原有 `watch` 定时任务自动衔接。重试耗尽的历史任务保留失败结果，不判定为安全，也不永久阻塞新违规。
- 初始化状态、流水游标和排查结果保存在数据库。中断后续跑；初始化只执行一次，后续重启、更新代码或重复执行初始化命令不会重新回扫历史。无需打开页面或手工点击每条历史记录。
- 新违规回调满足 `type=1`（INSERT）、`status=4`（VALID），且素材和账户 ID 有效时，保存流水后自动创建跟踪；初始化结束后立即提交排查任务。回调不执行跨账户排查；原有通知流程保持原样。
- 初始化后收到新违规即排查，默认每 24 小时复查，从首次收到起持续 90 天。历史素材的跟踪截止按其原始入库时间加 90 天，不统一从部署日重新延长。每轮都查询当时近 90 天上传的素材。例如 2026-12-03 执行的日期范围为 2026-09-05～2026-12-03，次日为 2026-09-06～2026-12-04；按上海时区包含当天的 90 个自然日。
- 同代理、同素材的重复回调不延长跟踪周期、不推迟下次复查、不创建并行任务；跨午夜也合并运行中任务。自动回调复用当天结果，手动可以重新排查。到期后停止创建自动复查任务，已经开始的一轮允许完成；手动排查或再次收到新违规可开启新周期。
- 累计关联账户在每页检出后立即保存，不必等全代理查完。后续素材删除、滑出日期范围或账户转出代理，历史检出仍保留，并显示本轮状态。新周期也保留过去检出记录。
- 扣分仅匹配该素材、该账户的违规流水，按“账户 + 有效违规单号”合并重复回调和申诉更新，展示最新状态及首次新增记录的入库时间。检出素材不等于该账户已扣分；数据库没有平台实际扣分时间，页面明确标注为回调入库时间。
- 每轮通过代理接口完整分页获取账户，`company` 表用于确定代理并补充公司、名称及负责人。`company` 没有记录的账户也排查。定时复查固定使用建立跟踪时的代理，不会因源账户变更代理而排查错范围。
- 源账户优先使用 `company.agent_id`，缺失时使用现有 `dmc_ad_config.advertiser_id`。正式请求使用 `qc_access_token` 缓存，测试 Token 不写入配置、队列或结果。
- 只查询千川视频库，精确匹配同一个 `material_id`；不做图片或相似素材识别。返回结果再次校验素材 ID 和上传日期，所有平台 ID 以字符串输出，避免浏览器大整数精度丢失。

## 队列、重试和结果

- 每步获取一页代理账户，或并发查询一批账户，每账户请求一页视频。游标、页码、命中、错误和重试次数持久化；视频按 ID 去重。结果和增量进度在同一事务提交，任务结束再聚合校验。
- 默认一个 worker、5 并发、每秒最多发起 10 个素材请求，正常批次不额外延迟。限速在单进程内生效；多个 worker 会累加请求速率，因此默认仅运行一个专用 worker。
- 网络、频控和可恢复接口错误：单账户连续失败后延迟 10、20 秒重试，最多连续尝试三次；成功一页后清零连续失败次数。明确的账户权限错误 `40002` 一次记为失败，不做无效请求。代理范围获取同样最多连续尝试三次。
- 数据库等基础设施异常按 30 秒重投。入队失败保留数据库任务，恢复定时器重投；进程退出后保留已有结果并续查。90 秒任务租约隔离重复消费，专用 Redis 队列保留超时为 180 秒。
- 手动“仅重试失败账户”保留已成功账户和分页位置；范围获取失败显示“重试获取账户”，从已保存游标恢复。重试期间仍只运行同代理、同素材的一轮任务。
- 接口成功并遍历完全部页后，未检出判定“安全／无检测”；检出为“检测到素材”，其他为“待完成”或“查询失败”。失败不计为安全。结论只对应本轮上传日期和接口范围。
- 默认查看累计关联账户，也可筛选本轮检出、安全／无检测、失败、待完成及全部账户。排查时每 3 秒刷新，结束后每 30 秒跟随最新任务；显示进度和基于当前吞吐计算的剩余时间。
- 手动动作复用 `violation/index` 菜单权限，创建及重试任务要求 POST 和会话校验码。

## 接口

用户最初提供的文档对应巨量营销 PC 视频库；千川账户使用千川视频库接口：

- 文档：https://open.oceanengine.com/labels/12/docs/1739309912219663?origin=left_nav
- GET `/open_api/v1.0/qianchuan/video/get/`，请求头 `Access-Token`。
- `advertiser_id` 为一个千川账户；`filtering` 包含 `material_ids: [素材ID]`、`start_time`、`end_time`；`page_size=20`。
- 代理账户 GET `/open_api/2/agent/advertiser/select/`，`advertiser_id` 为代理 ID，每页 100，遍历 `cursor_page_info`。
- 20 秒请求超时、5 秒连接超时，启用 TLS 校验，禁止授权头跟随跨域重定向。不保存签名预览 URL。

## 部署

本次开发未执行远程建表、启动 worker 或安装系统定时任务，也未触发真实回调或消息。

1. 在部署环境执行 `application/admin/dbfile/violation_material_scan.sql`，默认表前缀为 `fa_`。共五张新增表：`violation_material_scan`（每轮任务）、`violation_material_scan_account`（每轮账户结果）、`violation_material_watch`（90 天跟踪）、`violation_material_watch_hit`（累计关联）、`violation_material_bootstrap`（一次性初始化快照与进度）。已部署前四张表的环境也可再次导入完整脚本补第五张表，使用 `CREATE TABLE IF NOT EXISTS`。
2. 确认现有 Redis 队列可用、`qc_access_token` 授权正常、源账户所属代理正确。未完成建表时列表仍可打开并显示“待启用”。
3. 通过进程管理工具常驻运行一个专用 worker：

   ```sh
   php think violation:scan:work --daemon --tries=0 --sleep=1
   ```

   必须使用此专用命令：think-queue 1.1.6 Redis 驱动读取 `expire`，项目全局 `expire=0` 会使保留任务立即过期。专用命令仅在本进程设置 `expire=180`。`--tries=0` 必须保留，正常分页会 release 回队列，接口失败次数由数据库单独记录。

4. 在系统定时器中每分钟分别执行：

   ```sh
   php think violation:scan:recover
   php think violation:scan:watch
   ```

   `recover` 恢复超过三分钟未推进的现有任务；`watch` 首次运行自动准备近 90 天历史快照，此后每分钟推进初始化。历史排查结束后，`watch` 调度等待的新违规及到期复查。两者均有数据库条件更新防重，不依赖浏览器打开。仍只需这两个计划任务。

5. 更新前端静态资源版本并重启 worker，在“违规积分变动 → 关联账户”查看。部署前旧版本运行中的任务应先完成或暂停 worker 再更新。

## 配置与耗时

默认值位于 `application/extra/violation_material_scan.php`，可在现有 `.env` 添加：

```ini
[violation_material_scan]
auto_enabled = true
initialize_history = true
concurrency = 5
batch_size = 10
batch_delay = 0
max_requests_per_second = 10
rescan_interval = 86400
```

并发限制 1～10，每批最多并发数两倍；正常步骤间隔 `batch_delay` 为 0～10 秒。复查间隔最低 3600 秒。`auto_enabled=false` 停止新回调自动建立跟踪；已建立的跟踪仍由 `watch` 调度，手动排查可用。`initialize_history=false` 仅停止自动创建历史快照，已经开始的初始化继续续跑；显式执行 `violation:scan:init` 仍会初始化。默认两项均为 `true`。自动建任务异常单独记录，不阻止违规流水保存。

单素材仍需逐户请求。1.34 万账户、每秒 10 次请求，仅请求配额对应的理论下限约 23 分钟；实际受接口响应、分页、频控、失败重试和其他任务排队影响，需要数十分钟或更久。命中结果随进度立即出现，页面使用实际进度估算，不承诺固定完成时间。多个素材共享 worker，每个素材独立扫描，大量 90 天跟踪会增加每日请求量；部署时需结合平台配额评估复查间隔和积压。

历史初始化的耗时取决于去重后的“代理＋素材”数量及各代理账户数，可能需要数小时或更久，不能把单素材的数十分钟当成全部历史的完成时间。初始化期间可在弹窗或命令中查看流水登记、素材任务完成数、失败及跳过数。

## 宝塔面板部署（PHP 7.3）

自动拉取代码不会自动建表或安装后台任务。首次部署需手动完成以下操作，建议先导入 SQL，再更新代码，最后启动守护进程和计划任务。

以下示例假设项目根目录为 `/www/wwwroot/dmc-sys`（内有 `think`、`application`、`public`），PHP CLI 为 `/www/server/php/73/bin/php`。请把项目路径替换为服务器实际目录；不要把网站的 `public` 运行目录作为命令工作目录。

### 1. 数据库导入一次

在宝塔数据库管理工具/phpMyAdmin 中选择线上项目使用的数据库，导入 `application/admin/dbfile/violation_material_scan.sql`。默认新增：

| 表 | 用途 |
| --- | --- |
| `fa_violation_material_scan` | 每轮排查任务、范围、进度 |
| `fa_violation_material_scan_account` | 每轮各账户结果、分页、重试 |
| `fa_violation_material_watch` | 90 天跟踪周期及下次复查时间 |
| `fa_violation_material_watch_hit` | 累计检出账户和素材 |
| `fa_violation_material_bootstrap` | 首次历史快照、初始化进度及续跑游标 |

脚本不修改 `fa_violation` 或 `fa_company`。无需逐张手工设计表；一次导入脚本即可。前次已导入四张表的环境，重新导入此脚本即可补齐初始化表。表前缀不是 `fa_` 时先调整脚本。后续普通代码发布不必重复建表，未来有新的迁移另行执行。

### 2. PHP 和 Redis

确认服务器 Redis 服务运行，现有 `.env` 的 `[redis]` 地址、端口、密码、库号与线上队列一致。沿用现有 Redis，无需新建 Redis 实例或手动创建队列 key。

在服务器终端确认使用的 CLI PHP：

```sh
/www/server/php/73/bin/php -v
/www/server/php/73/bin/php -m
```

该 PHP 需要 `redis`、`curl`、`pdo_mysql`、`mbstring`、`json`、`openssl` 扩展。沿用现有 PHP 7.3，现有 Composer 依赖不需升级。守护进程及计划任务均使用完整 PHP 路径，避免命令行默认 `php` 指向其他版本。

### 3. 新增一个进程守护

在宝塔进程守护管理器（Supervisor）中添加：

| 项目 | 填写值 |
| --- | --- |
| 名称 | `violation-material-scan` |
| 运行目录 | `/www/wwwroot/dmc-sys` |
| 启动用户 | 网站运行用户，通常 `www` |
| 进程数量 | `1` |
| 自动启动、退出后自动重启 | 开启 |
| 启动命令 | 见下方 |

```sh
/www/server/php/73/bin/php /www/wwwroot/dmc-sys/think violation:scan:work --daemon --queue=violationMaterialScan --tries=0 --sleep=1
```

队列名为 `violationMaterialScan`。使用专用 `violation:scan:work` 命令，其会在该进程内设置正确的 Redis 保留超时；不要以普通 `queue:work` 替代，也不要把此队列追加到其他普通 worker 的队列列表。保留 `--tries=0`，业务接口重试次数已由数据库管理。

初次只启动一个进程，单进程内部已有默认 5 并发。多个进程会累加平台请求速率。`runtime` 应允许网站用户读写，守护管理器自己的输出日志也需可写。

### 4. 新增两个计划任务

任务类型均选择 Shell 脚本，执行周期均为每 1 分钟。可选择执行用户时与网站一致，通常为 `www`；若面板固定以 root 执行，可用 `su -s /bin/sh -c '完整命令' www` 让项目命令以网站用户运行，避免产生网站用户不可写的缓存或日志。

任务一：`违规素材任务恢复`

```sh
cd /www/wwwroot/dmc-sys || exit 1
/www/server/php/73/bin/php think violation:scan:recover
```

任务二：`违规素材90天复查调度`

```sh
cd /www/wwwroot/dmc-sys || exit 1
/www/server/php/73/bin/php think violation:scan:watch
```

root 固定执行场景的对应脚本可分别写成：

```sh
su -s /bin/sh -c '/www/server/php/73/bin/php /www/wwwroot/dmc-sys/think violation:scan:recover' www
```

```sh
su -s /bin/sh -c '/www/server/php/73/bin/php /www/wwwroot/dmc-sys/think violation:scan:watch' www
```

首次运行的 `watch` 会先初始化近 90 天中类型为“新增违规积分”的历史记录，每分钟最多登记 100 条新增流水，更新类型不参与。排查由队列执行。初始化期间新增违规登记等待，初始化完成后自动开始处理。此后每分钟的 `watch` 只检查哪些素材到了复查时间，每个素材默认每 24 小时安排一轮，并非每分钟全量排查。不需增加第三个计划任务或额外守护进程。

### 5. Token 与首次验证

Token 继续由现有 `Oauth2::access_token_save()` 刷新，新功能读取 `Cache::get('qc_access_token')`。无需录入测试 Token，也无需复制新增 Token 刷新定时任务，保留线上原来的刷新任务即可。

当前仓库默认 Token 缓存驱动为文件，默认目录为项目 `runtime/cache`（以线上最终配置为准）。队列与网站必须使用同一份项目及缓存目录。部署时保留 `.env`、Token 缓存和必要运行数据；不要为更新页面使用“清空全部缓存”或删除整个 `runtime`，这会同时删除现有授权缓存。页面更新可分别清除模板缓存和浏览器缓存，这两个操作在项目里有独立入口。

建表、守护、计划任务就绪后，可手动运行一次 `watch` 提前开始初始化，也可等待下一分钟自动启动。在“违规积分变动 → 关联账户”弹窗查看初始化进度、公司名称、累计关联及本素材的实时进度。历史完成后，初始化期间登记的新违规自动排查，后续新增且生效的有效素材违规即时提交任务。成功查询没有命中时显示安全／无检测。

也可在服务器终端执行：

```sh
/www/server/php/73/bin/php /www/wwwroot/dmc-sys/think violation:scan:init
/www/server/php/73/bin/php /www/wwwroot/dmc-sys/think violation:scan:init --status
```

第一条只启动或推进一批初始化，不会重置，后续由每分钟的 `watch` 自动接续。第二条只查看进度。完成后重复运行均不会重新扫近 90 天历史。保留 `fa_violation_material_bootstrap` 状态记录，避免重建快照。

可在计划任务中手动执行一次 `recover`、`watch` 验证命令。初始化期间 `watch` 的“已调度违规素材复查”输出 0 正常，下方会另列历史初始化进度。队列日志与项目 `runtime/log` 用于排错：排队长期不动检查守护进程和 Redis；提示数据不可用检查五张表是否导入正确数据库；提示 Token 不存在检查网站与队列的缓存目录及原有刷新任务。

### 后续代码更新

自动拉取完成后，在宝塔中重启 `violation-material-scan` 守护进程，使常驻 PHP 加载最新代码。本次前端更新后分别清除模板缓存和浏览器缓存；不要选择清空全部缓存。两项计划任务保留即可，普通代码更新无需重复创建表。初始化未完成时继续已有进度，已完成时直接处理新违规和日常复查，不重复回扫历史。

## 验证

无需 MySQL、Redis 和有效 Token 的离线测试：

```sh
php tests/violation_material_scan.php
```

使用内存 SQLite 及假平台响应，覆盖账户范围分页、90 天上传边界、真实 Promise 并发上限、分页去重、大整数精度、混合成功和失败、三次重试、永久无权限错误、手动重查、任务范围和租约、重复消费、定时恢复、入队失败恢复、90 天跟踪到期、跨天复查、代理固定、重复回调不推迟复查、实时和累计命中、扣分账户隔离、申诉去重及模板转义。同时覆盖初始化快照范围、代理与素材去重、分批续跑、租约、新违规登记等待、队列失败恢复、先历史后新增、worker 先启动的初始化屏障、历史跟踪截止时间及更新不重扫；确认更新类型无法新建、入队或重试任务，仍可只读查看已有结果，且仅含更新流水时初始化直接完成。

只读真实接口验证工具：

```sh
php scripts/violation-material-probe.php --advertiser=千川账户ID --material=素材ID
php scripts/violation-material-probe.php --advertiser=千川账户ID --material=素材ID --agent=代理ID --max-accounts=20 --concurrency=5
```

Token 从标准输入读取，不作为命令行参数、不写入文件。单账户验证不读取数据库、不修改业务数据、不发消息。指定代理时默认最多验证 20 个账户；`--max-accounts=0` 表示完整代理范围；`--enumerate-only` 仅确认账户范围。输出 `scope_complete` 表示是否覆盖完整范围，失败或范围未完成时不能得出全代理无素材的结论。验证脚本遇到单账户错误直接列入失败，不执行正式队列自动重试。

本机若报 cURL 60，需配置可信 CA 的 `curl.cainfo`／`openssl.cafile` 后重试，不关闭 TLS 校验。
