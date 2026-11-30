<?php

declare(strict_types=1);

namespace app\common\service\plugin;

use app\common\model\Admin;
use app\common\plugin\PluginRegistry;
use app\common\plugin\PluginThemeBinding;
use app\common\service\ConfigService;
use app\common\service\plugin\market\PluginManagementLoader;
use think\facade\Db;

/**
 * 正在使用的主题的配套插件：全局默认模板、手机模板，以及启用中站群站点单独指定的模板。
 */
final class ThemeCompanionService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly PluginConfigSchemaService $schemaService,
        private readonly PluginManagementLoader $loader,
    ) {
    }

    /**
     * @return array{active: string, companions: list<array{slug: string, name: string, can_update: bool, values: array<string, mixed>, schema: array<int, array<string, mixed>>}>}
     */
    public function forAdmin(?Admin $admin): array
    {
        $template = $this->configService->get('template');
        $active   = (string) ($template['active'] ?? '');
        $themes   = ThemeCompanionIndex::themesInUse($active, (string) ($template['mobile_active'] ?? ''), $this->siteTemplateDirs());
        if ($active === '') {
            $active = 'default';
        }

        $rows       = Db::name('plugin')->where('status', 2)->order('slug', 'asc')->select()->toArray();
        $candidates = [];
        foreach ($rows as $row) {
            $slug  = (string) $row['slug'];
            $theme = $this->themeOf($slug, $row);
            if ($theme === null) {
                continue;
            }
            $name         = trim((string) ($row['name'] ?? ''));
            $candidates[] = [
                'slug'    => $slug,
                'name'    => $name !== '' ? $name : $slug,
                'theme'   => $theme,
                'enabled' => true,
            ];
        }

        $companions = [];
        foreach (ThemeCompanionIndex::select($themes, $candidates) as $one) {
            $shown        = $this->schemaService->show($one['slug']);
            $companions[] = [
                'slug'       => $one['slug'],
                'name'       => $one['name'],
                'can_update' => $admin instanceof Admin && ($admin->hasPermission('plugin.update') || $admin->hasPermission('plugin.config')),
                'values'     => $shown['values'],
                'schema'     => $shown['schema'],
            ];
        }

        return ['active' => $active, 'companions' => $companions];
    }

    /**
     * @return list<string>
     */
    private function siteTemplateDirs(): array
    {
        $dirs = [];
        foreach (Db::name('site')->where('status', 1)->field(['template_dir', 'mob_template_dir'])->select()->toArray() as $row) {
            $dirs[] = (string) ($row['template_dir'] ?? '');
            $dirs[] = (string) ($row['mob_template_dir'] ?? '');
        }

        return $dirs;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function themeOf(string $slug, array $row): ?string
    {
        if (PluginRegistry::has($slug)) {
            $plugin = PluginRegistry::get($slug);

            return $plugin instanceof PluginThemeBinding ? $plugin->themeDir() : null;
        }
        if ((string) ($row['source'] ?? '') !== 'market') {
            return null;
        }
        $loaded = $this->loader->load($slug, (string) $row['market_version'], (string) $row['package_hash']);
        try {
            $theme = $loaded->manifest['theme'] ?? null;

            return is_string($theme) && $theme !== '' ? $theme : null;
        } finally {
            $loaded->close();
        }
    }
}
