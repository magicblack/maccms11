<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 后台权限点目录。
 *
 * {@see self::GROUPS} 是注册表：按模块列出后台路由上可授予的全部权限点（`AdminPermission` 参数按 `|` 拆开后的每一项），
 * 另外每个核心配置 scope 都有一个 `config_scope.<scope>`（读写该 scope，路由 `config/:scope` 的 `config_scope.{scope}` 占位符），
 * 由 {@see ConfigService::coreScopes()} 展开，归在 `system` 模块。注册表与路由的一致性由
 * `tests/Feature/Admin/AdminPermissionIssue833Test.php` 双向校验，新增路由权限点必须同时登记到这里。
 *
 * 名称：「资源名 · 动作名」，资源名、动作名、模块名、scope 名在语言包 `admin_perm.*` 下（九种语言），随请求语言输出。
 */
final class AdminPermissionCatalogService
{
    public const GROUPS = [
        'system' => [
            'config.read', 'config.update', 'site.read', 'site.update', 'site.delete', 'domain.read', 'domain.update', 'domain.delete',
            'options.read', 'options.update', 'cache.clear', 'page_cache.read', 'page_cache.update', 'sitemap.read', 'sitemap.update',
            'seo_push.read', 'seo_push.create', 'push.read', 'push.create', 'mail.read', 'upload.create', 'image.localize', 'open_app.read',
            'open_app.update', 'open_app.delete', 'ext.read', 'ext.create', 'ext.update', 'ext.delete', 'schedule.read', 'schedule.run',
            'schedule.toggle', 'custom_schedule_task.read', 'custom_schedule_task.create', 'custom_schedule_task.update',
            'custom_schedule_task.delete', 'custom_schedule_task.run', 'dashboard.read', 'api_doc.read',
            'update.check', 'update.stage', 'update.install', 'update.policy',
        ],
        'admin' => [
            'admin.read', 'admin.update', 'admin.delete', 'audit.read',
        ],
        'base' => [
            'type.read', 'type.create', 'type.update', 'type.delete', 'class.read', 'class.create', 'class.update', 'class.delete', 'tag.read',
            'tag.create', 'tag.update', 'tag.delete', 'topic.read', 'topic.create', 'topic.update', 'topic.delete', 'actor.read', 'actor.create',
            'actor.update', 'actor.delete', 'role.read', 'role.create', 'role.update', 'role.delete', 'link.read', 'link.update', 'link.delete',
            'annex.read', 'annex.delete', 'annex.manage', 'annex.check', 'annex.init', 'player.read', 'player.create', 'player.update',
            'player.delete', 'play_server.read', 'play_server.create', 'play_server.update', 'play_server.delete', 'downloader.read',
            'downloader.create', 'downloader.update', 'downloader.delete', 'playfail.read', 'playfail.update', 'vod_audit_rule.read',
            'vod_audit_rule.create', 'vod_audit_rule.update', 'vod_audit_rule.delete', 'content_i18n.translate', 'content_quality.read',
            'ai_suggestion.read', 'ai_suggestion.create', 'ai_suggestion.review', 'ai_feedback.read', 'data.batch_player', 'data.replace',
        ],
        'content' => [
            'vod.read', 'vod.create', 'vod.update', 'vod.delete', 'vod.export', 'vod.import', 'art.read', 'art.create', 'art.update', 'art.delete',
            'art.export', 'art.import', 'manga.read', 'manga.create', 'manga.update', 'manga.delete', 'manga.export', 'manga.import', 'website.read',
            'website.create', 'website.update', 'website.delete', 'live.read', 'live.create', 'live.update', 'live.delete', 'live_category.read',
            'live_category.create', 'live_category.update', 'live_category.delete',
        ],
        'interact' => [
            'comment.read', 'comment.update', 'comment.delete', 'gbook.read', 'gbook.update', 'gbook.delete', 'danmaku.read', 'danmaku.update',
            'danmaku.delete', 'chatroom.read', 'chatroom.update', 'chatroom.delete', 'social.read', 'social.update', 'social.delete', 'share.read',
            'share.delete', 'notify.read', 'notify.create', 'notify.update', 'notify.delete',
        ],
        'user' => [
            'user.read', 'user.edit', 'user.status', 'user.delete', 'user.manage', 'user_group.read', 'user_group.edit', 'user_group.delete',
            'user_group.manage', 'user_record.read', 'user_record.delete', 'card.read', 'card.delete', 'card.manage', 'cash.read', 'cash.delete',
            'cash.manage', 'order.read', 'order.delete', 'order.replay', 'points.read', 'points.update', 'points.delete', 'coupon.read',
            'coupon.create', 'coupon.update', 'coupon.delete', 'seckill.read', 'seckill.create', 'seckill.update', 'seckill.delete', 'sign.read',
            'sign.create', 'sign.update', 'sign.delete', 'task.read', 'task.create', 'task.update', 'task.delete', 'task_log.read', 'task_log.delete',
            'mall.read', 'mall.create', 'mall.update', 'mall.delete', 'mall.order.read', 'mall.order.manage',
        ],
        'template' => [
            'template.read', 'template.delete', 'template.ads.read', 'template.ads.write', 'template.file.read', 'template.file.write', 'template_market.read',
            'template_market.activate', 'template_market.install', 'theme_display.read', 'theme_display.update', 'theme_design.read',
            'theme_design.publish', 'theme_design.write', 'theme_ai.generate',
        ],
        'collect' => [
            'collect.read', 'collect.create', 'collect.update', 'collect.delete', 'collect.run', 'cj.read', 'cj.create', 'cj.update', 'cj.delete',
            'cj.run', 'resource_check.read', 'resource_check.update',
        ],
        'database' => [
            'database.read', 'database.backup', 'database.backup_delete', 'database.export', 'database.maintain', 'database.optimize',
            'database.repair', 'database.restore', 'meili.read', 'meili.manage', 'meili.setup', 'meili.sync', 'search_log.read', 'search_log.refresh',
        ],
        'monitor' => [
            'monitor.read', 'metric.read', 'alert.read', 'alert.update', 'alert.status', 'alert.save', 'alert.delete', 'alert.ack', 'alert.recommend',
            'alert.test', 'security.read', 'security.update', 'security.access', 'security.ban', 'security.checkup', 'security.data', 'security.file',
            'security.unban', 'access_log.read', 'analytics.read', 'visit.read', 'visit.delete',
        ],
        'plugin' => [
            'plugin.read', 'plugin.update', 'plugin.config', 'plugin.install', 'plugin.state', 'plugin.uninstall', 'plugin_market.read',
            'plugin_market.install', 'plugin_market.install_unsigned', 'aivideo.read', 'aivideo.create', 'aivideo.delete', 'aivideo.test',
        ],
    ];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 全部可授予的权限点（不含 `*`）。
     *
     * @return list<string>
     */
    public function points(): array
    {
        return array_merge(...array_values(array_map(static fn (array $group): array => array_column($group['points'], 'point'), $this->groupPoints())));
    }

    public function exists(string $point): bool
    {
        return in_array($point, $this->points(), true);
    }

    /**
     * @return array{total: int, groups: list<array{key: string, name: string, points: list<array{point: string, name: string}>}>}
     */
    public function catalog(): array
    {
        $groups = [];
        $total  = 0;
        foreach ($this->groupPoints() as $key => $group) {
            $points = array_map(fn (array $item): array => ['point' => $item['point'], 'name' => $this->pointName($item['point'])], $group['points']);
            $total += count($points);
            $groups[] = ['key' => $key, 'name' => (string) lang('admin_perm.group.' . $key), 'points' => $points];
        }

        return ['total' => $total, 'groups' => $groups];
    }

    /**
     * @return array<string, array{points: list<array{point: string}>}>
     */
    private function groupPoints(): array
    {
        $out = [];
        foreach (self::GROUPS as $key => $points) {
            if ($key === 'system') {
                foreach ($this->configService->coreScopes() as $scope) {
                    $points[] = 'config_scope.' . $scope;
                }
            }
            $out[$key] = ['points' => array_map(static fn (string $point): array => ['point' => $point], $points)];
        }

        return $out;
    }

    private function pointName(string $point): string
    {
        $pos      = (int) strrpos($point, '.');
        $resource = substr($point, 0, $pos);
        $action   = substr($point, $pos + 1);
        if ($resource === 'config_scope') {
            return lang('admin_perm.res.config') . ' · ' . lang('admin_perm.scope.' . $action);
        }

        return lang('admin_perm.res.' . $resource) . ' · ' . lang('admin_perm.act.' . $action);
    }
}
