<?php

declare(strict_types=1);

namespace migration\support;

use migration\step\AiSearchConfigStep;
use migration\step\AnalyticsTrackRegionConfigStep;
use migration\step\CollectRuleConfigStep;
use migration\step\CollectStep;
use migration\step\IntegrationConfigStep;
use migration\step\LegacyConfigStep;
use migration\step\MainlandIpLimitConfigStep;
use migration\step\OperationsConfigStep;
use migration\step\PayConfigStep;
use migration\step\SiteConfigStep;
use migration\step\UploadConfigStep;
use migration\step\UrlRuleConfigStep;
use migration\step\UserConfigStep;

/**
 * v10 `application/extra/maccms.php` 每个叶子键的去向，一处登记。`LegacyConfigStep` 据此只把真正没有去向的键报成
 * `legacy_config_key_unmapped`，部署层的键报 `legacy_config_key_deploy`。
 *
 * 四类：
 * - {@see self::STEP}：某个迁移步骤读取并写入 v11。来源是各步骤自己的 `KEY_MAP` 或 `maccmsKeys()`（写在读取代码旁边）；
 * - {@see self::DEPLOY}：由部署层（`.env`、对象存储）承担，迁移不写；
 * - {@see self::REPLACED}：v11 架构取代，不需要这项配置；
 * - {@see self::DEAD}：v10 运行期没有任何读取点（只有后台表单读写），v10 依据写在 {@see self::DEAD_KEYS}。
 *
 * 不在任何一类的键（含 `SiteConfigStep::TO_ISSUE_533` 待办项、站点自己加的键）返回 null。模式以 `.*` 结尾时匹配该前缀下的全部键。
 */
final class MaccmsKeyRegistry
{
    public const STEP     = 'step';
    public const DEPLOY   = 'deploy';
    public const REPLACED = 'replaced';
    public const DEAD     = 'dead';

    /** 部署层承担的键 => 说明。 */
    public const DEPLOY_KEYS = [
        'app.cache_type'     => '缓存连接：VALKEY_* 环境变量（config/cache.php）',
        'app.cache_host'     => '同上',
        'app.cache_port'     => '同上',
        'app.cache_username' => '同上',
        'app.cache_password' => '同上',
        'app.cache_db'       => '同上',
        'app.cache_flag'     => '同上',
        'db.type'            => 'v10 自身数据库连接：迁移用 V10_DB_* 环境变量，v11 用 DB_*',
        'db.path'            => '同上',
        'db.server'          => '同上',
        'db.port'            => '同上',
        'db.name'            => '同上',
        'db.user'            => '同上',
        'db.pass'            => '同上',
        'db.tablepre'        => '同上',
        'db.backup_path'     => '备份写对象存储（FILESYSTEM_S3_*，）',
    ];

    /** v10 运行期没有读取点的键 => v10 依据。 */
    public const DEAD_KEYS = [
        'pay.codepay.act'            => 'v10 后台表单写 act，运行期读 ac（common/extend/pay/Codepay.php:25）；pay_config 迁的是 ac',
        'gbook.pagesize'             => '只有后台表单读（admin/view_new/system/configcomment.html），前台留言板分页不读',
        'comment.pagesize'           => '同上；出厂评论模板 {maccms:comment num="10"} 写死条数',
        'weixin.duijie'              => '只有后台表单读（admin/view_new/system/configweixin.html）',
        'api.role.typefilter'        => 'mac_role 没有 type_id 列，Provide.php:594 的分类过滤在 v10 无法生效',
        'collect.manga.hits_start'   => '漫画入库只读 pic/filter/status/inrule/uprule（common/model/Collect.php:3017-3090）',
        'collect.manga.hits_end'     => '同上',
        'collect.manga.updown_start' => '同上',
        'collect.manga.updown_end'   => '同上',
        'collect.manga.score'        => '同上',
        'collect.manga.psernd'       => '同上',
        'collect.manga.psesyn'       => '同上',
        'collect.manga.thesaurus'    => '同上',
        'collect.manga.words'        => '同上',
        // ：v10 `mac_url()` 没有搜索、筛选页的静态分支（恒走 url()），这三个 view 键除后台表单外没有读取点。
        'view.search'   => 'mac_url() 的搜索页走 default 分支 url()（application/common.php:3349）',
        'view.vod_show' => 'mac_url() 的 vod/show 恒走 url()（application/common.php:2716-2736）',
        'view.art_show' => '同上（art/show）',
    ];

    /** v11 架构取代的键 => 说明（`SiteConfigStep::HANDLED_ELSEWHERE` 里不归部署层、不归步骤的项另外并入）。 */
    public const REPLACED_KEYS = [
        'rewrite.status' => 'v11 新链接不带 index.php/，旧地址 PATH_INFO 相同仍 200',
        'view.rss'       => 'v10 静态 RSS 写到 rss/index.xml（application/common.php:2688），v11 原生路由 rss/index.xml 同址动态输出',
    ];

    /** 步骤名 => v10 键（各步骤 `KEY_MAP` 之外的补充）。 */
    private const EXTRA_STEP_KEYS = [
        // v10 运行期播放器参数只读 static/js/playerconfig.js（admin/controller/System.php:1093-1135），由 operations_config 迁入；
        // maccms.php 的 play 段只是后台表单的回填来源。
        'operations_config' => ['play.*'],
        // `user.invite_reward` 是「人数 => 档位」数组，user_config 整体换算成 `invite.milestone_tiers`。
        'user_config' => ['user.invite_reward.*'],
    ];

    /** @var list<array{0: string, 1: string, 2: string}>|null */
    private static ?array $table = null;

    /**
     * @return array{0: string, 1: string}|null [类别, 步骤名或说明]
     */
    public static function classify(string $path): ?array
    {
        foreach (self::table() as [$pattern, $category, $note]) {
            if (self::matches($pattern, $path)) {
                return [$category, $note];
            }
        }

        return null;
    }

    /**
     * 各步骤负责的键（模式），供登记一致性用例核对。
     *
     * @return array<string, list<string>> 步骤名 => 键
     */
    public static function stepKeys(): array
    {
        $prefixed = static fn (string $prefix, array $map): array => array_map(static fn (string $k): string => $prefix . $k, array_keys($map));

        $keys = [
            'site_config'            => array_keys(SiteConfigStep::KEY_MAP),
            'operations_config'      => array_keys(OperationsConfigStep::KEY_MAP),
            'integration_config'     => array_keys(IntegrationConfigStep::KEY_MAP),
            'pay_config'             => $prefixed('pay.', PayConfigStep::KEY_MAP),
            'user_config'            => array_keys(UserConfigStep::KEY_MAP),
            'legacy_config'          => LegacyConfigStep::maccmsKeys(),
            'upload_config'          => UploadConfigStep::maccmsKeys(),
            'collect_rule_config'    => CollectRuleConfigStep::maccmsKeys(),
            'collect'                => CollectStep::maccmsKeys(),
            'url_rule_config'        => UrlRuleConfigStep::maccmsKeys(),
            'site_mainland_ip_limit' => MainlandIpLimitConfigStep::maccmsKeys(),
            'analytics_track_region' => AnalyticsTrackRegionConfigStep::maccmsKeys(),
            'ai_search_config'       => AiSearchConfigStep::maccmsKeys(),
        ];
        foreach (self::EXTRA_STEP_KEYS as $step => $extra) {
            $keys[$step] = [...$keys[$step], ...$extra];
        }

        return $keys;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}> [模式, 类别, 步骤名或说明]
     */
    private static function table(): array
    {
        if (self::$table !== null) {
            return self::$table;
        }

        $rows = [];
        foreach (self::DEPLOY_KEYS as $pattern => $note) {
            $rows[] = [$pattern, self::DEPLOY, $note];
        }
        foreach (self::DEAD_KEYS as $pattern => $note) {
            $rows[] = [$pattern, self::DEAD, $note];
        }
        foreach (SiteConfigStep::DEAD_IN_V10 as $pattern) {
            $rows[] = [$pattern, self::DEAD, 'SiteConfigStep::DEAD_IN_V10'];
        }
        foreach (self::stepKeys() as $step => $patterns) {
            foreach ($patterns as $pattern) {
                $rows[] = [$pattern, self::STEP, $step];
            }
        }
        foreach (self::REPLACED_KEYS as $pattern => $note) {
            $rows[] = [$pattern, self::REPLACED, $note];
        }
        // 排在部署层与步骤之后：HANDLED_ELSEWHERE 里归部署层（app.cache_*、db.*）或归某个步骤（legacy_config、
        // site_mainland_ip_limit）的项已在上面命中，剩下的是 v11 架构取代的（压缩、编辑器、后台分页、CSRF、makesize）。
        foreach (SiteConfigStep::HANDLED_ELSEWHERE as $pattern => $note) {
            $rows[] = [$pattern, self::REPLACED, $note];
        }

        return self::$table = $rows;
    }

    private static function matches(string $pattern, string $path): bool
    {
        return str_ends_with($pattern, '.*') ? str_starts_with($path, substr($pattern, 0, -1)) : $pattern === $path;
    }
}
