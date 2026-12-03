-- 违规素材近 90 天账户分布排查。非 fa_ 表前缀的环境请替换表前缀。
CREATE TABLE IF NOT EXISTS `fa_violation_material_scan` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` char(32) NOT NULL,
  `active_key` char(32) DEFAULT NULL COMMENT '正在执行的同范围任务唯一键，结束后释放',
  `violation_id` int unsigned NOT NULL,
  `source_advertiser_id` varchar(30) NOT NULL,
  `agent_id` varchar(30) NOT NULL,
  `material_id` varchar(30) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `trigger_type` varchar(10) NOT NULL,
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0排队 1获取账户 2排查中 3完成 4部分失败 5失败',
  `account_cursor` varchar(500) NOT NULL DEFAULT '',
  `account_total` int unsigned NOT NULL DEFAULT 0,
  `checked_count` int unsigned NOT NULL DEFAULT 0,
  `hit_count` int unsigned NOT NULL DEFAULT 0,
  `failed_count` int unsigned NOT NULL DEFAULT 0,
  `attempts` tinyint unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) NOT NULL DEFAULT '',
  `lease_until` bigint NOT NULL DEFAULT 0,
  `create_time` bigint NOT NULL,
  `update_time` bigint NOT NULL,
  `finish_time` bigint DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `active_key` (`active_key`),
  KEY `scope_key` (`scope_key`, `id`),
  KEY `material_agent` (`material_id`, `agent_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='违规素材分布排查任务';

CREATE TABLE IF NOT EXISTS `fa_violation_material_scan_account` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `task_id` int unsigned NOT NULL,
  `advertiser_id` varchar(30) NOT NULL,
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0待完成 1检测到素材 2安全/无检测 3失败',
  `next_page` int unsigned NOT NULL DEFAULT 1,
  `matches_json` mediumtext DEFAULT NULL,
  `attempts` tinyint unsigned NOT NULL DEFAULT 0,
  `error_message` varchar(500) NOT NULL DEFAULT '',
  `create_time` bigint NOT NULL,
  `update_time` bigint NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `task_advertiser` (`task_id`, `advertiser_id`),
  KEY `task_status` (`task_id`, `status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='违规素材分布排查账户结果';

-- 同代理、同素材只保留一个跟踪周期。重复回调不延长进行中的周期。
CREATE TABLE IF NOT EXISTS `fa_violation_material_watch` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` char(32) NOT NULL,
  `agent_id` varchar(30) NOT NULL,
  `material_id` varchar(30) NOT NULL,
  `violation_id` int unsigned NOT NULL,
  `source_advertiser_id` varchar(30) NOT NULL,
  `first_seen` bigint NOT NULL,
  `monitor_until` bigint NOT NULL,
  `next_scan_time` bigint NOT NULL DEFAULT 0,
  `schedule_lease_until` bigint NOT NULL DEFAULT 0,
  `last_task_id` int unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) NOT NULL DEFAULT '',
  `create_time` bigint NOT NULL,
  `update_time` bigint NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `watch_scope` (`scope_key`),
  KEY `due_scan` (`next_scan_time`, `monitor_until`),
  KEY `material_agent` (`material_id`, `agent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='违规素材90天持续跟踪';

CREATE TABLE IF NOT EXISTS `fa_violation_material_watch_hit` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` char(32) NOT NULL,
  `advertiser_id` varchar(30) NOT NULL,
  `first_seen` bigint NOT NULL,
  `last_seen` bigint NOT NULL,
  `last_task_id` int unsigned NOT NULL,
  `matches_json` mediumtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `scope_advertiser` (`scope_key`, `advertiser_id`),
  KEY `scope_seen` (`scope_key`, `last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='违规素材累计关联账户';

-- 固定 id=1 的一次性初始化快照，升级和重启后保留游标及完成标记。
CREATE TABLE IF NOT EXISTS `fa_violation_material_bootstrap` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1登记历史 2历史排查中 3已完成',
  `history_start` bigint NOT NULL,
  `snapshot_until` bigint NOT NULL,
  `snapshot_max_id` int unsigned NOT NULL DEFAULT 0,
  `cursor_id` int unsigned NOT NULL DEFAULT 0,
  `record_total` int unsigned NOT NULL DEFAULT 0,
  `processed_records` int unsigned NOT NULL DEFAULT 0,
  `skipped_records` int unsigned NOT NULL DEFAULT 0,
  `lease_until` bigint NOT NULL DEFAULT 0,
  `last_error` varchar(500) NOT NULL DEFAULT '',
  `create_time` bigint NOT NULL,
  `update_time` bigint NOT NULL,
  `finish_time` bigint DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='违规素材历史初始化进度';
