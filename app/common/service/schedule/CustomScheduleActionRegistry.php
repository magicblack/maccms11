<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use app\common\service\schedule\action\AiAnnotateAction;
use app\common\service\schedule\action\AnalyticsRollupAction;
use app\common\service\schedule\action\CachePurgeAction;
use app\common\service\schedule\action\CjRunAction;
use app\common\service\schedule\action\CollectRunAction;
use app\common\service\schedule\action\ContentCheckAction;
use app\common\service\schedule\action\ContentQualityRebuildAction;
use app\common\service\schedule\action\ExtSyncRunAction;
use app\common\service\schedule\action\NotifyVipExpiringAction;
use app\common\service\schedule\action\PageCachePrewarmAction;
use app\common\service\schedule\action\PushBroadcastDispatchAction;
use app\common\service\schedule\action\SeoPushBatchAction;
use app\common\service\schedule\action\UserAccessPurgeAction;
use app\common\service\schedule\action\UserProfileCalcAction;
use app\common\service\schedule\action\VodPublishDueAction;
use InvalidArgumentException;

/**
 * 自定义定时任务动作类型显式注册表（阶段 19「自定义定时任务」设计文档
 * 第 5 节，写法照抄 `ScheduleRegistry`/`app\common\service\queue\
 * QueueRegistry`：显式静态清单，不扫描类目录、不由配置值拼类名，未登记
 * 的 `action_type` 一律拒绝）。
 *
 * **登记的 11 项 = 验收方决定第 1 条核实的 v10 `application/admin/
 * view_new/timming/info.html` 后台下拉框全部 11 种可配置任务类型**
 * （`collect`/`make`/`cj`/`cache`/`urlsend`/`extsync`/`vodpublish`/
 * `analytics`/`notify`/`pushbroadcast`/`user_access_purge`），逐一映射到
 * v11 已有动作或本包补齐的最小实现，见交付报告"v10 任务类型映射表"。
 * v10 `Timming.php` 里另外三个 `protected` 方法（`annotate`/
 * `content_quality`/`user_profile`）**不在后台下拉框里**（同一份 v10
 * 源码逐一核实过 `info.html`），站长无法通过后台界面把定时任务配置成
 * 这三种，不属于"可被配置触发的附加方法"，不登记。
 *
 * | action_type | 对应 v10 file | 处理类 |
 * |---|---|---|
 * | `collect_run` | `collect` | {@see CollectRunAction} |
 * | `page_cache_prewarm` | `make` | {@see PageCachePrewarmAction}（阶段
 *   19K 接入，18U 已合并，逐项参数映射见该类文档） |
 * | `cj_run` | `cj` | {@see CjRunAction} |
 * | `cache_purge` | `cache` | {@see CachePurgeAction} |
 * | `seo_push_batch` | `urlsend` | {@see SeoPushBatchAction} |
 * | `ext_sync_run` | `extsync` | {@see ExtSyncRunAction} |
 * | `vod_publish_due` | `vodpublish` | {@see VodPublishDueAction} |
 * | `analytics_rollup` | `analytics` | {@see AnalyticsRollupAction} |
 * | `notify_vip_expiring` | `notify` | {@see NotifyVipExpiringAction}
 *   （v11 缺口，本包补齐最小实现） |
 * | `push_broadcast_dispatch` | `pushbroadcast` | {@see
 *   PushBroadcastDispatchAction} |
 * | `user_access_purge` | `user_access_purge` | {@see
 *   UserAccessPurgeAction}（v11 缺口，本包补齐最小实现） |
 *
 * **增量登记**：`user_profile_calc`（v10 `user_profile`）、`content_quality_rebuild`（v10 `content_quality`）与 `ai_annotate`（v10 `annotate`）
 * 不在后台下拉框里，只有手工编辑 `timming.php` 的站点才会配置，按「增量可选、默认等于 v10」登记，见各自处理类文档。
 *
 * **增量登记**：`content_check`（v10 内置任务 `content_check`，资源检测每日探测），见 {@see ContentCheckAction}。
 *
 * 新增一种类型只需要新增一个处理类 + 在 `ENTRIES` 加一行 + 补该类型的
 * 校验/执行单测，不需要改分发器、并发保护、CRUD 基础设施（设计文档第 5
 * 节「后续追加」）。
 */
final class CustomScheduleActionRegistry
{
    /**
     * @var array<string, array{handler: class-string, description: string}>
     */
    private const ENTRIES = [
        'collect_run' => [
            'handler'     => CollectRunAction::class,
            'description' => '按参数触发一次指定资源站的采集（等价于后台手动点「采集」），出站请求经 CollectRunService→CollectSourceClient 既有的 SafeHttpClient 路径',
        ],
        'page_cache_prewarm' => [
            'handler'     => PageCachePrewarmAction::class,
            'description' => '页面缓存预热（对应 v10 make），复用 StaticWarmTaskService::registerTask()，与后台「预热」按钮同一条服务方法',
        ],
        'cj_run' => [
            'handler'     => CjRunAction::class,
            'description' => '自定义规则采集节点的「取链接」/「取内容」阶段批量触发（「发布」阶段需人工圈选，不纳入自动调度）',
        ],
        'cache_purge' => [
            'handler'     => CachePurgeAction::class,
            'description' => '清除缓存：mode=full 与后台「清除缓存」相同（对应 v10 cache，复用 CacheClearService::clearAll()），mode=all 只清页面缓存，mode=tags 按标签清页面缓存；纯 Valkey/搜索缓存表清理，不落盘',
        ],
        'seo_push_batch' => [
            'handler'     => SeoPushBatchAction::class,
            'description' => '按模块批量登记 SEO 推送任务（百度/Bing 等），复用 SeoPushService::registerBatch()，出站经既有 seo.push 队列 + SafeHttpClient',
        ],
        'ext_sync_run' => [
            'handler'     => ExtSyncRunAction::class,
            'description' => '立即投递一次指定的外部数据源同步任务（ext_sync_job），复用既有 ext.sync 队列，不新增出站路径',
        ],
        'vod_publish_due' => [
            'handler'     => VodPublishDueAction::class,
            'description' => '发布到期的定时/草稿影片，复用 VodPublishService::publishDue()',
        ],
        'analytics_rollup' => [
            'handler'     => AnalyticsRollupAction::class,
            'description' => '计算指定小时/日粒度的埋点聚合，复用 StatRollupService，可用于补算历史 bucket',
        ],
        'notify_vip_expiring' => [
            'handler'     => NotifyVipExpiringAction::class,
            'description' => '给即将到期的付费会员发送站内到期提醒（v11 新增最小实现，复用 NotifyService::send()）',
        ],
        'push_broadcast_dispatch' => [
            'handler'     => PushBroadcastDispatchAction::class,
            'description' => '投递待推送的 Web Push 批次，复用既有 push:dispatch-due 命令逻辑',
        ],
        'user_access_purge' => [
            'handler'     => UserAccessPurgeAction::class,
            'description' => '清理/匿名化超过保留期的用户访问风控日志（user_access_log，v11 新增最小实现）',
        ],
        'user_profile_calc' => [
            'handler'     => UserProfileCalcAction::class,
            'description' => '重算会员画像（对应 v10 user_profile，不在后台下拉框里），复用 UserProfileCalcService::run()，param 不接受任何键',
        ],
        'content_quality_rebuild' => [
            'handler'     => ContentQualityRebuildAction::class,
            'description' => '重算内容质量分（对应 v10 content_quality，不在后台下拉框里），复用 quality:rebuild 命令入队，不新写打分逻辑',
        ],
        'ai_annotate' => [
            'handler'     => AiAnnotateAction::class,
            'description' => '为尚无该类型建议的内容批量入队 AI 建议（对应 v10 annotate，不在后台下拉框里），复用 AiSuggestionService::enqueue()；AI 未启用时跳过而非失败',
        ],
        'content_check' => [
            'handler'     => ContentCheckAction::class,
            'description' => '资源检测每日探测（对应 v10 内置任务 content_check，建议每 300 秒一次）：续跑当天的播放地址/封面检测，连续 2 天失败的视频/漫画按 auto_disable 自动停用；出站经 SafeHttpClient 同一套 SSRF 判定',
        ],
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $actionType): bool
    {
        return array_key_exists($actionType, self::ENTRIES);
    }

    /**
     * @return array{action_type: string, handler: class-string, description: string}
     */
    public static function get(string $actionType): array
    {
        if (!self::isKnown($actionType)) {
            throw new InvalidArgumentException("未登记的自定义定时任务动作类型：{$actionType}");
        }

        return ['action_type' => $actionType, ...self::ENTRIES[$actionType]];
    }

    /**
     * @return array<int, array{action_type: string, handler: class-string, description: string}>
     */
    public static function all(): array
    {
        $result = [];
        foreach (self::ENTRIES as $actionType => $entry) {
            $result[] = ['action_type' => $actionType, ...$entry];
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
