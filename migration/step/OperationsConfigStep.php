<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRuleLetters;
use app\common\service\ConfigService;
use app\common\service\TypeMatchService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Config;

/**
 * v10 采集、上传缩略图与水印、播放器、旧供应与接收接口、Meili、百度推送、监控、分类同义词配置 → v11 对应 scope。
 *
 * 数据源：`application/extra/maccms.php` 的 collect、upload、api、interface、meilisearch、urlsend、monitor 七组；
 * `static/js/playerconfig.js` 的 `MacPlayerConfig`（v10 播放器参数的唯一数据源，`maccms.php` 的 `play` 段从未被读取，
 * `admin/controller/System.php:1093-1135`）；`application/extra/type_synonyms.php`。
 *
 * 逐键映射、换算与钳制规则、v10 依据（`文件:行`）见  第一、二节；
 * {@see self::KEY_MAP} 是映射表本身（v10 键 => v11 `scope.键`，一个 v10 键写多个 v11 键时列主键）。要点：
 *
 * - 采集：数值与开关按类型写 `collect.<键>_<类型>`；`filter` 逗号拆分；actor/role/website 的 `status` 同时写
 *   `provide.ingest_status_<类型>`（v10 采集与接收共用）；actor/role/website/comment 的 `inrule/uprule` 拆成字母写
 *   `provide.ingest_*`（复用 {@see CollectRuleConfigStep::splitRules()}）；各类型 `pic` 写各自的 `collect.sync_pic_<类型>`；
 *   `vod.urlrole` 写全站 `collect.urlrole`；
 *   actor/role/website 的随机计数、评分、伪原创与词表写 `collect.<键>_<类型>`。
 * - 播放器：`prestrain/buffer` 的协议相对地址补成 `https://`（v11 `url` 类型不接受 `//`）。
 * - 供应接口：`cachetime`（秒）原样写旧入口的 `legacy.cachetime_<类型>`（6 类，）；vod/art/manga 另向上取整为分钟写原生供应的
 *   `provide.cache_minutes_<类型>`，超过 1440 钳制。`imgurl` 写 `legacy.imgurl_<类型>`（去首尾空白，格式不合法时跳过并报 warn）。
 * - 上传：`protocol` 写 `upload.protocol`（小写，空取 http；不是 http/https 时跳过并报 warn，）。
 * - Meili：`host` 拆成协议、主机与端口（无端口时取协议默认端口，同 v10 curl）；`ssl_verify`/`sync_on_save` 只有 '0' 为关；`index_uid` 不是出厂值时作为 `index_prefix`（加 `_`），保留多站共用集群时的隔离。
 * - 监控：`access_cc_threshold`（单 IP 每分钟请求数）写 `security.anomaly_high_freq_threshold_count`，窗口写 1 分钟；
 *   `ban_whitelist` 与 v11 出厂白名单合并写 `security.anomaly_ip_whitelist`。
 *   ：`access_track_enabled` 只有 '1' 为开；`access_err4_threshold`、`access_track_max_ip`、`retain_access_days` 照 v10
 *   读取时的钳制（`max(5,…)`、50..2000、1..365，`AbnormalAccessDetector.php:213-244`、`MonitorBucket.php:543-549`）写
 *   `security.anomaly_err4_threshold_count`/`anomaly_track_max_ip`/`anomaly_retain_days`（v11 范围上限 100000 同 v10 保存时）。
 *   ：`webhook_allow_private` 只有 '1' 为开（v10 `Monitor.php:237-241`、`PushHttp.php:172`），排在 `webhook_url` 前面写入，
 *   这样开关打开时私网 webhook 地址不会因保存期 SSRF 判定被跳过；`notify_user_ids`/`alert_emails` trim 后原样（v10 保存时截 255，与 v11 上限相同）。
 * - 同义词：与 v10 出厂表（即 v11 内置 `config/type_synonyms.php`）相同时不写，否则写 `collect.type_synonyms`。
 *
 * - Meili 密钥：v10 `api_key` 写入 `meili.api_key`。
 *
 * 写入经 `ConfigService::update($scope, …, true)`：每个 scope 先整批写，校验失败再逐键写、只跳过不合法的键并报 warn。
 * 以 v10 为准覆盖（v11 尚未发布，作者 2026-10-08）；v10 分组或键不存在时不写。报告只写键名，**不写任何配置值**。
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。幂等：重复执行写同一组值。
 */
final class OperationsConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    public const PLAYER_FILE = 'static/js/playerconfig.js';

    public const SYNONYMS_FILE = 'application/extra/type_synonyms.php';

    /** v10 键 => v11 `scope.键`。`playerconfig.*` 指 `playerconfig.js` 的 `MacPlayerConfig`，`type_synonyms` 指整个同义词文件。 */
    public const KEY_MAP = [
        'collect.vod.status'       => 'collect.status_vod',
        'collect.art.status'       => 'collect.status_art',
        'collect.manga.status'     => 'collect.status_manga',
        'collect.comment.status'   => 'collect.status_comment',
        'collect.actor.status'     => 'collect.status_actor',
        'collect.role.status'      => 'collect.status_role',
        'collect.website.status'   => 'collect.status_website',
        'collect.vod.filter'       => 'collect.filter_vod',
        'collect.art.filter'       => 'collect.filter_art',
        'collect.manga.filter'     => 'collect.filter_manga',
        'collect.comment.filter'   => 'collect.filter_comment',
        'collect.actor.filter'     => 'collect.filter_actor',
        'collect.role.filter'      => 'collect.filter_role',
        'collect.website.filter'   => 'collect.filter_website',
        'collect.vod.hits_start'   => 'collect.hits_start_vod',
        'collect.vod.hits_end'     => 'collect.hits_end_vod',
        'collect.vod.updown_start' => 'collect.updown_start_vod',
        'collect.vod.updown_end'   => 'collect.updown_end_vod',
        'collect.art.hits_start'   => 'collect.hits_start_art',
        'collect.art.hits_end'     => 'collect.hits_end_art',
        'collect.art.updown_start' => 'collect.updown_start_art',
        'collect.art.updown_end'   => 'collect.updown_end_art',

        'collect.comment.updown_start' => 'collect.updown_start_comment',
        'collect.comment.updown_end'   => 'collect.updown_end_comment',
        'collect.vod.score'            => 'collect.score_vod',
        'collect.art.score'            => 'collect.score_art',
        'collect.vod.tag'              => 'collect.tag_vod',
        'collect.art.tag'              => 'collect.tag_art',
        'collect.vod.class_filter'     => 'collect.class_filter_vod',
        'collect.vod.psename'          => 'collect.psename_vod',
        'collect.vod.psernd'           => 'collect.psernd_vod',
        'collect.art.psernd'           => 'collect.psernd_art',
        'collect.comment.psernd'       => 'collect.psernd_comment',
        'collect.vod.psesyn'           => 'collect.psesyn_vod',
        'collect.art.psesyn'           => 'collect.psesyn_art',
        'collect.comment.psesyn'       => 'collect.psesyn_comment',
        'collect.vod.pseplayer'        => 'collect.pseplayer_vod',
        'collect.vod.psearea'          => 'collect.psearea_vod',
        'collect.vod.pselang'          => 'collect.pselang_vod',
        'collect.vod.words'            => 'collect.words_vod',
        'collect.art.words'            => 'collect.words_art',
        'collect.comment.words'        => 'collect.words_comment',
        'collect.vod.thesaurus'        => 'collect.thesaurus_vod',
        'collect.art.thesaurus'        => 'collect.thesaurus_art',
        'collect.comment.thesaurus'    => 'collect.thesaurus_comment',
        'collect.vod.namewords'        => 'collect.namewords_vod',
        'collect.vod.playerwords'      => 'collect.playerwords_vod',
        'collect.vod.areawords'        => 'collect.areawords_vod',
        'collect.vod.langwords'        => 'collect.langwords_vod',
        'collect.vod.pic'              => 'collect.sync_pic_vod',
        'collect.art.pic'              => 'collect.sync_pic_art',
        'collect.actor.pic'            => 'collect.sync_pic_actor',
        'collect.role.pic'             => 'collect.sync_pic_role',
        'collect.website.pic'          => 'collect.sync_pic_website',
        'collect.manga.pic'            => 'collect.sync_pic_manga',
        'collect.vod.urlrole'          => 'collect.urlrole',
        'collect.actor.hits_start'     => 'collect.hits_start_actor',
        'collect.actor.hits_end'       => 'collect.hits_end_actor',
        'collect.actor.updown_start'   => 'collect.updown_start_actor',
        'collect.actor.updown_end'     => 'collect.updown_end_actor',
        'collect.actor.score'          => 'collect.score_actor',
        'collect.actor.psernd'         => 'collect.psernd_actor',
        'collect.actor.psesyn'         => 'collect.psesyn_actor',
        'collect.actor.words'          => 'collect.words_actor',
        'collect.actor.thesaurus'      => 'collect.thesaurus_actor',
        'collect.role.hits_start'      => 'collect.hits_start_role',
        'collect.role.hits_end'        => 'collect.hits_end_role',
        'collect.role.updown_start'    => 'collect.updown_start_role',
        'collect.role.updown_end'      => 'collect.updown_end_role',
        'collect.role.score'           => 'collect.score_role',
        'collect.role.psernd'          => 'collect.psernd_role',
        'collect.role.psesyn'          => 'collect.psesyn_role',
        'collect.role.words'           => 'collect.words_role',
        'collect.role.thesaurus'       => 'collect.thesaurus_role',
        'collect.website.hits_start'   => 'collect.hits_start_website',
        'collect.website.hits_end'     => 'collect.hits_end_website',
        'collect.website.updown_start' => 'collect.updown_start_website',
        'collect.website.updown_end'   => 'collect.updown_end_website',
        'collect.website.score'        => 'collect.score_website',
        'collect.website.psernd'       => 'collect.psernd_website',
        'collect.website.psesyn'       => 'collect.psesyn_website',
        'collect.website.words'        => 'collect.words_website',
        'collect.website.thesaurus'    => 'collect.thesaurus_website',
        'collect.actor.inrule'         => 'provide.ingest_inrule_actor',
        'collect.actor.uprule'         => 'provide.ingest_uprule_actor',
        'collect.role.inrule'          => 'provide.ingest_inrule_role',
        'collect.role.uprule'          => 'provide.ingest_uprule_role',
        'collect.website.inrule'       => 'provide.ingest_inrule_website',
        'collect.website.uprule'       => 'provide.ingest_uprule_website',
        'collect.comment.inrule'       => 'provide.ingest_inrule_comment',
        'collect.comment.uprule'       => 'provide.ingest_uprule_comment',

        'upload.thumb'              => 'upload.thumb',
        'upload.thumb_size'         => 'upload.thumb_size',
        'upload.thumb_type'         => 'upload.thumb_type',
        'upload.watermark'          => 'watermark.enabled',
        'upload.watermark_location' => 'watermark.location',
        'upload.watermark_content'  => 'watermark.content',
        'upload.watermark_size'     => 'watermark.size',
        'upload.watermark_color'    => 'watermark.color',
        'upload.protocol'           => 'upload.protocol',

        'playerconfig.width'     => 'play.width',
        'playerconfig.height'    => 'play.height',
        'playerconfig.widthmob'  => 'play.widthmob',
        'playerconfig.heightmob' => 'play.heightmob',
        'playerconfig.widthpop'  => 'play.widthpop',
        'playerconfig.heightpop' => 'play.heightpop',
        'playerconfig.second'    => 'play.second',
        'playerconfig.prestrain' => 'play.prestrain',
        'playerconfig.buffer'    => 'play.buffer',
        'playerconfig.parse'     => 'play.parse',
        'playerconfig.autofull'  => 'play.autofull',
        'playerconfig.showtop'   => 'play.showtop',
        'playerconfig.showlist'  => 'play.showlist',
        'playerconfig.flag'      => 'play.flag',
        'playerconfig.colors'    => 'play.colors',

        'api.vod.typefilter'      => 'legacy.typefilter_vod',
        'api.art.typefilter'      => 'legacy.typefilter_art',
        'api.actor.typefilter'    => 'legacy.typefilter_actor',
        'api.website.typefilter'  => 'legacy.typefilter_website',
        'api.manga.typefilter'    => 'legacy.typefilter_manga',
        'api.vod.pagesize'        => 'legacy.pagesize_vod',
        'api.art.pagesize'        => 'legacy.pagesize_art',
        'api.actor.pagesize'      => 'legacy.pagesize_actor',
        'api.role.pagesize'       => 'legacy.pagesize_role',
        'api.website.pagesize'    => 'legacy.pagesize_website',
        'api.manga.pagesize'      => 'legacy.pagesize_manga',
        'api.vod.cachetime'       => 'provide.cache_minutes_vod',
        'api.art.cachetime'       => 'provide.cache_minutes_art',
        'api.manga.cachetime'     => 'provide.cache_minutes_manga',
        'api.vod.detail_inc_hits' => 'legacy.detail_inc_hits',
        'api.vod.imgurl'          => 'legacy.imgurl_vod',
        'api.art.imgurl'          => 'legacy.imgurl_art',
        'api.actor.imgurl'        => 'legacy.imgurl_actor',
        'api.role.imgurl'         => 'legacy.imgurl_role',
        'api.website.imgurl'      => 'legacy.imgurl_website',
        'api.manga.imgurl'        => 'legacy.imgurl_manga',
        'api.actor.cachetime'     => 'legacy.cachetime_actor',
        'api.role.cachetime'      => 'legacy.cachetime_role',
        'api.website.cachetime'   => 'legacy.cachetime_website',

        'interface.vodtype'     => 'legacy.receive_type_map_vod',
        'interface.arttype'     => 'legacy.receive_type_map_art',
        'interface.actortype'   => 'legacy.receive_type_map_actor',
        'interface.websitetype' => 'legacy.receive_type_map_website',
        'interface.mangatype'   => 'legacy.receive_type_map_manga',

        'meilisearch.enabled'        => 'meili.enabled',
        'meilisearch.host'           => 'meili.host',
        'meilisearch.timeout'        => 'meili.timeout',
        'meilisearch.search_only_wd' => 'meili.search_only_wd',
        'meilisearch.ssl_verify'     => 'meili.ssl_verify',
        'meilisearch.sync_on_save'   => 'meili.sync_on_save',
        'meilisearch.index_uid'      => 'meili.index_prefix',
        'meilisearch.api_key'        => 'meili.api_key',

        'urlsend.baidu.token'     => 'seo.baidu_token',
        'urlsend.baidufast.token' => 'seo.baidufast_token',

        'monitor.webhook_allow_private' => 'monitor.webhook_allow_private',
        'monitor.notify_user_ids'       => 'monitor.notify_user_ids',
        'monitor.alert_emails'          => 'monitor.alert_emails',
        'monitor.webhook_url'           => 'monitor.webhook_url',
        'monitor.webhook_secret'        => 'monitor.webhook_secret',
        'monitor.telegram_token'        => 'monitor.telegram_token',
        'monitor.telegram_chat_id'      => 'monitor.telegram_chat_id',
        'monitor.dingtalk_token'        => 'monitor.dingtalk_token',
        'monitor.dingtalk_secret'       => 'monitor.dingtalk_secret',
        'monitor.wecom_key'             => 'monitor.wecom_key',
        'monitor.serverchan_key'        => 'monitor.serverchan_key',
        'monitor.notify_budget_hour'    => 'monitor.notify_budget_hour',
        'monitor.retain_hour_days'      => 'monitor.metric_retain_days',
        'monitor.enabled'               => 'monitor.enabled',
        'monitor.req_metrics_enabled'   => 'monitor.req_metrics_enabled',
        'monitor.req_sample_rate'       => 'monitor.req_sample_rate',
        'monitor.slow_ms'               => 'monitor.slow_ms',
        'monitor.retain_min_days'       => 'monitor.retain_min_days',
        'monitor.disk_mounts'           => 'monitor.resource_disk_paths',
        'monitor.access_cc_threshold'   => 'security.anomaly_high_freq_threshold_count',
        'monitor.ban_whitelist'         => 'security.anomaly_ip_whitelist',
        'monitor.access_track_enabled'  => 'security.anomaly_track_enabled',
        'monitor.access_err4_threshold' => 'security.anomaly_err4_threshold_count',
        'monitor.access_track_max_ip'   => 'security.anomaly_track_max_ip',
        'monitor.retain_access_days'    => 'security.anomaly_retain_days',

        'type_synonyms' => 'collect.type_synonyms',
    ];

    private const COLLECT_INT_MAX = 2000000000;

    /** v10 Meili 出厂索引名（`maccms.php:24`）。 */
    private const MEILI_DEFAULT_INDEX = 'maccms_contents';

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'operations_config';
    }

    public function precheck(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans !== null) {
            $report->info($this->name(), ReportCode::OPERATIONS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 scope：' . implode(',', array_keys($plans)) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans === null) {
            return;
        }
        foreach ($plans as $scope => $values) {
            $written = $this->write($scope, $values, $report);
            $report->info($this->name(), ReportCode::OPERATIONS_CONFIG_MIGRATED, self::CONFIG_FILE, $scope, "已写入 {$scope} 的键：" . implode(',', $written));
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    private function write(string $scope, array $values, Report $report): array
    {
        try {
            $this->configService->update($scope, $values, true);

            return array_keys($values);
        } catch (ApiException) {
        }

        $written = [];
        foreach ($values as $key => $value) {
            try {
                $this->configService->update($scope, [$key => $value], true);
                $written[] = $key;
            } catch (ApiException) {
                $this->skipped($report, "{$scope}.{$key}", "v10 值不符合 v11 {$scope}.{$key} 的要求（长度、格式、取值或地址校验），未写入，保留 v11 当前值；请在后台重填");
            }
        }

        return $written;
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $raw  = [];
        $path = $root . '/' . self::CONFIG_FILE;
        if (is_file($path)) {
            try {
                $raw = PhpArrayFileReader::read($path);
            } catch (UnsafePhpArrayFileException $e) {
                $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

                return null;
            }
        }
        $section = static fn (string $name): ?array => is_array($raw[$name] ?? null) ? $raw[$name] : null;

        /** @var array<string, array<string, mixed>> $plans */
        $plans = [];
        if (($s = $section('collect')) !== null) {
            $this->planCollect($s, $plans, $report);
        }
        if (($s = $section('upload')) !== null) {
            $this->planUpload($s, $plans, $report);
        }
        if (($s = $section('api')) !== null) {
            $this->planApi($s, $plans, $report);
        }
        if (($s = $section('interface')) !== null) {
            $this->planInterface($s, $plans);
        }
        if (($s = $section('meilisearch')) !== null) {
            $this->planMeili($s, $plans, $report);
        }
        if (($s = $section('urlsend')) !== null) {
            foreach (['baidu' => 'baidu_token', 'baidufast' => 'baidufast_token'] as $from => $to) {
                $node = is_array($s[$from] ?? null) ? $s[$from] : [];
                if (array_key_exists('token', $node)) {
                    $plans['seo'][$to] = self::str($node, 'token');
                }
            }
        }
        if (($s = $section('monitor')) !== null) {
            $this->planMonitor($s, $plans, $report);
        }
        $this->planPlayer($root, $plans, $report);
        $this->planSynonyms($root, $plans, $report);

        $plans = array_filter($plans, static fn (array $values): bool => $values !== []);
        if ($plans === []) {
            $report->info($this->name(), ReportCode::OPERATIONS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有本步骤负责的配置，保持出厂值');

            return null;
        }

        return $plans;
    }

    /**
     * @param array<mixed>                         $c
     * @param array<string, array<string, mixed>> $plans
     */
    private function planCollect(array $c, array &$plans, Report $report): void
    {
        $node = static fn (string $type): array => is_array($c[$type] ?? null) ? $c[$type] : [];

        foreach (['vod', 'art', 'manga', 'comment', 'actor', 'role', 'website'] as $type) {
            $n = $node($type);
            if (array_key_exists('status', $n)) {
                $status                              = self::str($n, 'status') === '1' ? 1 : 0;
                $plans['collect']['status_' . $type] = $status;
                if (in_array($type, ['actor', 'role', 'website'], true)) {
                    $plans['provide']['ingest_status_' . $type] = $status;
                }
            }
            if (array_key_exists('filter', $n)) {
                $plans['collect']['filter_' . $type] = self::splitComma(self::str($n, 'filter'));
            }
        }

        $range = ['hits_start', 'hits_end', 'updown_start', 'updown_end'];
        $ints  = ['vod' => $range, 'art' => $range, 'actor' => $range, 'role' => $range, 'website' => $range, 'comment' => ['updown_start', 'updown_end']];
        foreach ($ints as $type => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $node($type))) {
                    $plans['collect'][$key . '_' . $type] = $this->clampInt($report, "collect.{$key}_{$type}", (int) self::str($node($type), $key), 0, self::COLLECT_INT_MAX);
                }
            }
        }

        $bools = [
            'vod'     => ['score', 'tag', 'class_filter', 'psename', 'psernd', 'psesyn', 'pseplayer', 'psearea', 'pselang'],
            'art'     => ['score', 'tag', 'psernd', 'psesyn'],
            'comment' => ['psernd', 'psesyn'],
            'actor'   => ['score', 'psernd', 'psesyn'],
            'role'    => ['score', 'psernd', 'psesyn'],
            'website' => ['score', 'psernd', 'psesyn'],
        ];
        foreach ($bools as $type => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $node($type))) {
                    $plans['collect'][$key . '_' . $type] = self::str($node($type), $key) === '1';
                }
            }
        }

        $texts = [
            'vod'   => ['words', 'thesaurus', 'namewords', 'playerwords', 'areawords', 'langwords'], 'art' => ['words', 'thesaurus'], 'comment' => ['words', 'thesaurus'],
            'actor' => ['words', 'thesaurus'], 'role' => ['words', 'thesaurus'], 'website' => ['words', 'thesaurus'],
        ];
        foreach ($texts as $type => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $node($type))) {
                    $plans['collect'][$key . '_' . $type] = self::rawStr($node($type), $key);
                }
            }
        }

        // 图片同步：v10 每类一个 `pic`，v11 `collect.sync_pic_<类型>` 一一对应。
        foreach (['vod', 'art', 'manga', 'actor', 'role', 'website'] as $type) {
            if (array_key_exists('pic', $node($type))) {
                $plans['collect']['sync_pic_' . $type] = self::str($node($type), 'pic') === '1';
            }
        }

        // ：地址二次更新规则，v10 `Collect.php:1030` 只认 `== 1`（合并），其它一律替换。
        if (array_key_exists('urlrole', $node('vod'))) {
            $plans['collect']['urlrole'] = self::str($node('vod'), 'urlrole') === '1' ? 1 : 0;
        }

        $mids = ['actor' => CollectIngestService::MID_ACTOR, 'role' => CollectIngestService::MID_ROLE, 'website' => CollectIngestService::MID_WEBSITE, 'comment' => CollectRuleLetters::MID_COMMENT];
        foreach ($mids as $type => $mid) {
            foreach (['inrule' => CollectRuleLetters::inrule($mid), 'uprule' => CollectRuleLetters::uprule($mid)] as $rule => $allowed) {
                if (!array_key_exists($rule, $node($type))) {
                    continue;
                }
                $split = CollectRuleConfigStep::splitRules(self::str($node($type), $rule), $allowed);
                if ($split['dropped'] !== []) {
                    $this->adjusted($report, "provide.ingest_{$rule}_{$type}", "v10 规则里有 v11 不认识的字母（" . implode(',', $split['dropped']) . '），已丢弃');
                }
                $plans['provide']["ingest_{$rule}_{$type}"] = $split['letters'];
            }
        }
    }

    /**
     * @param array<mixed>                         $u
     * @param array<string, array<string, mixed>> $plans
     */
    private function planUpload(array $u, array &$plans, Report $report): void
    {
        if (array_key_exists('thumb', $u)) {
            $plans['upload']['thumb'] = self::str($u, 'thumb') === '1';
        }
        if (array_key_exists('thumb_size', $u)) {
            $plans['upload']['thumb_size'] = self::str($u, 'thumb_size');
        }
        if (array_key_exists('thumb_type', $u)) {
            $plans['upload']['thumb_type'] = $this->clampInt($report, 'upload.thumb_type', (int) self::str($u, 'thumb_type'), 1, 6);
        }
        if (array_key_exists('watermark', $u)) {
            $plans['watermark']['enabled'] = self::str($u, 'watermark') === '1';
        }
        if (array_key_exists('watermark_location', $u)) {
            $plans['watermark']['location'] = $this->clampInt($report, 'watermark.location', (int) self::str($u, 'watermark_location'), 1, 9);
        }
        if (array_key_exists('watermark_content', $u)) {
            $plans['watermark']['content'] = self::str($u, 'watermark_content');
        }
        if (array_key_exists('watermark_size', $u)) {
            $plans['watermark']['size'] = $this->clampInt($report, 'watermark.size', (int) self::str($u, 'watermark_size'), 1, 500);
        }
        if (array_key_exists('watermark_color', $u)) {
            $plans['watermark']['color'] = self::str($u, 'watermark_color');
        }

        if (array_key_exists('protocol', $u)) {
            // v10 `mac_url_img()`：空取 http（`common.php:2468-2471`）。只接受 http/https，其它值由 ConfigService 枚举校验拒绝并报 warn。
            $protocol                    = strtolower(trim(self::str($u, 'protocol')));
            $plans['upload']['protocol'] = $protocol === '' ? 'http' : $protocol;
        }
    }

    /**
     * @param array<mixed>                         $a
     * @param array<string, array<string, mixed>> $plans
     */
    private function planApi(array $a, array &$plans, Report $report): void
    {
        $node = static fn (string $type): array => is_array($a[$type] ?? null) ? $a[$type] : [];

        foreach (['vod', 'art', 'actor', 'website', 'manga'] as $type) {
            if (array_key_exists('typefilter', $node($type))) {
                $ids                                    = array_values(array_filter(self::splitComma(self::str($node($type), 'typefilter')), static fn (string $id): bool => ctype_digit($id)));
                $plans['legacy']['typefilter_' . $type] = $ids;
            }
        }
        foreach (['vod', 'art', 'actor', 'role', 'website', 'manga'] as $type) {
            if (!array_key_exists('pagesize', $node($type))) {
                continue;
            }
            $size = (int) self::str($node($type), 'pagesize');
            if ($size >= 1) {
                $plans['legacy']['pagesize_' . $type] = $size;
            } else {
                $this->skipped($report, 'legacy.pagesize_' . $type, 'v10 每页条数为空或不是正整数，保留 v11 出厂值 20');
            }
        }
        foreach (['vod', 'art', 'actor', 'role', 'website', 'manga'] as $type) {
            if (!array_key_exists('cachetime', $node($type))) {
                continue;
            }
            $seconds                               = max(0, (int) self::str($node($type), 'cachetime'));
            $plans['legacy']['cachetime_' . $type] = $seconds;
            if (in_array($type, ['vod', 'art', 'manga'], true)) {
                $plans['provide']['cache_minutes_' . $type] = $this->clampInt($report, 'provide.cache_minutes_' . $type, (int) ceil($seconds / 60), 0, 1440);
            }
        }
        foreach (['vod', 'art', 'actor', 'role', 'website', 'manga'] as $type) {
            if (array_key_exists('imgurl', $node($type))) {
                $plans['legacy']['imgurl_' . $type] = trim(self::str($node($type), 'imgurl'));
            }
        }
        if (array_key_exists('detail_inc_hits', $node('vod'))) {
            // v10 `Provide.php:147` 用 `!empty()`：空串与 `'0'` 为关，其它值（`1`、`on`、`2`…）为开。
            $plans['legacy']['detail_inc_hits'] = !in_array(self::rawStr($node('vod'), 'detail_inc_hits'), ['', '0'], true);
        }
    }

    /**
     * @param array<mixed>                         $i
     * @param array<string, array<string, mixed>> $plans
     */
    private function planInterface(array $i, array &$plans): void
    {
        foreach (['vod', 'art', 'actor', 'website', 'manga'] as $type) {
            if (array_key_exists($type . 'type', $i)) {
                $plans['legacy']['receive_type_map_' . $type] = str_replace(["\r\n", "\r"], "\n", self::rawStr($i, $type . 'type'));
            }
        }
    }

    /**
     * @param array<mixed>                         $m
     * @param array<string, array<string, mixed>> $plans
     */
    private function planMeili(array $m, array &$plans, Report $report): void
    {
        foreach (['enabled', 'search_only_wd'] as $key) {
            if (array_key_exists($key, $m)) {
                $plans['meili'][$key] = self::str($m, $key) === '1';
            }
        }
        // ：v10 只有 '0' 为关（MeilisearchService.php:47-57）。
        foreach (['ssl_verify', 'sync_on_save'] as $key) {
            if (array_key_exists($key, $m)) {
                $plans['meili'][$key] = self::str($m, $key) !== '0';
            }
        }
        if (array_key_exists('timeout', $m)) {
            // ：v11 上限 300（v10 无上限）。
            $plans['meili']['timeout'] = $this->clampInt($report, 'meili.timeout', (int) self::str($m, 'timeout'), 1, 300);
        }
        if (array_key_exists('host', $m)) {
            $url    = self::str($m, 'host');
            $parsed = parse_url(str_contains($url, '://') ? $url : 'http://' . $url);
            $host   = is_array($parsed) ? (string) ($parsed['host'] ?? '') : '';
            if ($host === '') {
                $this->skipped($report, 'meili.host', 'v10 Meilisearch 地址解析不出主机名，未写入');
            } else {
                // ：v10 整串交给 curl，不写端口时就是协议默认端口。
                $scheme                   = strtolower((string) ($parsed['scheme'] ?? 'http')) === 'https' ? 'https' : 'http';
                $plans['meili']['scheme'] = $scheme;
                $plans['meili']['host']   = $host;
                $plans['meili']['port']   = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));
            }
        }
        if (array_key_exists('index_uid', $m)) {
            $uid                            = self::str($m, 'index_uid');
            $plans['meili']['index_prefix'] = ($uid === '' || $uid === self::MEILI_DEFAULT_INDEX) ? '' : $uid . '_';
        }
        if (array_key_exists('api_key', $m)) {
            $plans['meili']['api_key'] = self::str($m, 'api_key');
        }
    }

    /**
     * @param array<mixed>                         $m
     * @param array<string, array<string, mixed>> $plans
     */
    private function planMonitor(array $m, array &$plans, Report $report): void
    {
        // ：两个开关 v10 读取时判 `(string) === '1'`（`api/controller/Monitor.php:39`、`MonitorRequest.php:80`）。
        foreach (['webhook_allow_private', 'enabled', 'req_metrics_enabled'] as $key) {
            if (array_key_exists($key, $m)) {
                $plans['monitor'][$key] = self::str($m, $key) === '1';
            }
        }
        // ：v10 后台保存时的钳制（`admin/controller/Monitor.php:290-298`）；v11 配置范围相同，越界的值按钳制写入并报 adjusted。
        foreach (['req_sample_rate' => [1, 100], 'slow_ms' => [50, 60000], 'retain_min_days' => [1, 14]] as $key => [$min, $max]) {
            if (array_key_exists($key, $m)) {
                $plans['monitor'][$key] = $this->clampInt($report, "monitor.{$key}", (int) self::str($m, $key), $min, $max);
            }
        }
        foreach (['notify_user_ids', 'alert_emails'] as $key) {
            if (array_key_exists($key, $m)) {
                $plans['monitor'][$key] = mb_substr(self::str($m, $key), 0, 255);
            }
        }
        foreach (['webhook_url', 'webhook_secret', 'telegram_token', 'telegram_chat_id', 'dingtalk_token', 'dingtalk_secret', 'wecom_key', 'serverchan_key'] as $key) {
            if (array_key_exists($key, $m)) {
                $plans['monitor'][$key] = self::str($m, $key);
            }
        }
        if (array_key_exists('notify_budget_hour', $m)) {
            // v10 保存时钳到 1..500（`Monitor.php:274-276`）。
            $plans['monitor']['notify_budget_hour'] = min(500, max(1, (int) self::str($m, 'notify_budget_hour')));
        }
        if (array_key_exists('retain_hour_days', $m)) {
            // v10 保存时钳到 7..730（`Monitor.php:296-298`）。
            $plans['monitor']['metric_retain_days'] = min(730, max(7, (int) self::str($m, 'retain_hour_days')));
        }
        if (array_key_exists('disk_mounts', $m)) {
            $paths = [];
            foreach (self::splitComma(self::str($m, 'disk_mounts')) as $path) {
                if (!str_starts_with($path, '/') || str_contains($path, '..')) {
                    $this->adjusted($report, 'monitor.resource_disk_paths', 'v10 磁盘挂载点里有不是绝对路径或含 .. 的项（v10 同样忽略），已跳过');

                    continue;
                }
                $paths[] = $path;
            }
            if (count($paths) > 8) {
                $this->adjusted($report, 'monitor.resource_disk_paths', 'v10 配置的磁盘挂载点超过 v11 上限 8 个，只迁前 8 个');
                $paths = array_slice($paths, 0, 8);
            }
            $plans['monitor']['resource_disk_paths'] = array_values(array_unique($paths));
        }
        if (array_key_exists('access_cc_threshold', $m)) {
            // v10 是单 IP 每分钟请求数，读取时 max(10, …)（`AbnormalAccessDetector.php:239-244`）；v11 换成 1 分钟窗口内的次数。
            $plans['security']['anomaly_high_freq_threshold_count'] = $this->clampInt($report, 'security.anomaly_high_freq_threshold_count', max(10, (int) self::str($m, 'access_cc_threshold')), 1, 1000000);
            $plans['security']['anomaly_high_freq_window_minutes']  = 1;
        }
        if (array_key_exists('access_track_enabled', $m)) {
            $plans['security']['anomaly_track_enabled'] = self::str($m, 'access_track_enabled') === '1';
        }
        if (array_key_exists('access_err4_threshold', $m)) {
            $plans['security']['anomaly_err4_threshold_count'] = min(100000, max(5, (int) self::str($m, 'access_err4_threshold')));
        }
        if (array_key_exists('access_track_max_ip', $m)) {
            $plans['security']['anomaly_track_max_ip'] = min(2000, max(50, (int) self::str($m, 'access_track_max_ip')));
        }
        if (array_key_exists('retain_access_days', $m)) {
            $plans['security']['anomaly_retain_days'] = min(365, max(1, (int) self::str($m, 'retain_access_days')));
        }
        if (array_key_exists('ban_whitelist', $m)) {
            $list = (array) $this->configService->factoryDefaults('security')['anomaly_ip_whitelist'];
            foreach (self::splitComma(self::str($m, 'ban_whitelist')) as $entry) {
                if (!self::isIpOrCidr($entry)) {
                    $this->adjusted($report, 'security.anomaly_ip_whitelist', 'v10 封禁白名单里有不是 IP 或 CIDR 的项，已跳过');

                    continue;
                }
                $list[] = $entry;
            }
            $plans['security']['anomaly_ip_whitelist'] = array_values(array_unique(array_map('strval', $list)));
        }
    }

    /**
     * @param array<string, array<string, mixed>> $plans
     */
    private function planPlayer(string $root, array &$plans, Report $report): void
    {
        $path = $root . '/' . self::PLAYER_FILE;
        if (!is_file($path)) {
            // v10 `configplay()` 同样在主文件缺失时读 `.bak`。
            $path .= '.bak';
        }
        if (!is_file($path)) {
            return;
        }
        $content = (string) file_get_contents($path);
        $start   = strpos($content, '//参数开始');
        $end     = strpos($content, '//参数结束');
        $config  = null;
        if ($start !== false && $end !== false && $end > $start && preg_match('/MacPlayerConfig\s*=\s*(\{.*\})\s*;/s', substr($content, $start, $end - $start), $m) === 1) {
            $config = json_decode($m[1], true);
        }
        if (!is_array($config)) {
            $this->skipped($report, 'play', 'v10 playerconfig.js 里找不到可解析的播放器参数，播放器设置保持出厂值');

            return;
        }

        foreach (['width', 'height', 'widthmob', 'heightmob', 'widthpop', 'heightpop', 'parse', 'colors'] as $key) {
            if (array_key_exists($key, $config)) {
                $plans['play'][$key] = self::decoded($config, $key);
            }
        }
        if (array_key_exists('second', $config)) {
            $plans['play']['second'] = $this->clampInt($report, 'play.second', (int) self::decoded($config, 'second'), 0, 600);
        }
        foreach (['autofull', 'showtop', 'showlist', 'flag'] as $key) {
            if (array_key_exists($key, $config)) {
                $plans['play'][$key] = self::decoded($config, $key) === '1';
            }
        }
        foreach (['prestrain', 'buffer'] as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }
            $url = self::decoded($config, $key);
            if (str_starts_with($url, '//')) {
                $this->adjusted($report, 'play.' . $key, 'v10 地址是协议相对写法（//），v11 只接受完整地址，已补成 https://');
                $url = 'https:' . $url;
            }
            $plans['play'][$key] = $url;
        }
    }

    /**
     * @param array<string, array<string, mixed>> $plans
     */
    private function planSynonyms(string $root, array &$plans, Report $report): void
    {
        $path = $root . '/' . self::SYNONYMS_FILE;
        if (!is_file($path)) {
            return;
        }
        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::SYNONYMS_FILE, 0, $e->getMessage());

            return;
        }

        $table = [];
        foreach ($raw as $standard => $words) {
            if (!is_string($standard) || trim($standard) === '' || !is_array($words)) {
                $this->adjusted($report, 'collect.type_synonyms', 'v10 同义词表里有格式不对的条目（标准名为空或同义词不是数组），已跳过');

                continue;
            }
            $table[trim($standard)] = array_values(array_filter(array_map(static fn (mixed $w): string => is_scalar($w) ? trim(str_replace([',', '=', "\n", "\r"], '', (string) $w)) : '', $words), static fn (string $w): bool => $w !== ''));
        }

        if ($table === (array) Config::get('type_synonyms', [])) {
            $report->info($this->name(), ReportCode::OPERATIONS_CONFIG_MIGRATED, self::SYNONYMS_FILE, 'collect.type_synonyms', 'v10 同义词表与出厂表相同，v11 继续用内置表');

            return;
        }
        $plans['collect']['type_synonyms'] = TypeMatchService::formatSynonyms($table);
    }

    private function clampInt(Report $report, string $id, int $value, int $min, int $max): int
    {
        if ($value < $min || $value > $max) {
            $clamped = max($min, min($max, $value));
            $this->adjusted($report, $id, "v10 值 {$value} 超出 v11 范围 {$min}..{$max}，按 {$clamped} 写入");

            return $clamped;
        }

        return $value;
    }

    private function adjusted(Report $report, string $id, string $detail): void
    {
        $report->warn($this->name(), ReportCode::OPERATIONS_CONFIG_ADJUSTED, self::CONFIG_FILE, $id, $detail);
    }

    private function skipped(Report $report, string $id, string $detail): void
    {
        $report->warn($this->name(), ReportCode::OPERATIONS_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $id, $detail);
    }

    private static function isIpOrCidr(string $entry): bool
    {
        $parts = explode('/', $entry, 2);
        if (filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }
        $max = str_contains($parts[0], ':') ? 128 : 32;

        return ctype_digit($parts[1]) && (int) $parts[1] <= $max;
    }

    /**
     * @return list<string>
     */
    private static function splitComma(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $s): bool => $s !== ''));
    }

    /**
     * @param array<mixed> $section
     */
    private static function str(array $section, string $key): string
    {
        return trim(self::rawStr($section, $key));
    }

    /**
     * 不 trim：词表首尾的空白有意义（v10 出厂 `thesaurus` 就是 `' ='`）。
     *
     * @param array<mixed> $section
     */
    private static function rawStr(array $section, string $key): string
    {
        return is_scalar($section[$key] ?? null) ? (string) $section[$key] : '';
    }

    /**
     * `playerconfig.js` 的值经 v10 后台 `htmlentities` 保存，取出时还原。
     *
     * @param array<mixed> $config
     */
    private static function decoded(array $config, string $key): string
    {
        return trim(html_entity_decode(self::rawStr($config, $key), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
