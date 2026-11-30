<?php

declare(strict_types=1);

namespace migration;

use app\common\plugin\PluginManager;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\service\plugin\adminloginbg\AdminLoginBgImageService;
use app\common\service\security\IpBlockService;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplatePackageService;
use app\common\service\TemplateListService;
use app\common\service\themedesign\ThemeDesignArtifactBuilder;
use app\common\util\CacheKey;
use migration\step\ActorI18nStep;
use migration\step\ActorStep;
use migration\step\AddonSignatureConfigStep;
use migration\step\AdminAuditStep;
use migration\step\AdminStep;
use migration\step\AiSearchConfigStep;
use migration\step\AiSeoConfigStep;
use migration\step\AnalyticsContentDayStep;
use migration\step\AnalyticsDayDimStep;
use migration\step\AnalyticsDayOverviewStep;
use migration\step\AnalyticsEventStep;
use migration\step\AnalyticsHourDimStep;
use migration\step\AnalyticsPageviewStep;
use migration\step\AnalyticsRetentionCohortStep;
use migration\step\AnalyticsSessionStep;
use migration\step\AnalyticsTrackRegionConfigStep;
use migration\step\ArtI18nStep;
use migration\step\ArtStep;
use migration\step\CardStep;
use migration\step\CashStep;
use migration\step\ChatMessageStep;
use migration\step\CjContentStep;
use migration\step\CjHistoryStep;
use migration\step\CjNodeStep;
use migration\step\CollectRuleConfigStep;
use migration\step\CollectStep;
use migration\step\CommentStep;
use migration\step\ContentAiAnnotationStep;
use migration\step\ContentI18nStep;
use migration\step\CouponStep;
use migration\step\CouponUserStep;
use migration\step\CustomResourceSiteStep;
use migration\step\CustomScheduleTaskStep;
use migration\step\DanmakuStep;
use migration\step\DownloaderStep;
use migration\step\DynamicStep;
use migration\step\GbookStep;
use migration\step\ImageErrMarkerStep;
use migration\step\IntegrationConfigStep;
use migration\step\IpBlockStep;
use migration\step\LegacyAddonsStep;
use migration\step\LegacyConfigStep;
use migration\step\LegacyTablesStep;
use migration\step\LinkStep;
use migration\step\ListCoverToTypeCoverStep;
use migration\step\LiveCategoryStep;
use migration\step\LiveStep;
use migration\step\MainlandIpLimitConfigStep;
use migration\step\MallGoodsStep;
use migration\step\MallOrderStep;
use migration\step\MangaStep;
use migration\step\MonitorAbnormalAccessStep;
use migration\step\MonitorAlertStep;
use migration\step\MonitorMetricStep;
use migration\step\MsgStep;
use migration\step\NotifyReadStep;
use migration\step\NotifyStep;
use migration\step\OperationsConfigStep;
use migration\step\OrderStep;
use migration\step\PayConfigStep;
use migration\step\PlayerStep;
use migration\step\PlayServerStep;
use migration\step\PlogStep;
use migration\step\PluginAdminLoginBgStep;
use migration\step\PluginAicontentStep;
use migration\step\PluginMptStep;
use migration\step\PluginSocialWsStep;
use migration\step\PushQueueStep;
use migration\step\PushSubscriptionStep;
use migration\step\RoleStep;
use migration\step\SearchQueryLogStep;
use migration\step\SeckillStep;
use migration\step\SeckillUserStep;
use migration\step\SeoAiResultStep;
use migration\step\ShareLogStep;
use migration\step\SignLogStep;
use migration\step\SignMilestoneLogStep;
use migration\step\SignMilestoneStep;
use migration\step\SiteConfigStep;
use migration\step\SiteDomainStep;
use migration\step\TaskLogStep;
use migration\step\TaskStep;
use migration\step\TemplateMarketConfigStep;
use migration\step\ThemeDesignStep;
use migration\step\ThemeDisplayConfigStep;
use migration\step\TopicI18nStep;
use migration\step\TopicStep;
use migration\step\TypeStep;
use migration\step\UlogStep;
use migration\step\UlogUnlockStep;
use migration\step\UploadConfigStep;
use migration\step\UploadFilesStep;
use migration\step\UrlRuleConfigStep;
use migration\step\UserAccessConfigStep;
use migration\step\UserAccessLogStep;
use migration\step\UserConfigStep;
use migration\step\UserFollowStep;
use migration\step\UserGroupStep;
use migration\step\UserOauthStep;
use migration\step\UserPmStep;
use migration\step\UserStep;
use migration\step\V10TemplateStep;
use migration\step\VisitStep;
use migration\step\VodAuditRuleStep;
use migration\step\VodI18nStep;
use migration\step\VodPlayFailStep;
use migration\step\VodStep;
use migration\step\WebsiteI18nStep;
use migration\step\WebsiteStep;
use think\App;
use think\facade\Config;

/**
 * 本批迁移步骤的注册表，供 `v10:precheck`/`v10:migrate` 两个命令共用
 * （命令类只做参数解析→调用→输出，步骤清单不重复写两遍）。
 *
 * 阶段 2E2「v10 影片迁移」计划做法：`vod`/`vod_i18n`/`vod_play_fail` 追加在
 * `user_group` 之后——2E1（`feat/stage2e1-migrate-dict`，播放器/服务器/
 * 下载器/审核规则字典步骤）在另一分支并行开工，会往这个列表末尾追加自己的
 * 步骤；`vod` 需要排在字典步骤之后（flag 未知检查要读目标 `player`/
 * `downloader` 表），顺序由合并的一方在变基时调整，本包只负责把自己的三个
 * 步骤接进来、不重排已有条目。
 *
 * **顺序约束**：读目标表判孤儿、取父行的步骤必须排在写那张表的步骤之后，否则空库跑一次时依赖的行还不存在，
 * 整批被当成孤儿跳过（只报 warn、退出码不变，站长察觉不到）。约束清单写死在 `tests/Feature/Migration/UlogStepOrderIssue684Test.php`，
 * 新增这类步骤时一并补进去。
 */
final class StepRegistry
{
    /**
     * 2E2 也会在这里追加步骤：按逻辑顺序追加自己的条目，不重排已有条目
     * （阶段 2E 计划，减少两个并行任务包合并时的冲突）。
     *
     * @param string|null $v10RootOverride 命令行 `--v10-root` 参数，优先于
     *        `config/migration.php` 的 `v10_site_root`（阶段 2E1 计划「做法」第 1 条）；
     *        只有 `player`/`play_server`/`downloader` 三个步骤需要它。
     *
     * @return array<int, Step>
     */
    public static function all(App $app, ?string $v10RootOverride = null): array
    {
        $v10Root = ($v10RootOverride !== null && $v10RootOverride !== '')
            ? $v10RootOverride
            : (string) Config::get('migration.v10_site_root', '');

        return [
            new LegacyConfigStep($v10Root, $app->make(CacheKey::class), $app->make(\app\common\service\ConfigService::class)),
            // ：v10 view/path/rewrite → url_rule 现行模板与 legacy.rewrite_routes（旧 URL 保持不变）。
            new UrlRuleConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：支付网关凭据（配置补迁四），同读 v10 maccms.php。
            new PayConfigStep($v10Root, $app->make(ConfigService::class), $app->make(\app\common\service\trade\PayChannelCatalog::class)),
            // ：邮件、短信、公众号、第三方登录、推送、AI、内容语言（配置补迁三），同读 v10 maccms.php。
            new IntegrationConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：采集、上传、播放器、供应接收、Meili、推送、监控、同义词（配置补迁五），与站群。
            new OperationsConfigStep($v10Root, $app->make(ConfigService::class)),
            new SiteDomainStep($v10Root, $app->make(\app\common\service\SiteImportExportService::class), $app->make(\app\common\service\TemplateListService::class)),
            // ：会员、邀请分佣、留言、评论（配置补迁二），同读 v10 maccms.php。
            new UserConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：站点、模板目录、内容列表、搜索、安全、页面缓存、语言、扩展字典、验证码、快捷菜单（配置补迁一）；
            // 必须排在 integration_config 之后（app.lang 只在 v10 未开内容多语言时写 lang.default）。
            new SiteConfigStep($v10Root, $app->make(ConfigService::class), $app->make(\app\common\service\OptionsService::class), $app->make(\app\common\service\TemplateListService::class), $app->make(\app\common\service\DomainService::class)),
            new TypeStep($app->make(CacheKey::class)),
            new ContentI18nStep('type', $app->make(CacheKey::class)),
            new AdminStep(),
            new UserGroupStep(),
            // 阶段 7E「v10 会员迁移」：user 需要排在 user_group 之后——
            // group_id 逗号串拆入 user_group_map 时要按目标 user_group 表
            // 现有 id 判定有效性（顺序不影响 user_group 本身行为，只是不
            // 重排已有条目）。
            new UserStep(),
            new UserOauthStep(),
            //  第 1 批：积分流水与推广来访，按源 id 原样迁（会员不存在的行照迁，同 v10 后台列表）。
            new PlogStep(),
            new VisitStep(),
            //  第 2 批：交易表，排在 user/user_group 之后；被引用的先迁（coupon→coupon_user、seckill→seckill_user、mall_goods→mall_order）。
            // coupon 读目标库 pay.scale（legacy_config 已排在最前）。
            new CouponStep($app->make(ConfigService::class)),
            new CouponUserStep(),
            new SeckillStep(),
            new SeckillUserStep(),
            new MallGoodsStep(),
            new MallOrderStep($app->make(\app\common\service\trade\CardSecretCipher::class)),
            new OrderStep(),
            new CardStep($app->make(\app\common\service\trade\CardSecretCipher::class)),
            new CashStep(),
            //  第 3a 批：内容互动表，只引用 user 与内容表（均已排在前面），会员或内容不存在的行照迁（同 v10 后台列表）。
            new CommentStep(),
            new GbookStep(),
            new ShareLogStep(),
            new DanmakuStep(),
            // ：聊天室、验证码、推送订阅与推送批次（第 3a 批当时判定不迁，作者 2026-10-08 改为迁移）。
            new ChatMessageStep(),
            new MsgStep($v10Root),
            new PushSubscriptionStep(),
            new PushQueueStep(),
            //  第 3b 批：社交关系与消息；notify 先于 notify_read（已读行按源库广播判定）。
            new UserFollowStep(),
            new UserPmStep(),
            new NotifyStep(),
            new NotifyReadStep(),
            //  第 4 批：任务签到。task 保留 task_id，必须排在后面的 ContentI18nStep('task') 之前；task→task_log、sign_milestone→sign_milestone_log。
            new TaskStep(),
            new TaskLogStep(),
            new SignLogStep(),
            new SignMilestoneStep(),
            new SignMilestoneLogStep(),
            //  第 3c 批 / 第 5 批 A：dynamic 排在 comment、danmaku、user_follow 之后（按源表回填 extra.source_id）；
            // legacy_tables 只报告不迁的表。
            new DynamicStep(),
            new UserAccessLogStep(),
            new SearchQueryLogStep(),
            // ：异常访问 IP×分钟聚合，逐列照搬（不再列入 legacy_tables 的不迁清单）。
            new MonitorAbnormalAccessStep(),
            // ：审计日志排在 site_config（加密开关、追加打码片段）与 admin 之后。
            new AdminAuditStep($v10Root, $app->make(\app\common\service\audit\AdminAuditRecorder::class)),
            new LegacyTablesStep(),
            new LegacyAddonsStep($v10Root),
            // ：站长改过的 v10 default 模板（只读，与内置出厂清单比对）。
            new V10TemplateStep($v10Root),
            new PlayerStep($v10Root, $app->make(CacheKey::class)),
            new PlayServerStep($v10Root, $app->make(CacheKey::class)),
            new DownloaderStep($v10Root, $app->make(CacheKey::class)),
            new VodAuditRuleStep($app->make(CacheKey::class)),
            // 2E2：vod 需要排在字典步骤（player/downloader）之后——flag 未知
            // 检查要读目标 player/downloader 表（即便为空也不报错，见
            // VodStep 类文档），排在后面能让一次全量 `v10:migrate` 跑下来时
            // 目标表已有字典数据可比对。
            new VodStep($app->make(CacheKey::class)),
            new VodI18nStep($app->make(CacheKey::class)),
            new VodPlayFailStep(),
            // 阶段 3D：art 需要排在字典/vod 之后（顺序不影响 art 本身的行为，
            // 只是不重排已有条目，见计划做法第 1 条）；art_i18n 需要目标 art
            // 表已存在才能判断孤儿 art_id；manga 与 art 相互独立，排在最后。
            new ArtStep($app->make(CacheKey::class)),
            new ArtI18nStep($app->make(CacheKey::class)),
            new MangaStep($app->make(CacheKey::class)),
            new ContentI18nStep('manga', $app->make(CacheKey::class)),
            // 阶段 4E：actor 排在最前——role（actor_id 回填）、topic/website
            // （tag/class 共用同一套 content_tag/content_class 表，顺序不影响
            // 各自行为）都不依赖 actor 的写入顺序，但 role 需要目标 actor 表
            // 已存在才能做姓名匹配，所以 actor 必须排在 role 之前；actor_i18n
            // 需要目标 actor 表已存在才能判断孤儿 content_id，排在 actor 之后。
            // topic/topic_i18n、website/website_i18n 同理（各自的 i18n 步骤
            // 排在主表步骤之后）。live_category 需要排在 live 之前（live.cate_id
            // 直接照写源库原值，不做存在性校验，但先迁分类语义上更自然）。
            // 顺序不影响各步骤本身行为，只是不重排已有 20 个条目（计划做法
            // 「步骤与 ledger」段）。
            new ActorStep($app->make(CacheKey::class)),
            new ActorI18nStep($app->make(CacheKey::class)),
            new RoleStep($app->make(CacheKey::class)),
            new TopicStep($app->make(CacheKey::class)),
            new TopicI18nStep($app->make(CacheKey::class)),
            new WebsiteStep($app->make(CacheKey::class)),
            new WebsiteI18nStep($app->make(CacheKey::class)),
            new LinkStep($app->make(CacheKey::class)),
            new ContentI18nStep('link', $app->make(CacheKey::class)),
            new LiveCategoryStep($app->make(CacheKey::class)),
            new LiveStep($app->make(CacheKey::class)),
            new ContentI18nStep('live', $app->make(CacheKey::class)),
            new ContentI18nStep('task', $app->make(CacheKey::class)),
            // ：mac_ulog 的浏览/收藏/想看/播放/下载记录 → user_record。孤儿判定要读目标 user 与 vod/art/topic/actor/role/
            // website/manga，必须排在这些步骤之后（原来排在 user_oauth 之后，空库跑一次时每一行都被当成孤儿跳过）。
            new UlogStep(),
            // ：v10 封面 #err 失败标记 → image_sync_failure。读目标 vod/art/topic/actor/role/website/manga 当前的 pic，必须排在这些步骤之后。
            new ImageErrMarkerStep(),
            // ：mac_ulog 的购买记录 → content_unlock。孤儿判定要读目标 user/vod/art/manga，
            // 必须排在这四个步骤之后。
            new UlogUnlockStep(),
            // ：v10 运营统计 8 张表 → stat_*。v10 聚合结果即权威，迁入后不重算；排在会员、订单与全部内容步骤之后。
            new AnalyticsSessionStep(),
            new AnalyticsPageviewStep(),
            new AnalyticsEventStep(),
            new AnalyticsDayOverviewStep(),
            new AnalyticsDayDimStep(),
            new AnalyticsHourDimStep(),
            new AnalyticsContentDayStep(),
            new AnalyticsRetentionCohortStep(),
            //  第 5 批 B：资源站与自定义采集，保留 id；必须排在 custom_schedule_task 之前（它按目标库 collect/cj_node 解析 v10 定时任务参数）。
            // ：v10 自定义资源站（application/extra/resource_sites_custom.php）先写入 ext_provider，
            // CollectStep 的孤儿绑定 warn 与资源站中心的使用都依赖它。
            new CustomResourceSiteStep($v10Root),
            new CollectStep($v10Root, $app->make(ConfigService::class)),
            new CjNodeStep(),
            new CjContentStep(),
            new CjHistoryStep(),
            new CustomScheduleTaskStep($v10Root),
            new ThemeDisplayConfigStep($v10Root, $app->make(CacheKey::class), $app->make(\app\common\service\ThemeDisplayAnnexRefService::class)),
            // TASK-cover-F3：list_cover → type.extend.cover；须在 type + theme_display 之后。
            new ListCoverToTypeCoverStep($app->make(CacheKey::class)),
            // ：v10 collect.<vod|art|manga>.inrule/uprule → provide.ingest_*。
            new CollectRuleConfigStep($v10Root, $app->make(CacheKey::class)),
            // ：v10 maccms.php monitor 段的六个访问风控日志键 → v11 monitor scope。
            new UserAccessConfigStep($v10Root, $app->make(ConfigService::class), $app->make(SafeHttpClient::class)),
            // ：v10 本地 upload/ 目录 → 默认磁盘（对象键 = 原相对路径）+ 附件台账。文件步骤，与数据库行互不依赖。
            new UploadFilesStep($v10Root),
            // ：v10 maccms.php 的 ai_search 组 → v11 ai_search scope。
            new AiSearchConfigStep($v10Root, $app->make(ConfigService::class), $app->make(SafeHttpClient::class)),
            // ：v10 maccms.php site.mainland_ip_limit → v11 site.mainland_ip_limit。
            new MainlandIpLimitConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：v10 maccms.php analytics.track_region → v11 analytics.track_region。
            new AnalyticsTrackRegionConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：v10 upload.mode/remoteurl/img_key/img_api → v11 upload scope；非 local/remote 驱动只写报告。
            new UploadConfigStep($v10Root, $app->make(ConfigService::class), $app->make(\app\common\service\upload\driver\UploadDriverRegistry::class)),
            // ：v10 maccms.php template_cloud 段 → v11 template_market scope。
            new TemplateMarketConfigStep($v10Root, $app->make(ConfigService::class)),
            new AddonSignatureConfigStep($v10Root, $app->make(ConfigService::class)),
            // ：v10 application/data/theme_design/ → 对象存储 templates/<dir>/ 设计器草稿/已发布/历史，已发布的重新生成产物；
            // ：v10 Page Builder 主题按 v11 流水线重建并启用（必须排在 site_config 之后，覆盖它保留的 template.active）。
            new ThemeDesignStep($v10Root, $app->make(TemplateListService::class), $app->make(TemplatePackageService::class), $app->make(ThemeDesignArtifactBuilder::class), $app->make(DynamicTemplatePackRegistry::class), $app->make(\app\common\service\themedesign\ThemeDesignService::class), $app->make(ConfigService::class)),
            // ：v10 黑名单 black_ip_list → ip_block（永久、manual）。独立于其它步骤，排在最后。
            new IpBlockStep($v10Root, $app->make(IpBlockService::class)),
            //  第 5 批 C：AI SEO 开关配置与生成结果；结果依赖 vod/art/manga 保留的源主键（均排在前面）。
            new AiSeoConfigStep($v10Root, $app->make(ConfigService::class)),
            new SeoAiResultStep($app->make(ConfigService::class)),
            // ：v10 监控时序（分钟、小时）→ metric_minute/metric_hour。与其它步骤互不依赖。
            new MonitorMetricStep(),
            // ：v10 告警规则与事件 → alert_rule/alert_event（源表存在时以 v10 为准替换 v11 出厂推荐规则）。与其它步骤互不依赖。
            new MonitorAlertStep(),
            // ：v10 AI 内容标注 → ai_suggestion。original_value 读目标 vod/art 与标签的当前值，排在内容步骤之后。
            new ContentAiAnnotationStep(),
            // ：v10 自带插件。排在 upload_files（背景图对象）、integration_config（ai_content 凭据）、vod/art（AI 建议引用内容 id）之后。
            new PluginAdminLoginBgStep($v10Root, $app->make(PluginManager::class), $app->make(ConfigService::class), $app->make(AdminLoginBgImageService::class)),
            new PluginAicontentStep($v10Root, $app->make(PluginManager::class), $app->make(ConfigService::class)),
            new PluginSocialWsStep($v10Root, $app->make(PluginManager::class)),
            // ：v10 addons/mpt（AI 短视频）→ v11 插件 aivideo，v11 mpt（会员付费点播）不动。
            new PluginMptStep($v10Root, $app->make(PluginManager::class), $app->make(ConfigService::class)),
        ];
    }
}
