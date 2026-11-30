<?php

declare(strict_types=1);

namespace app\common\service\plugin;

use app\common\plugin\PluginMigrationRunner;
use app\common\plugin\PluginRegistry;
use InvalidArgumentException;
use think\facade\Db;
use Throwable;

/**
 * 已安装内置插件的待执行迁移。
 *
 * 内置插件随代码发布，迁移原本只在安装时执行（`PluginManager::install()`）；已安装站点升级代码后，插件新带来的迁移没有任何入口，
 * 运行时就缺列 / 缺表。本类给 `php think plugin:migrate` 与发布脚本用：对 `plugin` 表里 `source='builtin'` 且 `status>=1`（已安装，含未启用）
 * 的插件逐个补跑迁移。未安装的插件不碰（与「安装时才建表」一致）；市场插件走自己的版本升级路径（`MarketPluginVersionService`），不在这里。
 * 迁移按插件独立版本表记账（`PluginMigrationRunner`），已执行的跳过，重复执行无副作用。
 */
final class BuiltinPluginMigrateService
{
    public function __construct(private readonly PluginMigrationRunner $runner)
    {
    }

    /**
     * 补跑迁移。单个插件失败不影响其它插件，失败原因写进该插件的结果里。
     *
     * @return list<array{slug: string, state: 'done'|'skipped'|'failed', versions: list<int>, message: string}>
     */
    public function migrate(?string $slug = null): array
    {
        $out = [];
        foreach ($this->targets($slug) as $target) {
            if ($target['state'] === 'skipped') {
                $out[] = $target;

                continue;
            }
            try {
                $out[] = ['slug' => $target['slug'], 'state' => 'done', 'versions' => $this->runner->migrateUp(PluginRegistry::get($target['slug'])), 'message' => ''];
            } catch (Throwable $e) {
                $out[] = ['slug' => $target['slug'], 'state' => 'failed', 'versions' => [], 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    /**
     * 只列待执行的迁移，不执行。
     *
     * @return list<array{slug: string, state: 'done'|'skipped'|'failed', versions: list<int>, message: string}> `done` 的 versions 是待执行版本号
     */
    public function check(?string $slug = null): array
    {
        $out = [];
        foreach ($this->targets($slug) as $target) {
            if ($target['state'] === 'skipped') {
                $out[] = $target;

                continue;
            }
            try {
                $out[] = ['slug' => $target['slug'], 'state' => 'done', 'versions' => $this->runner->pendingVersions(PluginRegistry::get($target['slug'])), 'message' => ''];
            } catch (Throwable $e) {
                $out[] = ['slug' => $target['slug'], 'state' => 'failed', 'versions' => [], 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    /**
     * 已安装的内置插件（按 slug 排序）。`plugin` 表里有行、代码里已不注册的 slug（插件被移除，或生产关闭夹具门控时的 demo 系列）记为 skipped。
     * 指定 slug 时必须是已注册且已安装的内置插件，否则抛 InvalidArgumentException。
     *
     * @return list<array{slug: string, state: 'done'|'skipped', versions: list<int>, message: string}>
     */
    private function targets(?string $slug): array
    {
        if ($slug !== null) {
            if (!PluginRegistry::has($slug)) {
                throw new InvalidArgumentException("未注册的内置插件：{$slug}");
            }
            $installed = Db::name('plugin')->where('slug', $slug)->where('source', 'builtin')->where('status', '>=', 1)->count() > 0;
            if (!$installed) {
                throw new InvalidArgumentException("插件 {$slug} 未安装，迁移会在安装时执行");
            }

            return [['slug' => $slug, 'state' => 'done', 'versions' => [], 'message' => '']];
        }

        $slugs = Db::name('plugin')->where('source', 'builtin')->where('status', '>=', 1)->order('slug', 'asc')->column('slug');
        $out   = [];
        foreach ($slugs as $s) {
            $s     = (string) $s;
            $out[] = PluginRegistry::has($s)
                ? ['slug' => $s, 'state' => 'done', 'versions' => [], 'message' => '']
                : ['slug' => $s, 'state' => 'skipped', 'versions' => [], 'message' => '代码里没有注册这个插件，跳过'];
        }

        return $out;
    }
}
