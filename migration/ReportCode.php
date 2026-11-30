<?php

declare(strict_types=1);

namespace migration;

/**
 * 迁移报告 code 枚举（计划「实施修订」第 6 条）。新增步骤需要新 code 时，先在这里登记
 * 再使用——M3 的报告 schema 校验只认这里列出的 code。
 *
 * 独立审核第二轮 P3-13：每个 code 只能对应唯一一个 level（否则报告消费方无法只靠
 * code 判断严重程度）。下面按 code 分组的注释里标出了各自固定的 level。
 */
final class ReportCode
{
    // upload_files 步骤
    public const UPLOAD_DIR_MISSING        = 'upload_dir_missing'; // info：v10 站点根下没有 upload/ 目录
    public const UPLOAD_FILES_SUMMARY      = 'upload_files_summary'; // info：迁移/待迁移文件数与字节数
    public const UPLOAD_FILE_SKIPPED       = 'upload_file_skipped'; // warn：符号链接/脚本扩展名/路径不合规/超长/超大
    public const UPLOAD_FILE_VERIFY_FAILED = 'upload_file_verify_failed'; // error：写入失败或对象存储里的大小与源文件不一致
    public const UPLOAD_ANNEX_DANGLING     = 'upload_annex_dangling'; // info：v10 mac_annex 有 N 条记录指向不存在的文件
    public const UPLOAD_ANNEX_UNREADABLE   = 'upload_annex_unreadable'; // info：读不了 v10 mac_annex，上传时间按文件 mtime
    public const THEME_CONFIG_INVALID      = 'theme_config_invalid';
    public const THEME_CONFIG_UNMAPPED     = 'theme_config_unmapped';

    // TASK-cover-F3：list_cover → type.extend.cover
    public const LIST_COVER_MIGRATE_SUMMARY       = 'list_cover_migrate_summary'; // info：updated/skipped_existing/missing_type 汇总
    public const LIST_COVER_MIGRATE_UPDATED       = 'list_cover_migrate_updated'; // info：某 type 写入 cover（或预检将写入）
    public const LIST_COVER_MIGRATE_MISSING_TYPE  = 'list_cover_migrate_missing_type'; // warn：list_cover.vod 引用的 type 不存在
    public const LIST_COVER_MIGRATE_LIVE_SKIPPED  = 'list_cover_migrate_live_skipped'; // warn：无 live mid，live_default 跳过
    public const LIST_COVER_MIGRATE_TABLE_MISSING = 'list_cover_migrate_table_missing'; // warn：type / theme_display_config 表不可用
    public const CONTENT_I18N_ORPHAN              = 'content_i18n_orphan';
    public const CONTENT_I18N_LANG_UNRECOGNIZED   = 'content_i18n_lang_unrecognized';
    public const CONTENT_I18N_LANG_TOO_LONG       = 'content_i18n_lang_too_long';
    public const CONTENT_I18N_DATA_DECODE_FAILED  = 'content_i18n_data_decode_failed';
    public const CONTENT_I18N_KEY_UNMAPPED        = 'content_i18n_key_unmapped';
    public const CONTENT_I18N_KEY_COLLISION       = 'content_i18n_key_collision';
    public const CONTENT_I18N_TABLE_MISSING       = 'content_i18n_table_missing';
    public const CONTENT_I18N_FIELD_TOO_LONG      = 'content_i18n_field_too_long';
    public const USER_OAUTH_UID_UNTRUSTED         = 'user_oauth_uid_untrusted';
    public const USER_OAUTH_OPENID_TOO_LONG       = 'user_oauth_openid_too_long';
    public const USER_OAUTH_OPENID_DUPLICATE      = 'user_oauth_openid_duplicate';

    public const LEGACY_CONFIG_DATAFILTER_REJECTED = 'legacy_config_datafilter_rejected'; // warn
    public const LEGACY_CONFIG_AMOUNT_ADJUSTED     = 'legacy_config_amount_adjusted'; // warn
    public const LEGACY_CONFIG_VALUE_SKIPPED       = 'legacy_config_value_skipped'; // warn
    public const LEGACY_CONFIG_KEY_UNMAPPED        = 'legacy_config_key_unmapped'; // info
    public const LEGACY_CONFIG_KEY_DEPLOY          = 'legacy_config_key_deploy'; // info
    // type 步骤
    public const TYPE_ID_OUT_OF_RANGE = 'type_id_out_of_range'; // error
    public const TYPE_MID_INVALID     = 'type_mid_invalid'; // error
    public const TYPE_PID_ORPHAN      = 'type_pid_orphan'; // warn

    // type_en 解析结果固定拆成两个 code（P1-3 修复前曾用同一个 code 混装两种
    // level，见计划「实施修订」）：拼音生成成功 → info；拼音也失败、退回
    // `type-<id>` 兜底 → warn。
    public const TYPE_EN_GENERATED    = 'type_en_generated'; // info：原值为空或非法，已用拼音成功生成
    public const TYPE_EN_FALLBACK     = 'type_en_fallback'; // warn：拼音也生成不出结果，已退回 type-<id>
    public const TYPE_EN_NORMALIZED   = 'type_en_normalized'; // info
    public const TYPE_EN_DEDUPLICATED = 'type_en_deduplicated'; // warn

    public const TYPE_EXTEND_DECODE_FAILED = 'type_extend_decode_failed'; // warn
    public const TYPE_UNION_INVALID        = 'type_union_invalid'; // warn：union_ids 中非整数/超出 1-65535 的元素已丢弃

    // admin 步骤
    public const ADMIN_NAME_DEDUPLICATED = 'admin_name_deduplicated'; // warn
    public const ADMIN_AUTH_UNMAPPED     = 'admin_auth_unmapped'; // warn：v10 admin_auth 里不在映射表内、或没有可单独授予的 v11 权限点的 token，逐个列出
    public const ADMIN_NAME_EMPTY        = 'admin_name_empty'; // error：admin_name 为空
    public const ADMIN_ID_INVALID        = 'admin_id_invalid'; // error：admin_id <= 0

    // user_group 步骤
    public const GROUP_POPEDOM_DECODE_FAILED = 'group_popedom_decode_failed'; // warn
    public const GROUP_TYPE_RULE_INVALID     = 'group_type_rule_invalid'; // warn：group_type 中非整数/超出 1-65535 的元素已丢弃
    public const GROUP_ID_INVALID            = 'group_id_invalid'; // error：group_id <= 0
    // warn：该 id 目前仍是种子迁移的出厂原值（站长/CLI 均未真正写过），本次
    // 会被 v10 源库同 id 的真实数据覆盖——阶段 7A 独立审核 P2 裁定新增，
    // 风险见 UserGroupStep::guardTarget() 类文档：站长若把 v10 源库里的配置
    // 恰好设成与出厂默认完全一致，本提示无法区分两者，覆盖仍会照常发生。
    public const GROUP_SEED_OVERWRITTEN = 'group_seed_overwritten';

    // 阶段 7E「v10 会员迁移」：user 步骤（mac_user → user + user_group_map）
    public const USER_ID_INVALID              = 'user_id_invalid'; // error：user_id <= 0
    public const USER_NAME_EMPTY              = 'user_name_empty'; // error：user_name 为空
    public const USER_NAME_DEDUPLICATED       = 'user_name_deduplicated'; // warn：与已迁移的其它会员重复（按数据库排序规则比较），已改名去重
    public const USER_NAME_FORMAT_INVALID     = 'user_name_format_invalid'; // warn：不符合 v11 注册用户名格式（长度/字符集），仍照写不拒绝
    public const USER_PID_ORPHAN              = 'user_pid_orphan'; // warn：pid/pid_2/pid_3 在源库 mac_user 中不存在，照写原值
    public const USER_GROUP_MAP_INVALID       = 'user_group_map_invalid'; // warn：group_id 逗号串中的元素 <= 0，已丢弃
    public const USER_GROUP_MAP_GUEST_SKIPPED = 'user_group_map_guest_skipped'; // warn：group_id 中含游客组（1），会员不应属于游客组，已丢弃该项
    public const USER_GROUP_MAP_ORPHAN        = 'user_group_map_orphan'; // warn：group_id 在目标 user_group 表不存在，已丢弃该项
    // warn：源库 group_id 这次要求变更该会员的组归属，但目标 user_group_map
    // 自上次迁移写入后已被站长在 v11 后台改过（如 7C 的分配组端点）——按
    // 「站长改动不覆盖」原则，本次不写入，只提示（独立审核 7E 返工 P1-2）。
    public const USER_GROUP_MAP_TARGET_MODIFIED = 'user_group_map_target_modified';
    // warn：user_invite_code 与 v11 目标库已有值或本批次内其它行冲突（v11
    // 未对该列加唯一约束，migration 应用层兜底查重），已清空为空串
    // （独立审核 7E 返工 P2-3）。
    public const USER_INVITE_CODE_DUPLICATE = 'user_invite_code_duplicate';
    // info：本次 run() 处理的行中，有多少行的"应用层拥有列"（password/
    // nick_name/qq/email/phone/status/vip_end_at/邀请码等，详见 UserStep 类
    // 文档）源库取值自上次迁移判定后又变化了——这些列一旦首次写入即交由
    // 应用层拥有，迁移不会再同步覆盖，纯提示，不代表异常（独立审核 7E-fix P3）。
    public const USER_APP_OWNED_SOURCE_CHANGED = 'user_app_owned_source_changed';
    // info：本次首次写入的会员里，v10 口令是旧形态（md5 或明文）、已加 `v10md5$` 前缀写入的个数。
    // 只给计数，不回显任何口令或哈希。
    public const USER_PASSWORD_LEGACY_TAGGED = 'user_password_legacy_tagged';

    // mac_ulog → user_record
    public const ULOG_USER_ORPHAN    = 'ulog_user_orphan'; // warn
    public const ULOG_CONTENT_ORPHAN = 'ulog_content_orphan'; // warn
    public const ULOG_MERGED         = 'ulog_merged'; // info：同一 v11 业务键的多行合并为 v10 最新的那一行，汇总组数与被合并行数

    // analytics_* 步骤
    public const ANALYTICS_SESSION_MISSING      = 'analytics_session_missing'; // info：浏览/事件的会话在 v10 已不存在，session_id 记空（按步骤汇总）
    public const ANALYTICS_REGION_UNMAPPED      = 'analytics_region_unmapped'; // info：地区不是 v10 省份名也不是简码，记空（按步骤汇总）
    public const ANALYTICS_KEY_HASHED           = 'analytics_key_hashed'; // info：会话键超过 v11 列宽 32，存 md5（按步骤汇总）
    public const ANALYTICS_COHORT_TYPE_CONFLICT = 'analytics_cohort_type_conflict'; // warn：v10 留存 cohort_type=visitor 与 v11 首访访客留存同名，跳过

    // 图片同步失败标记 → image_sync_failure
    public const IMAGE_ERR_MARKER_CONVERTED = 'image_err_marker_converted'; // info：各内容表封面字段带 #err 标记的行数与登记的失败记录数

    // 目标库覆盖保护（独立审核第二轮 P1-1，第三轮 P1-2/P2-3 补充，第四轮 P2-1 补充）
    public const TARGET_NOT_EMPTY = 'target_not_empty'; // error
    public const TARGET_CONFLICT  = 'target_conflict'; // error
    public const TARGET_MODIFIED  = 'target_modified'; // error：目标行自上次迁移后被站长修改过，拒绝覆盖（独立审核第三轮 P2-3）
    public const TARGET_DELETED   = 'target_deleted'; // error：账本记录的行在目标表里被删除了，拒绝重新写入（独立审核第四轮 P2-1）

    // 写入时二次校验（独立审核第三轮 P1-1 b）
    public const UNIQUE_KEY_COLLISION = 'unique_key_collision'; // error：ON DUPLICATE KEY UPDATE 顶替了另一行，已整步回滚

    // 迁移互斥锁（独立审核第三轮 P3-7）
    public const LOCK_NOT_ACQUIRED = 'migration_lock_not_acquired'; // error

    // v10 源库账号权限审计（独立审核第三轮 P2-6，第四轮 P3-5）
    public const V10_ACCOUNT_WRITABLE     = 'v10_account_writable'; // warn
    public const V10_ACCOUNT_AUDIT_FAILED = 'v10_account_audit_failed'; // info：SHOW GRANTS 查询失败，审计未能执行（不代表账号一定安全）

    // 发布后 QA 修复（<部署服务器> 服务器 QA，未配置 V10_DB_*）：v10 源库连不上/单个
    // 步骤真正失败这两类情况此前都不会进报告，见 migration\support\V10ConnectionProbe
    // 与 app\common\command\V10Migrate 的类文档。
    public const V10_CONNECTION_FAILED = 'v10_connection_failed'; // error：v10 源库连接失败（precheck/migrate 共用同一口径）
    public const STEP_FAILED           = 'step_failed'; // error：某一迁移步骤整步失败已回滚（连接以外的原因，如数据/schema 错误）

    // ：v10:precheck 整体预检的环境检查（版本、表结构、字符集、对象存储），见 migration\support\V10EnvironmentCheck
    public const V10_VERSION_UNSUPPORTED     = 'v10_version_unsupported'; // error：v10 版本低于支持下限
    public const V10_VERSION_UNTESTED        = 'v10_version_untested'; // warn：v10 版本高于验证过的版本
    public const V10_VERSION_UNKNOWN         = 'v10_version_unknown'; // error：读不到 application/extra/version.php 的 code
    public const V10_TABLE_MISSING           = 'v10_table_missing'; // error：缺迁移需要的表
    public const V10_COLUMN_MISSING          = 'v10_column_missing'; // error：缺迁移需要的列
    public const V10_OPTIONAL_TABLE_MISSING  = 'v10_optional_table_missing'; // info：可选表不存在（如 4056 发布包没有 mac_content_lang）
    public const V10_OPTIONAL_COLUMN_MISSING = 'v10_optional_column_missing'; // info：在线升级形态的表没有全新安装才有的列
    public const V10_CHARSET_MISMATCH        = 'v10_charset_mismatch'; // error：v10 表是 utf8mb4 而连接字符集不是
    public const V10_CHARSET_NOT_UTF8MB4     = 'v10_charset_not_utf8mb4'; // info：v10 库不是 utf8mb4，按同一字符集读取无损
    public const STORAGE_UNREACHABLE         = 'storage_unreachable'; // error：对象存储写入/删除探测对象失败

    // ：迁移后续操作（migration\support\PostMigrate），v10:migrate 全量运行结束时与 v10:post-migrate 共用
    public const POST_MIGRATE_DONE    = 'post_migrate_done'; // info：某个后续操作完成，detail 带命令与耗时
    public const POST_MIGRATE_SKIPPED = 'post_migrate_skipped'; // info：某个后续操作按条件跳过（如未启用 Meili）
    public const POST_MIGRATE_FAILED  = 'post_migrate_failed'; // error：某个后续操作失败，detail 带单独重试的命令

    // ：字典 sort 换算结果超出范围被钳制。
    public const DICT_SORT_CLAMPED = 'dict_sort_clamped'; // warn：v10 sort 换算后超出 0-65535 被钳制（可能让本不并列的条目变成并列），detail 带换算值与钳制值
    // ：v10 采集入库规则（maccms.php 的 collect.*.inrule/uprule）迁移。
    public const COLLECT_RULE_LETTER_DROPPED = 'collect_rule_letter_dropped'; // warn：v10 采集规则里有不属于 v11 该类型字母表的字母，已丢弃

    // 阶段 2E1：v10 配置文件源（player/play_server/downloader）+ 审核规则迁移。
    public const V10_SITE_ROOT_MISSING              = 'v10_site_root_missing'; // error：未配置 V10_SITE_ROOT/--v10-root 或目录不存在，该步骤跳过（不影响命令退出码）
    public const V10_CONFIG_FILE_UNSAFE             = 'v10_config_file_unsafe'; // error：v10 配置文件含 token 白名单以外的内容，整个文件被拒绝、不写入任何行
    public const CUSTOM_SCHEDULE_ACTION_UNSUPPORTED = 'custom_schedule_action_unsupported'; // warn：v10 定时任务动作在 v11 暂不支持，已跳过
    public const CUSTOM_SCHEDULE_PARAM_INVALID      = 'custom_schedule_param_invalid'; // warn：v10 定时任务参数无法映射为 v11 规范参数，已跳过
    public const CUSTOM_SCHEDULE_COLLECT_CREATED    = 'custom_schedule_collect_created'; // info：采集任务的 cjurl 在目标库没有资源站，按 v10 参数新建
    public const CUSTOM_SCHEDULE_COLLECT_AMBIGUOUS  = 'custom_schedule_collect_ambiguous'; // info：采集任务的 cjurl 对应多条资源站，取 id 最小的一条
    public const DICT_CODE_INVALID                  = 'dict_code_invalid'; // error：字典 code 规范化后不匹配 ^[A-Za-z0-9_-]{1,30}$，行不写
    public const DICT_TEXT_INVALID                  = 'dict_text_invalid'; // error：字典文本字段 trim 后未通过 FormatCharGuard，行不写，detail 带字段名
    public const PLAYER_JS_TOO_LARGE                = 'player_js_too_large'; // warn：static/player/<from>.js 超过 256KB，不写入 js
    public const PLAYER_JS_MISSING                  = 'player_js_missing'; // info：本次运行汇总缺失 js 文件的播放器条目数
    public const AUDIT_RULE_TYPE_INVALID            = 'audit_rule_type_invalid'; // error：rule_type 不在 title_keyword|pic_empty|pic_invalid 内，行不写
    public const AUDIT_RULE_ACTION_INVALID          = 'audit_rule_action_invalid'; // error：rule_action 不在 0-2 内，行不写

    // ：v10 `application/extra/blacks.php` 的 `black_ip_list` → `ip_block`（IpBlockStep）。
    public const IP_BLOCK_PORT_SUFFIX_SKIPPED = 'ip_block_port_suffix_skipped'; // warn：带端口后缀（1.2.3.4:80）的项，v10 判定是精确比较，永远不命中，不搬
    public const IP_BLOCK_INVALID_SKIPPED     = 'ip_block_invalid_skipped'; // warn：不是合法的单个 IP（含 CIDR、非字符串、空串），不搬
    public const IP_BLOCK_WHITELISTED_SKIPPED = 'ip_block_whitelisted_skipped'; // warn：落在 security.anomaly_ip_whitelist 内（如私网/回环），封禁会被拒，不搬
    public const IP_BLOCK_ALREADY_MIGRATED    = 'ip_block_already_migrated'; // info：目标已有同一 IP 的迁移条目（生效或已被站长解封），跳过，汇总计数
    public const IP_BLOCK_MIGRATED            = 'ip_block_migrated'; // info：本次新写入的永久封禁条数，汇总计数
    public const IP_BLOCK_SYNC_FAILED         = 'ip_block_sync_failed'; // warn：写入后同步 Valkey 失败（不可达），行已落库，需稍后手动跑 security:ip-block-sync

    // 独立审核 P1-1：字典 code 规范化（DictionaryCode::normalizeLenient()）后
    // 同一批次内出现重复（如 from='5' 与 from='5_' 都规范化成 '5_'），
    // upsert 会按唯一键静默互相覆盖——整步拒绝写入，不提供覆盖开关。
    public const DICT_CODE_COLLISION = 'dict_code_collision'; // error：批内规范化 code 冲突，整步不写入任何行

    // ：v10 `maccms.php` 的 `ai_search` 组 → `ai_search` scope（AiSearchConfigStep）。
    public const AI_SEARCH_CONFIG_MIGRATED = 'ai_search_config_migrated'; // info：配置已写入/预检将写入/无可迁内容
    public const UPLOAD_CONFIG_MIGRATED    = 'upload_config_migrated'; // info：upload.mode/remoteurl/img_key/img_api 已写入/预检将写入/无可迁内容
    public const UPLOAD_CONFIG_ADJUSTED    = 'upload_config_adjusted'; // warn：某个键的 v10 值不合法，已回落出厂值
    public const UPLOAD_DRIVER_PENDING     = 'upload_driver_pending'; // warn：v10 用的上传驱动在 v11 尚未实现，mode 暂按 local，驱动配置已迁
    public const AI_SEARCH_CONFIG_ADJUSTED = 'ai_search_config_adjusted'; // warn：某个键的 v10 值被钳制/回落/截断/未迁移（detail 带原因）

    // 阶段 2E2 v10 影片迁移：vod 步骤（mac_vod → vod + 拆分表）
    public const VOD_YEAR_INVALID                = 'vod_year_invalid'; // warn：非纯数字或越界，已置 0
    public const VOD_STATUS_INVALID              = 'vod_status_invalid'; // error：不在 0-4，整行不写
    public const VOD_TYPE_ORPHAN                 = 'vod_type_orphan'; // warn：type_id 在目标 type 表不存在，照写
    public const VOD_TEXT_TRUNCATED              = 'vod_text_truncated'; // warn：文本列超 v11 列宽，已按字符截断
    public const VOD_CONTENT_SANITIZED           = 'vod_content_sanitized'; // info：HtmlSanitizer 净化后内容有变化，汇总计数
    public const VOD_URL_SCHEME_REJECTED         = 'vod_url_scheme_rejected'; // warn：协议不合规，已置空
    public const VOD_SOURCE_FLAG_EMPTY           = 'vod_source_flag_empty'; // warn：线路 from 段为空/缺失，flag 已置为空串
    public const VOD_SOURCE_SEGMENTS_MISMATCH    = 'vod_source_segments_mismatch'; // warn：from/server/note/url 四段长度不一致
    public const VOD_SOURCE_OVERFLOW             = 'vod_source_overflow'; // warn：sid>255 或 nid>65535，超出部分已丢弃
    public const VOD_EPISODE_FROM_OVERRIDE       = 'vod_episode_from_override'; // info：分集第三段 from 与线路 flag 不同，汇总计数
    public const VOD_SOURCE_FLAG_UNKNOWN         = 'vod_source_flag_unknown'; // warn：flag 不在 player/downloader 字典中，按 flag 汇总出现次数
    public const VOD_PERSON_UNLINKED             = 'vod_person_unlinked'; // info：人物未匹配 actor 表（本阶段一律 actor_id=0），汇总计数
    public const VOD_PLOT_SEGMENTS_MISMATCH      = 'vod_plot_segments_mismatch'; // warn：vod_plot_name/vod_plot_detail 段数不一致，以 name 段数为准
    public const VOD_RELATION_UNLINKED           = 'vod_relation_unlinked'; // info：关联内容一律 dst_id=0（art 未迁移/vod 名称不唯一），汇总计数
    public const VOD_LIST_SEPARATOR_NORMALIZED   = 'vod_list_separator_normalized'; // info：独立审核第五轮 P1-1，vod_actor/director/class/tag 命中 v10 mac_format_text() 分隔符集合并归一化，汇总计数
    public const TABLE_NOT_MIGRATED              = 'table_not_migrated'; // info：mac_vod_repeat/mac_vod_search 等不迁移的表，detail 带残留行数
    public const LEGACY_ADDON_NOT_SUPPORTED      = 'legacy_addon_not_supported'; // warn：v10 第三方插件（addons/），v11 不加载，detail 带版本、启用状态、钩子、install.sql 表与行数
    public const V10_TEMPLATE_MODIFIED           = 'v10_template_modified'; // warn：站长改过 v10 自带 default 模板（与 v10 出厂清单比对），detail 列出改动/新增文件
    public const LEGACY_ADDON_ROUTE_NOT_MIGRATED = 'legacy_addon_route_not_migrated'; // warn：v10 插件路由（addons.php 的 route，含域名绑定），v11 不注册，detail 带规则与目标

    // 阶段 2E2：vod_i18n 步骤（mac_content_lang content_type=vod → vod_i18n）
    public const I18N_LANG_UNSUPPORTED   = 'i18n_lang_unsupported'; // warn：不在 9 语言集合内，按语种汇总
    public const I18N_LANG_TOO_LONG      = 'i18n_lang_too_long'; // error：规范化后仍超过 lang 列宽（12），整行不写
    public const I18N_KEY_UNMAPPED       = 'i18n_key_unmapped'; // warn：data JSON 中无法映射的键，按键名汇总
    public const I18N_DATA_DECODE_FAILED = 'i18n_data_decode_failed'; // warn：data 非合法 JSON，整行不写
    public const I18N_VOD_ORPHAN         = 'i18n_vod_orphan'; // warn：content_id 在目标 vod 表不存在，整行不写

    // 阶段 2E2：vod_play_fail 步骤（mac_vod_play_fail → vod_play_fail）
    public const PLAY_FAIL_VOD_ORPHAN = 'play_fail_vod_orphan'; // warn：vod_id 在目标 vod 表不存在，整行不写

    // ：ulog_unlock 步骤（mac_ulog 购买记录 → content_unlock）
    public const ULOG_UNLOCK_USER_ORPHAN    = 'ulog_unlock_user_orphan'; // warn：user_id 在目标 user 表不存在，整行不写
    public const ULOG_UNLOCK_CONTENT_ORPHAN = 'ulog_unlock_content_orphan'; // warn：内容 id 在目标 vod/art/manga 表不存在，整行不写
    public const ULOG_UNLOCK_MERGED         = 'ulog_unlock_merged'; // info：同一业务键的重复购买记录合并，汇总计数

    //  第 2 批：交易表
    public const COUPON_DISCOUNT_ROUNDED = 'coupon_discount_rounded'; // info：折扣百分比换算成两位小数的应付比例时有舍入
    public const TRADE_JSON_INVALID      = 'trade_json_invalid'; // warn：v10 text 列不是合法 JSON，原文存成 JSON 字符串
    public const ORDER_CODE_DUPLICATE    = 'order_code_duplicate'; // error：源库 order_code 重复，整步不写
    public const CARD_NO_DUPLICATE       = 'card_no_duplicate'; // error：源库 card_no 重复，整步不写

    //  第 3a 批：内容互动表
    public const COMMENT_MID_UNKNOWN        = 'comment_mid_unknown'; // warn：评论 mid 不在 v11 支持的 7 个模块内，照迁（前台不展示）
    public const SHARE_LOG_DAY_INVALID      = 'share_log_day_invalid'; // warn：share_day 不是合法 Ymd，按 share_time 的日期回退
    public const SHARE_LOG_DATE_DUPLICATE   = 'share_log_date_duplicate'; // error：回退后的日期撞 (user_id, mid, rid, share_date) 唯一键，整步不写
    public const SHARE_LOG_SAME_DAY_SKIPPED = 'share_log_same_day_skipped'; // warn：在线升级形态的表没有按天唯一键，同日重复只迁最早一条
    // admin_audit 步骤
    public const ADMIN_AUDIT_MIGRATED        = 'admin_audit_migrated'; // info：本次迁入/预检将迁入的条数与此前已迁入跳过的条数
    public const ADMIN_AUDIT_PAYLOAD_DROPPED = 'admin_audit_payload_dropped'; // warn：载荷解不开或不是完整 JSON，行照迁、载荷不迁（汇总条数与样例 id）；或读不到 v10 配置无法解密

    //  第 3c 批 / 第 5 批 A：动态与日志
    public const DYNAMIC_SOURCE_UNMATCHED = 'dynamic_source_unmatched'; // warn：comment/reply/danmaku 动态在源表里找不到对应行，extra.source_id 留空（兼容层可见、原生时间线不可见）

    //  第 5 批 B：资源站与自定义采集
    public const COLLECT_TYPE_UNKNOWN           = 'collect_type_unknown'; // warn：collect_type 不是 v10 的 1(xml)/2(json)，原样迁入
    public const COLLECT_FILTER_DROPPED         = 'collect_filter_dropped'; // warn：filter_from/filter_year 里不合 v11 格式的项已丢弃
    public const COLLECT_BINDING_TYPE_MISSING   = 'collect_binding_type_missing'; // warn：bind.php 绑定的本地分类在目标 type 表不存在，照写
    public const COLLECT_BINDING_ORPHAN_DROPPED = 'collect_binding_orphan_dropped'; // warn：bind.php 里对不上 v10 采集站与 v11 资源站的前缀，已忽略
    public const CUSTOM_RESOURCE_SITE_NONE      = 'custom_resource_site_none'; // info：v10 没有自定义资源站文件，本步骤无数据
    public const CUSTOM_RESOURCE_SITE_EXISTS    = 'custom_resource_site_exists'; // info：同 URL 的自定义资源站已存在，跳过
    public const CUSTOM_RESOURCE_SITE_INVALID   = 'custom_resource_site_invalid'; // warn：自定义资源站缺 name/url 或 url 不是 http(s)，未迁入
    public const CUSTOM_RESOURCE_SITE_MODIFIED  = 'custom_resource_site_modified'; // warn：本步写入的自定义资源站在 v11 被改过，down 时保留
    public const CJ_NODE_CONFIG_DROPPED         = 'cj_node_config_dropped'; // warn：customize_config/program_config 中 v11 无法表达的项已丢弃
    public const CJ_HISTORY_MD5_INVALID         = 'cj_history_md5_invalid'; // warn：cj_history.md5 不是 32 位十六进制，跳过

    //  第 5 批 C：AI SEO
    public const AI_SEO_CONFIG_MIGRATED = 'ai_seo_config_migrated'; // info：v10 ai_seo 配置迁入（或文件里没有、保持出厂值）
    public const AI_SEO_CONFIG_ADJUSTED = 'ai_seo_config_adjusted'; // warn：v10 ai_seo 某项不合 v11 取值范围，已按说明调整
    public const SEO_AI_RESULT_SKIPPED  = 'seo_ai_result_skipped'; // info：status 不是 1/2（未生成/失败）的结果不迁，v10 前台本来也不读

    // ：监控时序
    public const MONITOR_METRIC_MIGRATED = 'monitor_metric_migrated'; // info：v10 分钟/小时监控时序迁入行数

    // ：告警规则与事件
    public const MONITOR_ALERT_MIGRATED = 'monitor_alert_migrated'; // info：v10 告警规则（含启用数）与事件迁入条数

    // ：AI 内容标注
    public const CONTENT_AI_ANNOTATION_MIGRATED = 'content_ai_annotation_migrated'; // info：v10 标注行数与拆成的 AI 建议条数
    public const CONTENT_AI_ANNOTATION_SKIPPED  = 'content_ai_annotation_skipped'; // info：标注的内容在 v11 不存在或模块不是视频/文章，未迁入

    //  第 3b 批：社交关系与消息
    public const USER_FOLLOW_COUNTS_BACKFILLED = 'user_follow_counts_backfilled'; // info：按迁入的关注关系重算会员关注数/粉丝数
    public const NOTIFY_TYPE_UNMAPPED          = 'notify_type_unmapped'; // info：通知类型在 v11 无对应登记类型，保留原值
    public const NOTIFY_READ_NOT_BROADCAST     = 'notify_read_not_broadcast'; // warn：已读记录指向的通知不是广播，不迁
    public const NOTIFY_LINK_DROPPED           = 'notify_link_dropped'; // warn：通知链接不在白名单内（javascript:、//host 等），置空

    //  第 4 批：任务签到
    public const TASK_LOG_DATE_DUPLICATE           = 'task_log_date_duplicate'; // error：新手任务日期换成 1970-01-01 后撞 (user_id, task_id, log_date) 唯一键，整步不写
    public const USER_ACCESS_CONFIG_MIGRATED       = 'user_access_config_migrated'; // info：访问风控日志配置（monitor 段六个键）已写入/预检将写入/无可迁内容
    public const USER_ACCESS_CONFIG_CLAMPED        = 'user_access_config_clamped'; // warn：某个键的 v10 值超出 v10 保存时的范围，已钳制（detail 带原值与结果）
    public const MONITOR_HEARTBEAT_URL_SKIPPED     = 'monitor_heartbeat_url_skipped'; // warn：v10 monitor.heartbeat_url 命中 SSRF 静态判定（私网/回环/元数据、非 http(s)），未写入（detail 只写 host，）
    public const MAINLAND_IP_LIMIT_MIGRATED        = 'mainland_ip_limit_migrated'; // info：site.mainland_ip_limit 已写入/预检将写入/无可迁内容
    public const MAINLAND_IP_LIMIT_INVALID         = 'mainland_ip_limit_invalid'; // warn：v10 值不是 0/1/2，按 v10 语义当作不限制，写 0
    public const TEMPLATE_MARKET_CONFIG_MIGRATED   = 'template_market_config_migrated'; // info：template_market 已写入/预检将写入/无可迁内容
    public const TEMPLATE_MARKET_CONFIG_INVALID    = 'template_market_config_invalid'; // warn：template_cloud 某键的值 v11 无法接受，该键不写（或按 v10 语义钳制后写入）
    public const ADDON_SIGNATURE_CONFIG_MIGRATED   = 'addon_signature_config_migrated'; // info：plugin_market 本地包签名两键与 legacy_catalog 已写入/预检将写入/无可迁内容
    public const ADDON_SIGNATURE_CONFIG_INVALID    = 'addon_signature_config_invalid'; // warn：v10 公钥文件读不到或不是合法 PEM，该键不写
    public const THEME_DESIGN_MIGRATED             = 'theme_design_migrated'; // info：v10 设计器数据迁入结果（逐主题），或 v10 无 theme_design 目录
    public const THEME_DESIGN_THEME_MISSING        = 'theme_design_theme_missing'; // warn：设计绑定的主题目录在 v11 不存在，数据已迁入、产物未生成
    public const THEME_DESIGN_FILE_INVALID         = 'theme_design_file_invalid'; // warn：设计数据文件不是 JSON 对象、历史文件名不是时间戳，或主题目录名不合法，跳过
    public const ANALYTICS_TRACK_REGION_MIGRATED   = 'analytics_track_region_migrated'; // info：analytics.track_region 已写入/预检将写入/无可迁内容
    public const ANALYTICS_PROFILE_WINDOW_MIGRATED = 'analytics_profile_window_migrated'; // info：analytics.profile_window_days 已写入/预检将写入
    public const ANALYTICS_SERVER_TRACK_MIGRATED   = 'analytics_server_track_migrated'; // info：analytics.server_track 已写入/预检将写入
    public const ANALYTICS_QUALITY_CONFIG_MIGRATED = 'analytics_quality_config_migrated'; // info：analytics.quality_weights/quality_fresh_halflife_days/quality_rank_enabled 已写入/预检将写入
    public const TRUSTED_PROXIES_MIGRATED          = 'trusted_proxies_migrated'; // info：security.trusted_proxies 已写入/预检将写入
    public const TRUSTED_PROXIES_ENTRY_DROPPED     = 'trusted_proxies_entry_dropped'; // warn：v10 trusted_proxies 里不是合法 IP/CIDR 的条目，不迁
    public const ULOG_UNLOCK_FREE_DOWNLOAD_SKIPPED = 'ulog_unlock_free_download_skipped'; // info：积分价为 0 且该片当前下载免费，视为下载历史不迁，汇总计数

    // 阶段 3D：art 步骤（mac_art → art）
    public const ART_TYPE_ORPHAN         = 'art_type_orphan'; // warn：type_id 在目标不存在或 mid≠2，type_id/type_id_1 照写原值
    public const ART_TEXT_TRUNCATED      = 'art_text_truncated'; // warn：文本列超 v11 列宽，已按字符截断
    public const ART_URL_SCHEME_REJECTED = 'art_url_scheme_rejected'; // warn：jump_url/pwd_url 协议不合规，已置空
    public const ART_CONTENT_SANITIZED   = 'art_content_sanitized'; // info：净化后与原值不同的页数汇总
    public const ART_RELATION_UNLINKED   = 'art_relation_unlinked'; // info：关联内容一律 dst_id=0，汇总计数
    public const ART_PAGES_MISMATCH      = 'art_pages_mismatch'; // warn：title/note/content 三列段数不一致
    public const ART_PAGES_OVER_LIMIT    = 'art_pages_over_limit'; // warn：页数超过 500，已照写全部页

    // 阶段 3D：art_i18n 步骤（mac_content_lang content_type=art → art_i18n）
    public const ART_I18N_LANG_UNRECOGNIZED  = 'art_i18n_lang_unrecognized'; // warn：不在 9 语言集合内，已照原样入库，按语种汇总（与 vod_i18n 一致）
    public const ART_I18N_LANG_TOO_LONG      = 'art_i18n_lang_too_long'; // error：原始 lang_code trim 后仍超过 art_i18n.lang 列宽 12，整行不写
    public const ART_I18N_KEY_UNMAPPED       = 'art_i18n_key_unmapped'; // warn：data JSON 中无法映射的键，按键名汇总
    public const ART_I18N_DATA_DECODE_FAILED = 'art_i18n_data_decode_failed'; // warn：data 非合法 JSON，整行不写
    public const ART_I18N_ORPHAN             = 'art_i18n_orphan'; // warn：art_id 在目标 art 表不存在，整行不写

    // 阶段 3D：manga 步骤（mac_manga → manga + manga_chapter）
    public const MANGA_TYPE_ORPHAN              = 'manga_type_orphan'; // warn：type_id 在目标不存在或 mid≠12，type_id/type_id_1 照写原值
    public const MANGA_TEXT_TRUNCATED           = 'manga_text_truncated'; // warn：文本列（含章节名/来源名）超列宽，已按字符截断
    public const MANGA_URL_SCHEME_REJECTED      = 'manga_url_scheme_rejected'; // warn：jump_url/pwd_url 协议不合规，已置空
    public const MANGA_CONTENT_SANITIZED        = 'manga_content_sanitized'; // info：content 净化后与原值不同的漫画数汇总
    public const MANGA_RELATION_UNLINKED        = 'manga_relation_unlinked'; // info：关联内容一律 dst_id=0，汇总计数
    public const MANGA_CHAPTER_URL_EXTRA        = 'manga_chapter_url_extra'; // warn：url 段多于 from 段，多出部分已丢弃
    public const MANGA_PAGE_SCHEME_DROPPED      = 'manga_page_scheme_dropped'; // warn：章节图片协议不合规，按漫画汇总丢弃计数
    public const MANGA_PAGES_OVER_LIMIT         = 'manga_pages_over_limit'; // warn：单章图片数超过 2000，已照写全部
    public const MANGA_CHAPTER_EMPTY            = 'manga_chapter_empty'; // info：0 张图片的章节仍照写，汇总计数
    public const MANGA_EPISODE_FROM_OVERRIDE    = 'manga_episode_from_override'; // info：章节第三段 from 与所属来源名不同，汇总计数（同 vod_episode_from_override）
    public const MANGA_SOURCE_NAME_FILLED       = 'manga_source_name_filled'; // warn：来源名为空但有章节，已填占位名 来源{sid}
    public const MANGA_SOURCE_NAME_SANITIZED    = 'manga_source_name_sanitized'; // warn：来源名含 #/,，已替换为全角字符
    public const MANGA_SOURCE_NAME_DEDUPLICATED = 'manga_source_name_deduplicated'; // warn：同一漫画内来源名重复，已追加 (sid)
    public const MANGA_CHAPTER_FROM_TOO_LONG    = 'manga_chapter_from_too_long'; // error：拼接后 chapter_from 超过 255 字符，整部漫画不写
    public const MANGA_SOURCE_OVERFLOW          = 'manga_source_overflow'; // error：sid>255 或单来源章节数>65535，整部漫画不写
    public const MANGA_I18N_NOT_MIGRATED        = 'manga_i18n_not_migrated'; // info：manga_i18n 无源数据，precheck 提示
    public const MANGA_I18N_SOURCE_ROWS_FOUND   = 'manga_i18n_source_rows_found'; // warn：源库意外存在 content_type=manga 的行，报行数
    public const MANGA_I18N_CHECK_FAILED        = 'manga_i18n_check_failed'; // warn：mac_content_lang 查询异常，manga_i18n 源数据检查未能执行（该表被 ArtI18nStep 无条件依赖，不存在"表可能不存在"的前提，异常必须显形）

    // 阶段 4E：actor 步骤（mac_actor → actor + content_tag/content_class）
    public const ACTOR_TYPE_ORPHAN         = 'actor_type_orphan'; // warn：type_id 在目标 type 表不存在，type_id_1 置 0
    public const ACTOR_TYPE_MID_MISMATCH   = 'actor_type_mid_mismatch'; // warn：type_id 存在但 mid≠8，不中断，type_id_1 仍按其 pid 计算
    public const ACTOR_TEXT_TRUNCATED      = 'actor_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断
    public const ACTOR_URL_SCHEME_REJECTED = 'actor_url_scheme_rejected'; // warn：jump_url 协议不合规，已置空
    public const ACTOR_CONTENT_SANITIZED   = 'actor_content_sanitized'; // info：content 经 HtmlSanitizer 净化后与原值不同，汇总计数
    public const ACTOR_BIRTHDAY_INVALID    = 'actor_birthday_invalid'; // warn：非自由文本日期格式，仍原样搬运

    // 阶段 4E：actor_i18n 步骤（mac_content_lang content_type=actor → actor_i18n）
    public const ACTOR_I18N_LANG_UNRECOGNIZED  = 'actor_i18n_lang_unrecognized'; // warn：不在 9 语言集合内，已照原样入库，按语种汇总
    public const ACTOR_I18N_LANG_TOO_LONG      = 'actor_i18n_lang_too_long'; // error：规范化后仍超过 actor_i18n.lang 列宽 12，整行不写
    public const ACTOR_I18N_KEY_UNMAPPED       = 'actor_i18n_key_unmapped'; // warn：data JSON 中无法映射的键，按键名汇总
    public const ACTOR_I18N_DATA_DECODE_FAILED = 'actor_i18n_data_decode_failed'; // warn：data 非合法 JSON，整行不写
    public const ACTOR_I18N_ORPHAN             = 'actor_i18n_orphan'; // warn：content_id 在目标 actor 表不存在，整行不写

    // 阶段 4E：role 步骤（mac_role → role）
    public const ROLE_VOD_ORPHAN          = 'role_vod_orphan'; // warn：role_rid 在目标 vod 表不存在，整行跳过不写
    public const ROLE_ACTOR_UNMATCHED     = 'role_actor_unmatched'; // info：role_actor 未能按姓名精确匹配到 actor，actor_id 置 0，汇总计数
    public const ROLE_TEXT_TRUNCATED      = 'role_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断
    public const ROLE_URL_SCHEME_REJECTED = 'role_url_scheme_rejected'; // warn：jump_url 协议不合规，已置空
    public const ROLE_CONTENT_SANITIZED   = 'role_content_sanitized'; // info：content 经 HtmlSanitizer 净化后与原值不同，汇总计数

    // 阶段 4E：topic 步骤（mac_topic → topic + content_tag/content_relation）
    public const TOPIC_RELATION_DST_MISSING   = 'topic_relation_dst_missing'; // warn：topic_rel_vod/art 中的 id 在目标表不存在，已丢弃该条
    public const TOPIC_RELATION_TOKEN_INVALID = 'topic_relation_token_invalid'; // warn：topic_rel_vod/art 中的一项解析不出 v10 能匹配到的 id（如 abc、12.9），已跳过，detail 带原值
    public const TOPIC_RELATION_TOKEN_COERCED = 'topic_relation_token_coerced'; // info：topic_rel_vod/art 中的非纯数字项按 v10 MySQL 数字前缀语义解析成 id 迁入（如 12abc→12），detail 带原值
    public const TOPIC_EXTEND_DECODE_FAILED   = 'topic_extend_decode_failed'; // warn：topic_extend 反序列化失败，已写入 {}
    public const TOPIC_EXTEND_KEY_DROPPED     = 'topic_extend_key_dropped'; // warn：topic_extend 中不在 8 个核定键集合内的键已丢弃
    public const TOPIC_TEXT_TRUNCATED         = 'topic_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断
    public const TOPIC_CONTENT_SANITIZED      = 'topic_content_sanitized'; // info：content 经 HtmlSanitizer 净化后与原值不同，汇总计数

    // 阶段 4E：topic_i18n 步骤（mac_content_lang content_type=topic → topic_i18n）
    public const TOPIC_I18N_LANG_UNRECOGNIZED  = 'topic_i18n_lang_unrecognized'; // warn：不在 9 语言集合内，已照原样入库，按语种汇总
    public const TOPIC_I18N_LANG_TOO_LONG      = 'topic_i18n_lang_too_long'; // error：规范化后仍超过 topic_i18n.lang 列宽 12，整行不写
    public const TOPIC_I18N_KEY_UNMAPPED       = 'topic_i18n_key_unmapped'; // warn：data JSON 中无法映射的键，按键名汇总
    public const TOPIC_I18N_DATA_DECODE_FAILED = 'topic_i18n_data_decode_failed'; // warn：data 非合法 JSON，整行不写
    public const TOPIC_I18N_ORPHAN             = 'topic_i18n_orphan'; // warn：content_id 在目标 topic 表不存在，整行不写

    // 阶段 4E：website 步骤（mac_website → website + content_tag/content_class）
    public const WEBSITE_TYPE_ORPHAN           = 'website_type_orphan'; // warn：type_id 在目标 type 表不存在，type_id_1 置 0
    public const WEBSITE_TYPE_MID_MISMATCH     = 'website_type_mid_mismatch'; // warn：type_id 存在但 mid≠11，不中断，type_id_1 仍按其 pid 计算
    public const WEBSITE_TEXT_TRUNCATED        = 'website_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断
    public const WEBSITE_URL_SCHEME_REJECTED   = 'website_url_scheme_rejected'; // warn：jump_url 协议不合规，已置空
    public const WEBSITE_CONTENT_SANITIZED     = 'website_content_sanitized'; // info：content 经 HtmlSanitizer 净化后与原值不同，汇总计数
    public const WEBSITE_SCREENSHOT_OVER_LIMIT = 'website_screenshot_over_limit'; // warn：截图超过 50 项，已截断

    // 阶段 4E：website_i18n 步骤（mac_content_lang content_type=website → website_i18n）
    public const WEBSITE_I18N_LANG_UNRECOGNIZED  = 'website_i18n_lang_unrecognized'; // warn：不在 9 语言集合内，已照原样入库，按语种汇总
    public const WEBSITE_I18N_LANG_TOO_LONG      = 'website_i18n_lang_too_long'; // error：规范化后仍超过 website_i18n.lang 列宽 12，整行不写
    public const WEBSITE_I18N_KEY_UNMAPPED       = 'website_i18n_key_unmapped'; // warn：data JSON 中无法映射的键，按键名汇总
    public const WEBSITE_I18N_DATA_DECODE_FAILED = 'website_i18n_data_decode_failed'; // warn：data 非合法 JSON，整行不写
    public const WEBSITE_I18N_ORPHAN             = 'website_i18n_orphan'; // warn：content_id 在目标 website 表不存在，整行不写

    // 阶段 4E：live_category 步骤（mac_live_category → live_category）
    public const LIVE_CATEGORY_TEXT_TRUNCATED = 'live_category_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断

    // 阶段 4E：live 步骤（mac_live → live + live_url）
    public const LIVE_TEXT_TRUNCATED     = 'live_text_truncated'; // warn：文本列超过 v11 列宽，已按字符截断
    public const LIVE_CONTENT_SANITIZED  = 'live_content_sanitized'; // info：content 经 HtmlSanitizer 净化后与原值不同，汇总计数
    public const LIVE_PROTOCOL_UNKNOWN   = 'live_protocol_unknown'; // warn：live_play_from 不在 hls|flv|rtmp 白名单内，已原样写入，不丢数据
    public const LIVE_URL_SORT_OVERFLOW  = 'live_url_sort_overflow'; // error：live_url 按 # 切分的总段数超过 255，整个频道不写入
    public const LIVE_URL_LINES_OVERFLOW = 'live_url_lines_overflow'; // error：live_url 实际线路数超过 50，整个频道不写入

    // ：pay_config 步骤（v10 maccms.php 的 pay 段支付网关凭据 → v11 pay scope）。报告只写键名，不写值。
    public const PAY_CONFIG_MIGRATED      = 'pay_config_migrated'; // info：写入了哪些键（或为什么什么都没写）
    public const PAY_CONFIG_VALUE_SKIPPED = 'pay_config_value_skipped'; // warn：v10 值不符合 v11 字段要求，该键未写入

    // ：integration_config 步骤（v10 maccms.php 的邮件、短信、公众号、第三方登录、推送、AI、内容语言分组）。报告只写键名，不写值。
    public const INTEGRATION_CONFIG_MIGRATED      = 'integration_config_migrated'; // info：每个 scope 写入了哪些键（或为什么什么都没写）
    public const INTEGRATION_CONFIG_ADJUSTED      = 'integration_config_adjusted'; // warn：v10 值按 v11 范围或语义换算后写入
    public const INTEGRATION_CONFIG_VALUE_SKIPPED = 'integration_config_value_skipped'; // warn：v10 值无法换算或不符合 v11 字段要求，该键未写入
    public const SITE_CONFIG_MIGRATED             = 'site_config_migrated'; // info：每个 scope 写入了哪些键（或为什么什么都没写）
    public const SITE_CONFIG_ADJUSTED             = 'site_config_adjusted'; // warn：v10 值按 v11 范围或语义换算、截断、钳制后写入
    public const SITE_CONFIG_VALUE_SKIPPED        = 'site_config_value_skipped'; // warn：v10 值无法换算或不符合 v11 字段要求，该键未写入
    public const URL_RULE_CONFIG_MIGRATED         = 'url_rule_config_migrated'; // info：url_rule 写入了哪些页型、迁入多少条旧伪静态规则
    public const URL_RULE_CONFIG_UNCONVERTIBLE    = 'url_rule_config_unconvertible'; // error：v10 静态路径或伪静态规则 v11 识别不了（列出原文），这类地址升级后 404 或 301 到频道
    public const URL_RULE_CONFIG_LINK_KEPT        = 'url_rule_config_link_kept'; // warn：v10 静态路径换算不成 url_rule 模板，站内链接按 v11 现值生成，旧静态地址照常同址可达

    // ：msg 步骤（mac_msg → msg，验证码改存 sha256）。
    public const MSG_TYPE_UNKNOWN      = 'msg_type_unknown'; // warn：msg_type 不是 1/2/3，用途留空迁入
    public const MSG_EMAIL_TTL_DEFAULT = 'msg_email_ttl_default'; // info：读不到 v10 email.time，邮件验证码有效期按默认 5 分钟

    // ：operations_config 与 site_domain 步骤（采集、上传、播放器、供应接收、Meili、推送、监控、同义词、站群）。报告只写键名。
    public const OPERATIONS_CONFIG_MIGRATED      = 'operations_config_migrated'; // info：每个 scope 写入了哪些键（或为什么什么都没写）
    public const OPERATIONS_CONFIG_ADJUSTED      = 'operations_config_adjusted'; // warn：v10 值按 v11 范围或语义换算后写入
    public const OPERATIONS_CONFIG_VALUE_SKIPPED = 'operations_config_value_skipped'; // warn：v10 值无法换算或不符合 v11 字段要求，该键未写入
    public const SITE_DOMAIN_MIGRATED            = 'site_domain_migrated'; // info：站群导入结果
    public const SITE_DOMAIN_ADJUSTED            = 'site_domain_adjusted'; // warn：站群条目的字段按 v11 规则换算后导入
    public const SITE_DOMAIN_CONFLICT            = 'site_domain_conflict'; // warn：站群条目未导入（域名非法、已被占用或字段不合规则）
    // ：user_config 步骤（v10 maccms.php 的 user、gbook、comment 段 → v11 user、invite、gbook、comment scope）。
    public const USER_CONFIG_MIGRATED      = 'user_config_migrated'; // info：每个 scope 写入了哪些键（或为什么什么都没写）
    public const USER_CONFIG_ADJUSTED      = 'user_config_adjusted'; // warn：v10 值按 v10 运行时的等价值换算后写入
    public const USER_CONFIG_VALUE_SKIPPED = 'user_config_value_skipped'; // warn：v10 值不合法或 v11 表达不了，该键未写入

    // ：v10 自带插件（addons/aicontent、mpt、adminloginbg、socialws）的启用状态、配置与数据。
    public const V10_PLUGIN_MIGRATED      = 'v10_plugin_migrated'; // info：插件状态、配置、数据的迁移结果
    public const V10_PLUGIN_NOT_MIGRATED  = 'v10_plugin_not_migrated'; // warn：v11 没有对应功能或表达不了，未迁移
    public const V10_PLUGIN_VALUE_SKIPPED = 'v10_plugin_value_skipped'; // warn：v10 值缺失、不合法或超出 v11 范围（已跳过或钳制）

    /** @var array<int, string> */
    public const ALL = [
        self::V10_PLUGIN_MIGRATED,
        self::V10_PLUGIN_NOT_MIGRATED,
        self::V10_PLUGIN_VALUE_SKIPPED,
        self::OPERATIONS_CONFIG_MIGRATED,
        self::OPERATIONS_CONFIG_ADJUSTED,
        self::OPERATIONS_CONFIG_VALUE_SKIPPED,
        self::SITE_DOMAIN_MIGRATED,
        self::SITE_DOMAIN_ADJUSTED,
        self::SITE_DOMAIN_CONFLICT,
        self::MSG_TYPE_UNKNOWN,
        self::MSG_EMAIL_TTL_DEFAULT,
        self::USER_CONFIG_MIGRATED,
        self::USER_CONFIG_ADJUSTED,
        self::USER_CONFIG_VALUE_SKIPPED,
        self::INTEGRATION_CONFIG_MIGRATED,
        self::INTEGRATION_CONFIG_ADJUSTED,
        self::INTEGRATION_CONFIG_VALUE_SKIPPED,
        self::SITE_CONFIG_MIGRATED,
        self::SITE_CONFIG_ADJUSTED,
        self::SITE_CONFIG_VALUE_SKIPPED,
        self::URL_RULE_CONFIG_MIGRATED,
        self::URL_RULE_CONFIG_UNCONVERTIBLE,
        self::URL_RULE_CONFIG_LINK_KEPT,
        self::PAY_CONFIG_MIGRATED,
        self::PAY_CONFIG_VALUE_SKIPPED,
        self::USER_OAUTH_UID_UNTRUSTED,
        self::USER_OAUTH_OPENID_TOO_LONG,
        self::USER_OAUTH_OPENID_DUPLICATE,
        self::TYPE_ID_OUT_OF_RANGE,
        self::TYPE_MID_INVALID,
        self::TYPE_PID_ORPHAN,
        self::TYPE_EN_GENERATED,
        self::TYPE_EN_FALLBACK,
        self::TYPE_EN_NORMALIZED,
        self::TYPE_EN_DEDUPLICATED,
        self::TYPE_EXTEND_DECODE_FAILED,
        self::TYPE_UNION_INVALID,
        self::ADMIN_NAME_DEDUPLICATED,
        self::ADMIN_AUTH_UNMAPPED,
        self::ADMIN_NAME_EMPTY,
        self::ADMIN_ID_INVALID,
        self::GROUP_POPEDOM_DECODE_FAILED,
        self::GROUP_TYPE_RULE_INVALID,
        self::GROUP_ID_INVALID,
        self::GROUP_SEED_OVERWRITTEN,
        self::USER_ID_INVALID,
        self::USER_NAME_EMPTY,
        self::USER_NAME_DEDUPLICATED,
        self::USER_NAME_FORMAT_INVALID,
        self::USER_PID_ORPHAN,
        self::USER_GROUP_MAP_INVALID,
        self::USER_GROUP_MAP_GUEST_SKIPPED,
        self::USER_GROUP_MAP_ORPHAN,
        self::USER_GROUP_MAP_TARGET_MODIFIED,
        self::USER_INVITE_CODE_DUPLICATE,
        self::USER_APP_OWNED_SOURCE_CHANGED,
        self::USER_PASSWORD_LEGACY_TAGGED,
        self::ULOG_USER_ORPHAN,
        self::ULOG_CONTENT_ORPHAN,
        self::ULOG_MERGED,
        self::ANALYTICS_SESSION_MISSING,
        self::ANALYTICS_REGION_UNMAPPED,
        self::ANALYTICS_KEY_HASHED,
        self::ANALYTICS_COHORT_TYPE_CONFLICT,
        self::IMAGE_ERR_MARKER_CONVERTED,
        self::TARGET_NOT_EMPTY,
        self::TARGET_CONFLICT,
        self::TARGET_MODIFIED,
        self::TARGET_DELETED,
        self::UNIQUE_KEY_COLLISION,
        self::LOCK_NOT_ACQUIRED,
        self::V10_ACCOUNT_WRITABLE,
        self::V10_ACCOUNT_AUDIT_FAILED,
        self::V10_CONNECTION_FAILED,
        self::STEP_FAILED,
        self::V10_VERSION_UNSUPPORTED,
        self::V10_VERSION_UNTESTED,
        self::V10_VERSION_UNKNOWN,
        self::V10_TABLE_MISSING,
        self::V10_COLUMN_MISSING,
        self::V10_OPTIONAL_TABLE_MISSING,
        self::V10_OPTIONAL_COLUMN_MISSING,
        self::V10_CHARSET_MISMATCH,
        self::V10_CHARSET_NOT_UTF8MB4,
        self::STORAGE_UNREACHABLE,
        self::POST_MIGRATE_DONE,
        self::POST_MIGRATE_SKIPPED,
        self::POST_MIGRATE_FAILED,
        self::V10_SITE_ROOT_MISSING,
        self::V10_CONFIG_FILE_UNSAFE,
        self::DICT_SORT_CLAMPED,
        self::COLLECT_RULE_LETTER_DROPPED,
        self::CUSTOM_SCHEDULE_ACTION_UNSUPPORTED,
        self::CUSTOM_SCHEDULE_PARAM_INVALID,
        self::CUSTOM_SCHEDULE_COLLECT_CREATED,
        self::CUSTOM_SCHEDULE_COLLECT_AMBIGUOUS,
        self::DICT_CODE_INVALID,
        self::DICT_TEXT_INVALID,
        self::PLAYER_JS_TOO_LARGE,
        self::PLAYER_JS_MISSING,
        self::AUDIT_RULE_TYPE_INVALID,
        self::AUDIT_RULE_ACTION_INVALID,
        self::DICT_CODE_COLLISION,
        self::AI_SEARCH_CONFIG_MIGRATED,
        self::AI_SEARCH_CONFIG_ADJUSTED,
        self::UPLOAD_CONFIG_MIGRATED,
        self::UPLOAD_CONFIG_ADJUSTED,
        self::UPLOAD_DRIVER_PENDING,
        self::IP_BLOCK_PORT_SUFFIX_SKIPPED,
        self::IP_BLOCK_INVALID_SKIPPED,
        self::IP_BLOCK_WHITELISTED_SKIPPED,
        self::IP_BLOCK_ALREADY_MIGRATED,
        self::IP_BLOCK_MIGRATED,
        self::IP_BLOCK_SYNC_FAILED,
        self::VOD_YEAR_INVALID,
        self::VOD_STATUS_INVALID,
        self::VOD_TYPE_ORPHAN,
        self::VOD_TEXT_TRUNCATED,
        self::VOD_CONTENT_SANITIZED,
        self::VOD_URL_SCHEME_REJECTED,
        self::VOD_SOURCE_FLAG_EMPTY,
        self::VOD_SOURCE_SEGMENTS_MISMATCH,
        self::VOD_SOURCE_OVERFLOW,
        self::VOD_EPISODE_FROM_OVERRIDE,
        self::VOD_SOURCE_FLAG_UNKNOWN,
        self::VOD_PERSON_UNLINKED,
        self::VOD_PLOT_SEGMENTS_MISMATCH,
        self::VOD_RELATION_UNLINKED,
        self::VOD_LIST_SEPARATOR_NORMALIZED,
        self::TABLE_NOT_MIGRATED,
        self::LEGACY_ADDON_NOT_SUPPORTED,
        self::V10_TEMPLATE_MODIFIED,
        self::LEGACY_ADDON_ROUTE_NOT_MIGRATED,
        self::I18N_LANG_UNSUPPORTED,
        self::I18N_LANG_TOO_LONG,
        self::I18N_KEY_UNMAPPED,
        self::I18N_DATA_DECODE_FAILED,
        self::I18N_VOD_ORPHAN,
        self::PLAY_FAIL_VOD_ORPHAN,
        self::ULOG_UNLOCK_USER_ORPHAN,
        self::ULOG_UNLOCK_CONTENT_ORPHAN,
        self::ULOG_UNLOCK_MERGED,
        self::ULOG_UNLOCK_FREE_DOWNLOAD_SKIPPED,
        self::USER_ACCESS_CONFIG_MIGRATED,
        self::USER_ACCESS_CONFIG_CLAMPED,
        self::MONITOR_HEARTBEAT_URL_SKIPPED,
        self::MAINLAND_IP_LIMIT_MIGRATED,
        self::MAINLAND_IP_LIMIT_INVALID,
        self::TEMPLATE_MARKET_CONFIG_MIGRATED,
        self::TEMPLATE_MARKET_CONFIG_INVALID,
        self::ADDON_SIGNATURE_CONFIG_MIGRATED,
        self::ADDON_SIGNATURE_CONFIG_INVALID,
        self::THEME_DESIGN_MIGRATED,
        self::THEME_DESIGN_THEME_MISSING,
        self::THEME_DESIGN_FILE_INVALID,
        self::ANALYTICS_TRACK_REGION_MIGRATED,
        self::ANALYTICS_PROFILE_WINDOW_MIGRATED,
        self::ANALYTICS_SERVER_TRACK_MIGRATED,
        self::ANALYTICS_QUALITY_CONFIG_MIGRATED,
        self::TRUSTED_PROXIES_MIGRATED,
        self::TRUSTED_PROXIES_ENTRY_DROPPED,
        self::ART_TYPE_ORPHAN,
        self::ART_TEXT_TRUNCATED,
        self::ART_URL_SCHEME_REJECTED,
        self::ART_CONTENT_SANITIZED,
        self::ART_RELATION_UNLINKED,
        self::ART_PAGES_MISMATCH,
        self::ART_PAGES_OVER_LIMIT,
        self::ART_I18N_LANG_UNRECOGNIZED,
        self::ART_I18N_LANG_TOO_LONG,
        self::ART_I18N_KEY_UNMAPPED,
        self::ART_I18N_DATA_DECODE_FAILED,
        self::ART_I18N_ORPHAN,
        self::MANGA_TYPE_ORPHAN,
        self::MANGA_TEXT_TRUNCATED,
        self::MANGA_URL_SCHEME_REJECTED,
        self::MANGA_CONTENT_SANITIZED,
        self::MANGA_RELATION_UNLINKED,
        self::MANGA_CHAPTER_URL_EXTRA,
        self::MANGA_PAGE_SCHEME_DROPPED,
        self::MANGA_PAGES_OVER_LIMIT,
        self::MANGA_CHAPTER_EMPTY,
        self::MANGA_EPISODE_FROM_OVERRIDE,
        self::MANGA_SOURCE_NAME_FILLED,
        self::MANGA_SOURCE_NAME_SANITIZED,
        self::MANGA_SOURCE_NAME_DEDUPLICATED,
        self::MANGA_CHAPTER_FROM_TOO_LONG,
        self::MANGA_SOURCE_OVERFLOW,
        self::MANGA_I18N_NOT_MIGRATED,
        self::MANGA_I18N_SOURCE_ROWS_FOUND,
        self::MANGA_I18N_CHECK_FAILED,
        self::ACTOR_TYPE_ORPHAN,
        self::ACTOR_TYPE_MID_MISMATCH,
        self::ACTOR_TEXT_TRUNCATED,
        self::ACTOR_URL_SCHEME_REJECTED,
        self::ACTOR_CONTENT_SANITIZED,
        self::ACTOR_BIRTHDAY_INVALID,
        self::ACTOR_I18N_LANG_UNRECOGNIZED,
        self::ACTOR_I18N_LANG_TOO_LONG,
        self::ACTOR_I18N_KEY_UNMAPPED,
        self::ACTOR_I18N_DATA_DECODE_FAILED,
        self::ACTOR_I18N_ORPHAN,
        self::ROLE_VOD_ORPHAN,
        self::ROLE_ACTOR_UNMATCHED,
        self::ROLE_TEXT_TRUNCATED,
        self::ROLE_URL_SCHEME_REJECTED,
        self::ROLE_CONTENT_SANITIZED,
        self::TOPIC_RELATION_DST_MISSING,
        self::TOPIC_RELATION_TOKEN_INVALID,
        self::TOPIC_RELATION_TOKEN_COERCED,
        self::TOPIC_EXTEND_DECODE_FAILED,
        self::TOPIC_EXTEND_KEY_DROPPED,
        self::TOPIC_TEXT_TRUNCATED,
        self::TOPIC_CONTENT_SANITIZED,
        self::TOPIC_I18N_LANG_UNRECOGNIZED,
        self::TOPIC_I18N_LANG_TOO_LONG,
        self::TOPIC_I18N_KEY_UNMAPPED,
        self::TOPIC_I18N_DATA_DECODE_FAILED,
        self::TOPIC_I18N_ORPHAN,
        self::WEBSITE_TYPE_ORPHAN,
        self::WEBSITE_TYPE_MID_MISMATCH,
        self::WEBSITE_TEXT_TRUNCATED,
        self::WEBSITE_URL_SCHEME_REJECTED,
        self::WEBSITE_CONTENT_SANITIZED,
        self::WEBSITE_SCREENSHOT_OVER_LIMIT,
        self::WEBSITE_I18N_LANG_UNRECOGNIZED,
        self::WEBSITE_I18N_LANG_TOO_LONG,
        self::WEBSITE_I18N_KEY_UNMAPPED,
        self::WEBSITE_I18N_DATA_DECODE_FAILED,
        self::WEBSITE_I18N_ORPHAN,
        self::LIVE_CATEGORY_TEXT_TRUNCATED,
        self::LIVE_TEXT_TRUNCATED,
        self::LIVE_CONTENT_SANITIZED,
        self::LIVE_PROTOCOL_UNKNOWN,
        self::LIVE_URL_SORT_OVERFLOW,
        self::LIVE_URL_LINES_OVERFLOW,
        self::CONTENT_I18N_ORPHAN,
        self::CONTENT_I18N_LANG_UNRECOGNIZED,
        self::CONTENT_I18N_LANG_TOO_LONG,
        self::CONTENT_I18N_DATA_DECODE_FAILED,
        self::CONTENT_I18N_KEY_UNMAPPED,
        self::CONTENT_I18N_KEY_COLLISION,
        self::CONTENT_I18N_TABLE_MISSING,
        self::CONTENT_I18N_FIELD_TOO_LONG,
        self::LEGACY_CONFIG_DATAFILTER_REJECTED,
        self::LEGACY_CONFIG_AMOUNT_ADJUSTED,
        self::LEGACY_CONFIG_VALUE_SKIPPED,
        self::LEGACY_CONFIG_KEY_UNMAPPED,
        self::LEGACY_CONFIG_KEY_DEPLOY,
        self::THEME_CONFIG_INVALID,
        self::THEME_CONFIG_UNMAPPED,
        self::LIST_COVER_MIGRATE_SUMMARY,
        self::LIST_COVER_MIGRATE_UPDATED,
        self::LIST_COVER_MIGRATE_MISSING_TYPE,
        self::LIST_COVER_MIGRATE_LIVE_SKIPPED,
        self::LIST_COVER_MIGRATE_TABLE_MISSING,
        self::UPLOAD_DIR_MISSING,
        self::UPLOAD_FILES_SUMMARY,
        self::UPLOAD_FILE_SKIPPED,
        self::UPLOAD_FILE_VERIFY_FAILED,
        self::UPLOAD_ANNEX_DANGLING,
        self::UPLOAD_ANNEX_UNREADABLE,
        self::COUPON_DISCOUNT_ROUNDED,
        self::TRADE_JSON_INVALID,
        self::ORDER_CODE_DUPLICATE,
        self::CARD_NO_DUPLICATE,
        self::COMMENT_MID_UNKNOWN,
        self::SHARE_LOG_DAY_INVALID,
        self::ADMIN_AUDIT_MIGRATED,
        self::ADMIN_AUDIT_PAYLOAD_DROPPED,
        self::SHARE_LOG_DATE_DUPLICATE,
        self::SHARE_LOG_SAME_DAY_SKIPPED,
        self::USER_FOLLOW_COUNTS_BACKFILLED,
        self::NOTIFY_TYPE_UNMAPPED,
        self::NOTIFY_READ_NOT_BROADCAST,
        self::NOTIFY_LINK_DROPPED,
        self::TASK_LOG_DATE_DUPLICATE,
        self::DYNAMIC_SOURCE_UNMATCHED,
        self::COLLECT_TYPE_UNKNOWN,
        self::COLLECT_FILTER_DROPPED,
        self::COLLECT_BINDING_TYPE_MISSING,
        self::COLLECT_BINDING_ORPHAN_DROPPED,
        self::CUSTOM_RESOURCE_SITE_NONE,
        self::CUSTOM_RESOURCE_SITE_EXISTS,
        self::CUSTOM_RESOURCE_SITE_INVALID,
        self::CUSTOM_RESOURCE_SITE_MODIFIED,
        self::CJ_NODE_CONFIG_DROPPED,
        self::CJ_HISTORY_MD5_INVALID,
        self::AI_SEO_CONFIG_MIGRATED,
        self::AI_SEO_CONFIG_ADJUSTED,
        self::SEO_AI_RESULT_SKIPPED,
        self::CONTENT_AI_ANNOTATION_MIGRATED,
        self::CONTENT_AI_ANNOTATION_SKIPPED,
        self::MONITOR_METRIC_MIGRATED,
        self::MONITOR_ALERT_MIGRATED,
    ];
}
