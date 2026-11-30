<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use InvalidArgumentException;
use think\facade\Lang;

/**
 * 定时任务显式注册表（阶段 12「后台管理全集」计划任务包 12F，取舍 7：
 * 「定时任务清单来自显式注册表，不扫描类目录、不由配置值拼类名」，写法
 * 照抄 `app\common\service\points\PointsBizTypeRegistry`/
 * `app\common\service\sms\SmsDriverRegistry`——显式静态清单，未登记的 key
 * 一律拒绝。
 *
 * 登记的前 10 项精确对应 2026-09-17 实测的 <部署服务器> scheduler 当前循环内容
 * （见任务描述「先读」第 5 点）：
 * 登记的前 10 项精确对应 2026-09-17 实测的 <部署服务器> scheduler 当前循环
 * 内容（见任务描述「先读」第 5 点）：
 *
 * - 每轮都跑（约 60 秒一轮）：`buffer_flush`/`vod_publish_due`/
 *   `meili_check_tasks`/`user_expire_vip`/`collect_dispatch_due`/
 *   `push_dispatch_due`。
 * - 按时刻触发一次：`user_profile_calc`（每天 04:00）、
 *   `cj_history_prune`（每天 04:10）、`notify_prune`（每天 04:20）、
 *   `chatroom_clean`（每小时第 20 分）。
 *
 * 第 11 项 `dashboard_refresh`（阶段 12「后台管理全集」计划任务包 12B，
 * 取舍 6）：登记为 `hourly_at`（第 15 分），**不是** `every_cycle`——
 * 2026-09-18 独立审核第 1 轮 P1 指出 `refresh()` 每次都要对 vod/art/
 * manga/actor/topic 做 `WHERE recycled_at IS NULL` 的 COUNT（绝大多数
 * 行 `recycled_at` 为 NULL，命中近全表）、对 `user` 做完全无 WHERE 的
 * COUNT，v10 真实库是百万级，每 60 秒跑一次是持续性的近全表扫描负载，
 * 且偏离本项目"可容错统计走 Valkey 异步批量写"的既定口径。修复没有改
 * 统计口径本身（`information_schema.tables.table_rows` 是估算值且无法
 * 表达 `WHERE recycled_at IS NULL` 这个"不含回收站"的语义；接入异步计数
 * 缓冲要求在全部内容 Service 的 insert/delete 路径上维护计数器，改动面
 * 与长期漂移风险都不划算）——只是把这几个精确 COUNT 的**执行频率**从
 * 60 秒一次降到 1 小时一次：仪表板的总量数字本来就不需要 60 秒的新鲜度。
 * `hourly_at` 是既有 3 种 `frequency.type` 里离"每 10 分钟"目标最近的
 * 一种（不新增 frequency 类型），第 15 分是为了避开 `chatroom_clean`
 * 的第 20 分。TTL 与容忍次数的重新核算见
 * `app\common\service\dashboard\DashboardSummaryService` 类文档
 * 「TTL 与刷新周期的关系」。并发安全论证同样见该类文档——它是一次
 * "重算并整体覆盖 Valkey 缓存"的幂等操作，与 scheduler 自动执行之间的
 * 并发（`schedule_lock` 只保护"手动触发之间"，不覆盖"手动 vs 自动"，见
 * `docs/contracts/admin-schedules.md`「并发保护」一节）不会产生错误结果，
 * 满足登记进本注册表的前提条件。部署清单（降频后 scheduler 循环该怎么
 * 改，漏配会有什么症状）见 `docs/contracts/admin-dashboard.md`
 * 「部署清单」一节。
 * 第 16 项 `open_app_quota_archive`（每天 05:20）是阶段 15「API 平台」
 * 计划任务包 15C「配额与限流」新增：把 Valkey 里第三方应用的配额用量/
 * 被拒次数计数归档进 `open_app_quota_daily`（见
 * `app\common\command\OpenAppQuotaArchive` 类文档）。`04:00`/`04:10`/
 * `04:20`/`04:30`/`04:40`/`04:50`/`05:00`（15A 的 `open_app_log_prune`）/
 * `05:10`（15E 的 `payment_callback_log_prune`，见下）均已被占用，本项
 * 选择错开到 `05:20`，与 `hourly_at` 既有的第 15/20 分
 * （`dashboard_refresh`/`chatroom_clean`，二者是"每小时"而非"每天"触发，
 * 机制不同、时刻数字巧合无实际冲突，仍尽量错开以减少排查时的心智负担）
 * 分别独立。<部署服务器> scheduler 循环尚未接入，同
 * `annex_prune`/`sitemap_build`/`open_app_log_prune`，见交付报告的
 * scheduler 改动建议。
 * 第 17 项 `payment_callback_log_prune`（每天 05:10）是阶段 15「API 平台」
 * 计划任务包 15E「支付订单与回调的后台可见性」新增：清理超过保留期的
 * 支付回调流水 `payment_callback_log`（见
 * `app\common\command\PaymentCallbackLogPrune` 类文档）。选 `05:10`
 * 是为了错开 `05:00`（`open_app_log_prune`）与 `05:20`
 * （`open_app_quota_archive`）。
 *
 * 第 12 项 `data_replace_prune`（每天 04:30）是阶段 12「后台管理全集」
 * 计划任务包 12E「批量数据操作」独立审核第一轮返工项 4 新增，<部署服务器>
 * scheduler 循环尚未包含它——需要作者确认后手动加入（`../deploy/` 在
 * 仓库外，本类只负责登记显式清单，不负责真正把它接进那个循环）。
 *
 * `buffer_flush` 对应新增的 `php think buffer:flush-all`
 * （{@see \app\common\command\BufferFlushAll}）而不是 `buffer:flush`
 * 本身——后者需要一个 `name` 参数，scheduler 实际是"遍历
 * `config/buffer.php` 全部键各跑一次"，注册表里把它视为概念上的一个任务，
 * 手动触发时语义对齐 scheduler 的实际行为（刷写全部缓冲），不需要在这张
 * 注册表里为每个缓冲名重复登记一行（缓冲名本身已经是
 * `app\common\buffer\BufferRegistry` 管辖的另一张显式注册表，两者不重复
 * 定义同一份数据）。
 *
 * `frequency` 的两种取值口径（`docs/contracts/admin-schedules.md`「下次
 * 预计时间」一节）：
 * - `every_cycle`：scheduler 每轮都执行，没有独立的下一次时刻，
 *   `interval_seconds` 只是 scheduler 循环节奏的说明，不代表精确调度。
 * - `daily_at`/`hourly_at`：scheduler 在 `date +%H%M`/`date +%M` 命中时
 *   触发，`ScheduleService::nextRunAt()` 据此算出下一次命中的具体时刻。
 */
final class ScheduleRegistry
{
    /**
     * `command_class` 只供内部执行用（{@see \app\common\job\Schedule\RunJob}
     * 直接 `app($class)->run(new Input([]), new Output('buffer'))`，同
     * `tests/Feature/WebPush/PushDispatchDueTest.php` 已验证过的「直接
     * new 命令类调用 run()，不依赖 Console 实例」写法——`think\console\
     * Command::mergeConsoleDefinition()` 在 `$this->console` 为 null 时
     * 直接短路返回，命令自身 `configure()` 里声明的可选参数/选项默认值
     * 照常生效），不出现在 API 响应里；`command` 是给站长看的展示名，
     * 与 `php think <command>` 的实际命令名一致。
     *
     * 可选字段 `toggleable`：显式写 `true` 才表示该任务允许站长在后台启停；
     * 缺省即不可停用。核心任务（缓冲刷写等）不要声明。`get()`/`all()` 恒返回布尔 `toggleable`。
     *
     * @var array<string, array{command: string, command_class: class-string, description: string, frequency: array<string, int|string>, toggleable?: bool}>
     */
    private const ENTRIES = [
        'buffer_flush' => [
            'command'       => 'buffer:flush-all',
            'command_class' => \app\common\command\BufferFlushAll::class,
            'description'   => '刷写全部异步缓冲计数到业务表（遍历 config/buffer.php 已登记的全部缓冲名）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // ：热搜词来自已落库的 `search_query_log`，搜索只写 Valkey 缓冲；单独登记一项让站长在
        // 「定时任务」页看见、可手动触发，并保证热词不依赖 SSH 就会更新。与 `buffer_flush` 互不冲突（同一把刷写锁）。
        'search_hot_refresh' => [
            'command'       => 'search:hot-refresh',
            'command_class' => \app\common\command\SearchHotRefresh::class,
            'description'   => '刷新热搜词：把搜索关键词缓冲刷进搜索日志表，前台热搜词与后台搜索日志随之更新',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
            // ：#357 要求这条任务可开关；目前注册表里唯一声明可停用的任务。
            'toggleable' => true,
        ],
        'vod_publish_due' => [
            'command'       => 'vod:publish-due',
            'command_class' => \app\common\command\VodPublishDue::class,
            'description'   => '发布到期的定时上架影片',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        'meili_check_tasks' => [
            'command'       => 'meili:check-tasks',
            'command_class' => \app\common\command\MeiliTaskCheck::class,
            'description'   => '检查 Meilisearch 异步索引任务状态',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        'user_expire_vip' => [
            'command'       => 'user:expire-vip',
            'command_class' => \app\common\command\UserExpireVip::class,
            'description'   => '清理已过期的会员 VIP 组映射',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        'collect_dispatch_due' => [
            'command'       => 'collect:dispatch-due',
            'command_class' => \app\common\command\CollectDispatchDue::class,
            'description'   => '投递到期的外部数据源同步任务，并复位卡死超时的采集运行记录',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        'push_dispatch_due' => [
            'command'       => 'push:dispatch-due',
            'command_class' => \app\common\command\PushDispatchDue::class,
            'description'   => '投递待推送的 Web Push 批次，并复位卡死超时的批次',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        'user_profile_calc' => [
            'command'       => 'user:profile-calc',
            'command_class' => \app\common\command\UserProfileCalc::class,
            'description'   => '计算用户画像',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:00'],
        ],
        'cj_history_prune' => [
            'command'       => 'cj:history-prune',
            'command_class' => \app\common\command\CjHistoryPrune::class,
            'description'   => '清理超期的自定义采集去重历史',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:10'],
        ],
        'notify_prune' => [
            'command'       => 'notify:prune',
            'command_class' => \app\common\command\NotifyPrune::class,
            'description'   => '清理超期的站内通知',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:20'],
        ],
        'chatroom_clean' => [
            'command'       => 'chatroom:clean',
            'command_class' => \app\common\command\ChatroomClean::class,
            'description'   => '清理超期的聊天室历史消息',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 20],
        ],
        // ：官方安全更新检查（无人打开后台也执行；默认启用、站长可停用）。
        // 频率按协议 §8：security 900 s、stable 21600 s，由命令内部按 update.channel 判定；
        // 注册表按最短周期 900 s 调度，命令自己对 stable 做缓存跳过（不会多出站）。
        'update_check' => [
            'command'       => 'update:check',
            'command_class' => \app\common\command\UpdateCheck::class,
            'description'   => '拉取并验签官方更新清单；无人登录也会发现安全更新（默认启用、可停用）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 900],
            'toggleable'    => true,
        ],
        'dashboard_refresh' => [
            'command'       => 'dashboard:refresh',
            'command_class' => \app\common\command\DashboardRefresh::class,
            'description'   => '重新计算仪表板聚合数据（内容数/会员数/队列积压/采集运行中任务数/Meili 状态/对象存储用量）并写入 Valkey 缓存',
            // 2026-09-18 独立审核第 1 轮 P1 降频：从 every_cycle（60 秒）
            // 改为 hourly_at（每小时第 15 分），理由见上方类文档。
            'frequency' => ['type' => 'hourly_at', 'minute' => 15],
        ],
        // 阶段 12「后台管理全集」计划任务包 12E「批量数据操作」独立审核
        // 第一轮返工项 4 新增：清理超过保留期的已完结批量替换任务及其
        // 原值快照，避免 `data_replace_task_row` 无界增长（同阶段 8
        // 孤儿 `ext_sync_job` 是同一类欠债，本次不重复欠）。04:30 排在
        // `notify_prune`（04:20）之后、不与既有 daily_at 任务撞时刻。
        'data_replace_prune' => [
            'command'       => 'data-replace:prune',
            'command_class' => \app\common\command\DataReplacePrune::class,
            'description'   => '清理超过保留天数的已完结批量数据替换任务及其原值快照',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:30'],
        ],
        'theme_display_sync_annex' => [
            'command'       => 'theme-display:sync-annex',
            'command_class' => \app\common\command\ThemeDisplaySyncAnnex::class,
            'description'   => '同步主题呈现配置图片的附件引用',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:35'],
        ],
        'plugin_prune_versions' => [
            'command'       => 'plugin:prune-versions',
            'command_class' => \app\common\command\PluginPruneVersions::class,
            'description'   => '回收对象存储里超出保留份数的市场插件历史版本与上传中断遗留的孤儿文件',
            // （PLG-5）：04:00~06:20 的整点/半点档已被占用，错开选 `06:30`（daily_at，不新增 frequency 类型）。
            'frequency' => ['type' => 'daily_at', 'time' => '06:30'],
        ],
        'template_prune_versions' => [
            'command'       => 'template:prune-versions',
            'command_class' => \app\common\command\TemplatePruneVersions::class,
            'description'   => '回收对象存储里超出保留份数的动态模板包历史版本与写入中断遗留的孤儿文件',
            // ：04:00~06:30 的整点/半点档已被占用，错开选 `06:40`（daily_at，不新增 frequency 类型）。
            'frequency' => ['type' => 'daily_at', 'time' => '06:40'],
        ],
        'annex_prune' => [
            'command'       => 'annex:prune',
            'command_class' => \app\common\command\AnnexPrune::class,
            'description'   => '清理未被引用且超过保留天数的孤儿附件（含对象存储侧物理删除）',
            // 阶段 13「系统设置与外部整合」计划任务包 13A：`04:00`/`04:10`/
            // `04:20` 已被 `user_profile_calc`/`cj_history_prune`/
            // `notify_prune` 占用，`hourly_at` 的第 15/20 分也已被
            // `dashboard_refresh`/`chatroom_clean` 占用，错开选 `04:40`
            // （daily_at，不新增 frequency 类型）。
            'frequency' => ['type' => 'daily_at', 'time' => '04:40'],
        ],
        // 阶段 14「SEO、静态化、多域名」计划任务包 14C：按域名生成
        // sitemap 分片与索引（取舍 4）。不需要每分钟级新鲜度——内容变化
        // 到 sitemap 更新之间有几十分钟延迟是可接受的，选 `daily_at`
        // 而不是 `every_cycle`；`04:00`/`04:10`/`04:20`/`04:40` 已被占用，
        // `hourly_at` 第 15/20 分也已被占用，错开选 `04:50`。
        'sitemap_build' => [
            'command'       => 'sitemap:build',
            'command_class' => \app\common\command\SitemapBuild::class,
            'description'   => '按域名生成 sitemap 分片与索引，产物写入对象存储',
            'frequency'     => ['type' => 'daily_at', 'time' => '04:50'],
        ],
        // 阶段 15「API 平台」计划任务包 15A「应用凭据」：第三方应用调用
        // 流水是逐条追加的日志表，定期归档（见迁移
        // `20260920000102_create_open_app_log_table.php`「分区 vs 定期
        // 归档」一节）。`04:00`/`04:10`/`04:20`/`04:30`/`04:40`/`04:50`
        // 均已被占用，`hourly_at` 第 15/20 分也已被占用，错开选 `05:00`。
        'open_app_log_prune' => [
            'command'       => 'open-app-log:prune',
            'command_class' => \app\common\command\OpenAppLogPrune::class,
            'description'   => '清理超过保留天数的第三方应用调用流水',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:00'],
        ],
        // 阶段 15「API 平台」计划任务包 15E：清理超过保留期的支付回调流水
        // （`payment_callback_log`），避免无界增长。`04:00`~`04:50`、`05:00`
        // （`open_app_log_prune`）均已被占用，`hourly_at` 第 15/20 分也已
        // 被占用，错开选 `05:10`（`open_app_quota_archive` 占用 `05:20`，
        // 二者不冲突）。
        'payment_callback_log_prune' => [
            'command'       => 'payment-callback-log:prune',
            'command_class' => \app\common\command\PaymentCallbackLogPrune::class,
            'description'   => '清理超过保留天数的支付回调流水（payment_callback_log）',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:10'],
        ],
        // 阶段 15「API 平台」计划任务包 15C「配额与限流」：见上方类文档
        // 「第 16 项」一节的时刻选择说明。
        'open_app_quota_archive' => [
            'command'       => 'open-app-quota:archive',
            'command_class' => \app\common\command\OpenAppQuotaArchive::class,
            'description'   => '把第三方应用的配额用量/被拒次数计数从 Valkey 归档进 open_app_quota_daily',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:20'],
        ],
        // 阶段 16「AI 与数据分析」计划任务包 16A「埋点收集与明细存储」
        // （取舍 7）：清理超过保留期的埋点明细三张表
        // （stat_session/stat_pv/stat_event），见
        // `app\common\command\StatPrune`/`app\common\service\analytics\
        // StatPruneService` 类文档。`04:00`~`04:50`、`05:00`
        // （`open_app_log_prune`）、`05:10`（`payment_callback_log_prune`）、
        // `05:20`（`open_app_quota_archive`）均已被占用，错开选 `05:30`。
        'stat_prune' => [
            'command'       => 'stat:prune',
            'command_class' => \app\common\command\StatPrune::class,
            'description'   => '清理超过保留天数的埋点明细（stat_session/stat_pv/stat_event）',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:30'],
        ],
        // 阶段 16「AI 与数据分析」计划任务包 16B「聚合与留存」（取舍 6）：
        // 每小时把明细预计算成小时粒度聚合 `stat_hour`。登记的是零参数
        // 包装命令 `stat:rollup-hour`（{@see \app\common\command\
        // StatRollupHour}），不是计划原文里带 `--granularity` 必填选项的
        // `stat:rollup`——原因见 `StatRollupHour` 类文档「为什么需要这个
        // 独立命令」一节：`RunJob` 固定用零参数 `Input` 调度，无法传
        // `--granularity`，与该选项被刻意设计成"必填、不给静默默认值"
        // 直接冲突，解法沿用本仓库 `buffer_flush`→`buffer:flush-all`
        // 的既有先例。`hourly_at` 第 15/20 分已被 `dashboard_refresh`/
        // `chatroom_clean` 占用，错开选第 05 分。
        'stat_rollup_hour' => [
            'command'       => 'stat:rollup-hour',
            'command_class' => \app\common\command\StatRollupHour::class,
            'description'   => '计算最近一个已完整结束的小时粒度聚合（stat_hour）',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 5],
        ],
        // 每天凌晨把前一天的明细预计算成日粒度聚合 `stat_day`
        // （{@see \app\common\command\StatRollupDay}，同样是零参数包装
        // 命令，理由同上）。**必须早于 `stat_prune`（05:30）跑完**——
        // 取舍 7：原始明细有保留期，被清理之后就聚合不出正确结果；选
        // 凌晨刚过 0 点（而不是贴着 05:30 之前）是因为"昨天"这个 bucket
        // 从 0 点起就已经完整结束，没有理由让它在原始明细里躺一整个
        // 白天才被聚合，越早跑完距离 `stat_prune` 的安全余量越大。
        // `daily_at 00:05` 未与既有任何 daily_at 时刻冲突。
        'stat_rollup_day' => [
            'command'       => 'stat:rollup-day',
            'command_class' => \app\common\command\StatRollupDay::class,
            'description'   => '计算最近一个已完整结束的日粒度聚合（stat_day）',
            'frequency'     => ['type' => 'daily_at', 'time' => '00:05'],
        ],
        // 每天凌晨按日批计算留存表 `stat_retention`（取舍 9）。`--days`/
        // `--at` 均有默认值（省略时分别取 7、"昨天"），零参数调度天然
        // 可用，不需要额外包装命令。排在 `stat_rollup_day`（00:05）之后
        // 10 分钟——留存计算读的是 `stat_session` 原始明细而不是
        // `stat_day`，与日粒度聚合并无先后依赖，选择错开只是为了避免
        // 两个批处理任务在同一分钟抢锁/抢连接，可读性优先。同样早于
        // `stat_prune`（05:30），`daily_at 00:20` 未与既有时刻冲突。
        'stat_retention' => [
            'command'       => 'stat:retention',
            'command_class' => \app\common\command\StatRetention::class,
            'description'   => '按日批计算留存表（stat_retention：首访日 x 回访间隔 x 近似访客数）',
            'frequency'     => ['type' => 'daily_at', 'time' => '00:20'],
        ],
        // 阶段 17「监控与安全」计划任务包 17A「管理员审计」（取舍 1/8）：
        // 清理超过保留天数的 admin_audit 表，见
        // `app\common\command\AuditPrune`/
        // `app\common\service\audit\AdminAuditPruneService` 类文档。
        // `04:00`~`04:50`、`05:00`（`open_app_log_prune`）、`05:10`
        // （`payment_callback_log_prune`）、`05:20`（`open_app_quota_archive`）、
        // `05:30`（`stat_prune`）均已被占用，错开选 `05:40`（阶段 17 并行
        // 任务包号段划分：17B 用 `05:50`，17E 用 `06:00`）。
        'audit_prune' => [
            'command'       => 'audit:prune',
            'command_class' => \app\common\command\AuditPrune::class,
            'description'   => '清理超过保留天数的管理员操作审计（admin_audit）',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:40'],
        ],
        // 阶段 17「监控与安全」计划任务包 17E「访问日志」（取舍 8）：清理
        // 超过保留天数的 access_log。`00:05`~`00:20`、`04:00`~`04:50`、
        // `05:00`~`05:30`（既有各 daily_at 项）均已被占用，选 `06:00`
        // 错开。
        'access_log_prune' => [
            'command'       => 'access-log:prune',
            'command_class' => \app\common\command\AccessLogPrune::class,
            'description'   => '清理超过保留天数的访问日志（access_log）',
            'frequency'     => ['type' => 'daily_at', 'time' => '06:00'],
        ],
        'user_access_log_prune' => [
            'command'       => 'user-access-log:prune',
            'command_class' => \app\common\command\UserAccessLogPrune::class,
            'description'   => 'schedule.user_access_log_prune.description',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 40],
        ],
        // 阶段 17「监控与安全」计划任务包 17B「指标与监控」：把
        // `MetricsService` 写进 Valkey 的分钟桶依次汇总成
        // `metric_hour`/`metric_day`。`hourly_at` 已占的第 5/15/20 分
        // （`stat_rollup_hour`/`dashboard_refresh`/`chatroom_clean`）
        // 之外，选第 10 分。
        'metric_rollup' => [
            'command'       => 'metric:rollup',
            'command_class' => \app\common\command\MetricRollup::class,
            'description'   => '把指标分钟桶依次预计算成小时/日聚合表（metric_hour/metric_day）',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 10],
        ],
        // ：v10 每分钟的请求桶 flush。把最近已结束的分钟桶写进 `metric_minute`（分钟粒度曲线的数据源）。
        'metric_flush_minute' => [
            'command'       => 'metric:flush-minute',
            'command_class' => \app\common\command\MetricFlushMinute::class,
            'description'   => '把最近已结束的指标分钟桶写入分钟粒度表（metric_minute）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // （HM-2）：采样本节点主机与容器资源，写 Valkey 快照与 gauge 历史指标。`every_cycle`（约 60 秒一轮）。
        // **注意**：本注册表只会在 scheduler 节点执行；web、queue 各节点必须由部署侧另外每分钟执行
        // `php think metric:sample-resources`（命令幂等、只采本节点），见 `docs/contracts/admin-metrics.md`「部署清单」。
        'metric_sample_resources' => [
            'command'       => 'metric:sample-resources',
            'command_class' => \app\common\command\MetricSampleResources::class,
            'description'   => '采样本节点主机与容器资源，写入 Valkey 快照与历史 gauge 指标（MySQL/Valkey 由选主节点采）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // 清理超过保留天数的小时粒度指标聚合（取舍 3/8）。`daily_at`
        // 04:00~05:30 均已被占用，选 05:50（17A 已占 05:40，17E 已占
        // 06:00）。
        'metric_prune' => [
            'command'       => 'metric:prune',
            'command_class' => \app\common\command\MetricPrune::class,
            'description'   => '清理超过保留天数的小时粒度指标聚合（metric_hour）',
            'frequency'     => ['type' => 'daily_at', 'time' => '05:50'],
        ],
        // 阶段 17「监控与安全」计划任务包 17D「异常访问与封禁」：周期性
        // 检测高频访问/敏感路径探测/登录爆破/UA 异常并按取舍 5 处置，见
        // `app\common\service\security\AnomalyDetector` 类文档。取
        // `every_cycle`（同 scheduler 循环节奏 ~60 秒一轮）——检测需要
        // 分钟级新鲜度，`daily_at`/`hourly_at` 都不够及时。
        'anomaly_detect' => [
            'command'       => 'anomaly:detect',
            'command_class' => \app\common\command\AnomalyDetect::class,
            'description'   => '周期性检测异常访问并按配置处置（降速/封禁/忽略）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // 清理超过保留天数的异常检测事件（access_anomaly 全量）与已失效
        // 的 IP 封禁记录（ip_block，仍生效中的不受影响），取舍 8。
        // `04:00`~`05:50`（既有各 daily_at 项）、`06:00`（17E 的
        // `access_log_prune`）均已被占用，选 `06:10` 错开。
        'security_prune' => [
            'command'       => 'security:prune',
            'command_class' => \app\common\command\SecurityPrune::class,
            'description'   => '清理超过保留天数的异常检测事件与已失效的 IP 封禁记录（access_anomaly/ip_block）',
            'frequency'     => ['type' => 'daily_at', 'time' => '06:10'],
        ],
        // ：以 ip_block 表为准重建 Valkey 里的活跃封禁（永久名单在 Valkey
        // 丢失后恢复）。`hourly_at` 已占的第 5/10/15/20/25 分之外，选第 35 分。
        'ip_block_sync' => [
            'command'       => 'security:ip-block-sync',
            'command_class' => \app\common\command\IpBlockSync::class,
            'description'   => '以 ip_block 表为准重建 Valkey 里的活跃 IP 封禁（永久名单在 Valkey 丢失后恢复）',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 35],
        ],
        // 阶段 17「监控与安全」计划任务包 17C「告警规则与事件」，取舍 4：
        // 告警要及时，用 `every_cycle`（60 秒一次）而不是 daily_at/
        // hourly_at 的固定时刻——抑制与去重（冷却期）在
        // `AlertEvaluateService` 内部按 `alert_rule.last_*_notified_at`
        // 落实，不依赖调度频率本身去防重复通知。
        'alert_evaluate' => [
            'command'       => 'alert:evaluate',
            'command_class' => \app\common\command\AlertEvaluate::class,
            'description'   => '评估全部已启用的 metric 告警规则（持续、静默、恢复照 v10）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // ：运营数据异常（analytics）告警规则每小时评估一次（v10 `MonitorCron` 的 `anomaly` 阶段）。数据源 `stat_hour_dim`
        // 由第 05 分的 `stat_rollup_hour` 写入，检测目标是两小时前那一小时；`hourly_at` 第 45 分未被占用。
        'alert_evaluate_analytics' => [
            'command'       => 'alert:evaluate-analytics',
            'command_class' => \app\common\command\AlertEvaluateAnalytics::class,
            'description'   => '评估全部已启用的运营数据异常（analytics）告警规则',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 45],
        ],
        // ：外部心跳（v10 `MonitorCron` 的 `ping` 阶段），每分钟向 `monitor.heartbeat_url` 发一次 GET，未配置时不发请求。
        'monitor_heartbeat_ping' => [
            'command'       => 'monitor:heartbeat-ping',
            'command_class' => \app\common\command\MonitorHeartbeatPing::class,
            'description'   => '向 monitor.heartbeat_url 发一次外部心跳（整机故障时由外部服务报警），未配置时跳过',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // 清理超过保留天数的告警事件（取舍 8）。`daily_at` 04:00~06:00
        // 均已被占用（17A 05:40、17E 06:00、17B 05:50 等），选 06:20
        // （17D 的 `access_anomaly`/`ip_block` 相关清理占 06:10）。
        'alert_prune' => [
            'command'       => 'alert:prune',
            'command_class' => \app\common\command\AlertPrune::class,
            'description'   => '清理超过保留天数的告警事件（alert_event）',
            'frequency'     => ['type' => 'daily_at', 'time' => '06:20'],
        ],
        // 阶段 18M「资源站健康检测」：按配置间隔筛出到期未检测的资源站，
        // 投递 collect.health_check 队列任务（命令本身不发起出站请求，
        // 见 CollectHealthCheck 类文档）。`hourly_at` 已占的第
        // 5/10/15/20 分（stat_rollup_hour/metric_rollup/
        // dashboard_refresh/chatroom_clean）之外，选第 25 分。
        'collect_health_check' => [
            'command'       => 'collect:health-check',
            'command_class' => \app\common\command\CollectHealthCheck::class,
            'description'   => '按配置间隔筛出到期未检测的资源站，投递健康检测队列任务',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 25],
        ],
        // 阶段 18N-A「资源站中心对齐 v10」：对云端目录 ∪ 自定义站点
        // （ext_provider）里到期未检测的 URL 投递健康检测队列任务，间隔
        // 复用同一个 health_check_interval_hours 配置，命令本身同样不
        // 发起出站请求（见 ResourceHubHealthCheck 类文档）。`hourly_at`
        // 已占的第 5/10/15/20/25 分之外，本项取第 35 分。
        'resource_hub_health_check' => [
            'command'       => 'resource-hub:health-check',
            'command_class' => \app\common\command\ResourceHubHealthCheck::class,
            'description'   => '按配置间隔筛出到期未检测的云端目录/自定义资源站，投递健康检测队列任务',
            'frequency'     => ['type' => 'hourly_at', 'minute' => 35],
        ],
        // 阶段 19「自定义定时任务」：扫描 custom_schedule_task 里到期
        // （status=1 且 next_run_at<=now()）的站长自定义任务，认领后投递
        // custom_schedule.run 队列任务，见
        // app\common\command\CustomScheduleDispatchDue 类文档。取
        // every_cycle（60 秒一轮）——站长自建任务的调度粒度可以精确到
        // interval_sec=60 秒或某个具体星期+小时，分发器必须与之匹配的
        // 频率扫描，daily_at/hourly_at 都不够。
        'custom_schedule_dispatch' => [
            'command'       => 'custom-schedule:dispatch-due',
            'command_class' => \app\common\command\CustomScheduleDispatchDue::class,
            'description'   => '投递到期的站长自定义定时任务',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // ：AI 短视频插件（aivideo）的任务推进，替代 v10 addons/mpt 的任务台轮询、app_init 兜底（本地锁文件）与 cron URL。
        // 插件未启用时命令直接退出 0；整轮推进由 Valkey 锁保证多节点只有一个在跑，见 AivideoTaskService::advance()。
        'aivideo_advance' => [
            'command'       => 'aivideo:advance',
            'command_class' => \app\common\command\AivideoAdvance::class,
            'description'   => '推进 AI 短视频生成任务（查询进度、超时判失败、完成后下载成片）',
            'frequency'     => ['type' => 'every_cycle', 'interval_seconds' => 60],
        ],
        // kanju 追剧日历：每日 03:40 重建本周快照（自动∪钉−排除）；可后台启停。
        'kanju_watch_calendar_build' => [
            'command'       => 'kanju:watch-calendar-build',
            'command_class' => \app\common\command\KanjuWatchCalendarBuild::class,
            'description'   => '构建 kanju 追剧日历本周快照（自动∪钉−排除）',
            'frequency'     => ['type' => 'daily_at', 'time' => '03:40'],
            'toggleable'    => true,
        ],
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $key): bool
    {
        return array_key_exists($key, self::ENTRIES);
    }

    /**
     * 登记时是否显式声明可停用。未登记的 key 与没写 `toggleable` 的条目都是 false。
     */
    public static function isToggleable(string $key): bool
    {
        return (self::ENTRIES[$key]['toggleable'] ?? false) === true;
    }

    /**
     * @return array{key: string, command: string, command_class: class-string, description: string, frequency: array<string, int|string>, toggleable: bool}
     */
    public static function get(string $key): array
    {
        if (!self::isKnown($key)) {
            throw new InvalidArgumentException("未登记的定时任务 key：{$key}");
        }

        $entry = ['key' => $key, ...self::ENTRIES[$key], 'toggleable' => self::isToggleable($key)];
        if ($key === 'user_access_log_prune') {
            $entry['description'] = Lang::get($entry['description']);
        }

        return $entry;
    }

    /**
     * @return array<int, array{key: string, command: string, command_class: class-string, description: string, frequency: array<string, int|string>, toggleable: bool}>
     */
    public static function all(): array
    {
        $result = [];
        foreach (self::ENTRIES as $key => $entry) {
            $result[] = self::get($key);
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::ENTRIES);
    }
}
