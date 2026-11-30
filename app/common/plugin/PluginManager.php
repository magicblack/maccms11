<?php

declare(strict_types=1);

namespace app\common\plugin;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 插件生命周期编排（阶段 18「插件体系」计划任务包 18A，取舍 1/2/3）。
 *
 * 状态机（`plugin.status`）：0 未安装 → 1 已安装 → 2 已启用，只有
 * `install()`/`uninstall()`/`enable()`/`disable()` 四个动作，均由本类
 * 保证"状态合法才能转移、非法转移直接拒绝"，不允许 Controller 直接
 * 拼 SQL 改状态。
 *
 * `install()`：先校验插件声明的钩子名全部已知（取舍 2，未知钩子名
 * 422 `plugin_unknown_hook`，且**不写任何 `plugin` 表数据**——校验发生
 * 在迁移与落库之前，验收标准 6），再跑该插件的迁移（`up`，取舍 1），
 * 最后写/更新 `plugin` 表行、状态置为 1。
 *
 * `uninstall()`：默认只把状态改回 0，不回滚迁移、不删数据（取舍 1
 * 「卸载默认保留数据表」）；只有显式传 `$dropData = true` 时才会回滚
 * 该插件全部迁移（真正 DROP 表/删数据），这是"删数据要显式二次确认"
 * 落地成 API 参数的方式（`Plugin::uninstall()` controller 层面还要求
 * 这个参数必须是明确的布尔真值，不接受隐式真值，见该 controller）。
 */
final class PluginManager
{
    public function __construct(
        private readonly PluginMigrationRunner $migrationRunner,
        private readonly \app\common\service\plugin\market\MarketPluginLifecycleService $marketService,
        private readonly PluginRouteService $routeService,
        private readonly \app\common\service\ConfigService $configService,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $items = array_map(fn (string $slug): array => $this->describe($slug), PluginRegistry::slugs());
        foreach (Db::name('plugin')->where('source', 'market')->order('id')->select()->toArray() as $row) {
            $items[] = $this->marketService->describe($row);
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function install(string $slug, string $source = 'builtin', ?string $version = null): array
    {
        if ($source === 'market') {
            return $this->marketService->install($slug, $version ?? '');
        }
        $plugin = $this->resolvePlugin($slug);

        try {
            PluginRegistry::assertKnownHooks($plugin->hooks());
        } catch (InvalidArgumentException) {
            throw new ApiException(ErrorCode::PluginUnknownHook);
        }

        $row = $this->row($slug);
        if ($row !== null && (int) $row['status'] >= 1) {
            throw new ApiException(ErrorCode::PluginAlreadyInstalled);
        }

        // 校验通过之后才允许接触数据库——先跑迁移，再落生命周期状态。
        $this->migrationRunner->migrateUp($plugin);

        $now       = date('Y-m-d H:i:s');
        $hooksJson = $this->encodeHooks($plugin);

        if ($row === null) {
            Db::name('plugin')->insert([
                'slug'           => $slug,
                'name'           => $plugin->name(),
                'version'        => $plugin->version(),
                'author'         => $plugin->author(),
                'status'         => 1,
                'hooks_snapshot' => $hooksJson,
                'installed_at'   => $now,
                'updated_at'     => $now,
            ]);
        } else {
            Db::name('plugin')->where('slug', $slug)->update([
                'name'           => $plugin->name(),
                'version'        => $plugin->version(),
                'author'         => $plugin->author(),
                'status'         => 1,
                'hooks_snapshot' => $hooksJson,
                'updated_at'     => $now,
            ]);
        }

        return $this->describe($slug);
    }

    /**
     * @return array<string, mixed>
     */
    public function uninstall(string $slug, bool $dropData = false): array
    {
        if (!PluginRegistry::has($slug) && $this->marketService->row($slug) !== null) {
            return $this->marketService->uninstall($slug, $dropData);
        }
        $plugin = $this->resolvePlugin($slug);
        $row    = $this->row($slug);

        if ($row === null || (int) $row['status'] === 0) {
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }

        if ($plugin instanceof PluginLifecycleInterface) {
            $plugin->beforeUninstall($dropData);
        }

        if ($dropData) {
            $this->migrationRunner->migrateDown($plugin);
            // ：删除数据同时删除 `plugin.<slug>` 配置（含 secret），照 v10 卸载删除插件目录连同 config.php。
            $this->configService->deleteScope('plugin.' . $slug);
        }

        Db::name('plugin')->where('slug', $slug)->update([
            'status'     => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->describe($slug);
    }

    /**
     * @return array<string, mixed>
     */
    public function enable(string $slug): array
    {
        if (!PluginRegistry::has($slug) && $this->marketService->row($slug) !== null) {
            return $this->marketService->enable($slug);
        }
        $plugin = $this->resolvePlugin($slug);
        $row    = $this->row($slug);

        if ($row === null || (int) $row['status'] === 0) {
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }

        // ：声明了前台路由的插件先校验路由与冲突，不通过不改状态。
        $this->routeService->validate($slug, $plugin);

        Db::name('plugin')->where('slug', $slug)->update([
            'status'         => 2,
            'hooks_snapshot' => $this->encodeHooks($plugin),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        if ($plugin instanceof PluginLifecycleInterface) {
            $plugin->afterEnable();
        }

        return $this->describe($slug);
    }

    /**
     * @return array<string, mixed>
     */
    public function disable(string $slug): array
    {
        if (!PluginRegistry::has($slug) && $this->marketService->row($slug) !== null) {
            return $this->marketService->disable($slug);
        }
        $this->resolvePlugin($slug);
        $row = $this->row($slug);

        if ($row === null || (int) $row['status'] !== 2) {
            throw new ApiException(ErrorCode::PluginNotEnabled);
        }

        Db::name('plugin')->where('slug', $slug)->update([
            'status'     => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->describe($slug);
    }

    private function resolvePlugin(string $slug): PluginInterface
    {
        if (!PluginRegistry::has($slug)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return PluginRegistry::get($slug);
    }

    /**
     * 是否已安装（`status>=1`，含已安装未启用），供插件专属后台端点的
     * {@see \app\admin\middleware\PluginInstalled} 判断。
     */
    public function isInstalled(string $slug): bool
    {
        $row = $this->row($slug);

        return $row !== null && (int) $row['status'] >= 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $slug): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('plugin')->where('slug', $slug)->find();

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(string $slug): array
    {
        $plugin = PluginRegistry::get($slug);
        $row    = $this->row($slug);

        return [
            'slug'         => $slug,
            'name'         => $plugin->name(),
            'version'      => $plugin->version(),
            'author'       => $plugin->author(),
            'intro'        => '', 'image' => '', 'price' => '0.00', 'legacy_meta' => false,
            'status'       => $row !== null ? (int) $row['status'] : 0,
            'hooks'        => $plugin->hooks(),
            'installed_at' => $row['installed_at'] ?? null,
            'updated_at'   => $row['updated_at']   ?? null,
            'source'       => 'builtin', 'market_version' => null, 'signature_verified' => true, 'catalog_item_id' => null,
        ];
    }

    private function encodeHooks(PluginInterface $plugin): string
    {
        return json_encode($plugin->hooks(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
