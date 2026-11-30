<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\TemplateListService;
use app\common\service\ThemeDisplayConfigService;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 生效模板切换的共享入口（，TPL-2；v10 `TemplateCloudService::activateTemplate()` `:230-264`，设计文档要求「生效模板切换」
 * 收敛成一个共享方法）。`POST /admin/template-market/activate` 走它；`PUT /admin/config/template` 现有路径本 issue 不改，
 * 只保证两条路径效果一致。
 *
 * 顺序不可调换：**先预热再改指针**——目标版本在本节点物化失败（对象存储不可达、哈希 / 路径校验不通过）时 422
 * `template_package_unavailable`，指针与配置均不变，避免指针已切而本节点渲染回退 JSON。预热通过后依次：写 `current.json`、失效动态包索引、
 * 写 `template.active`（经既有 `assertTemplateActiveValid()`，此时该 `dir` 已在动态索引里；`html_dir` 为空串时置为 `html`，照 v10）、
 * 失效页面缓存（`invalidateForPack()` 一次覆盖默认站点与引用该包的站点）、合并包内 `config.defaults.json` 进主题呈现配置（只补缺失键，失败只记 warning）。配置写入失败时把指针还原再抛。
 *
 * 内建模板（`theme/{dir}`，对象存储里没有任何已安装版本）照 v10 `activateTemplate()` 同一个入口启用：只写 `template.active`
 * （与 `PUT /admin/config/template` 同一个 `ConfigService::update()`）并整域失效默认站点页面缓存，没有指针与预热，响应 `version=null`。
 *
 * 与 v10 的差异：v10 写站点配置 `site.template_dir`（多站接线属 #46 / 18W），v11 只切换默认站点的 `template.active`（类别 1：配置模型不同）。
 */
final class TemplateActivationService
{
    private const VERSION_PATTERN = '/^\d{14}(?:-[0-9a-f]{8})?\z/';

    public function __construct(
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly DynamicTemplatePackCache $cache,
        private readonly ConfigService $configService,
        private readonly ThemeDisplayConfigService $themeDisplayConfigService,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
        private readonly TemplateListService $templateListService,
    ) {
    }

    /**
     * @return array{dir: string, version: string|null, previous_version: string|null, active: string}
     *
     * @throws ApiException template_not_installed（404）/ template_package_unavailable（422）
     */
    public function activate(string $dir, ?string $version = null): array
    {
        if (!TemplateListService::isValidName($dir) || str_starts_with($dir, '_')) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($version !== null && preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $installed = $this->installedVersions($dir);
        if ($installed === []) {
            if ($version === null && in_array($dir, $this->templateListService->builtinList(), true)) {
                return $this->activateBuiltin($dir);
            }

            throw new ApiException(ErrorCode::TemplateNotInstalled);
        }
        if ($version === null) {
            $version = $installed[0];
        } elseif (!in_array($version, $installed, true)) {
            throw new ApiException(ErrorCode::TemplateNotInstalled);
        }

        $previousVersion = $this->registry->currentVersion($dir);

        if ($this->cache->materializeVersion($dir, $version, false) === null) {
            throw new ApiException(ErrorCode::TemplatePackageUnavailable);
        }

        $this->writePointer($dir, $version);
        try {
            $template = $this->configService->get('template');
            $update   = ['active' => $dir];
            if ((string) $template['html_dir'] === '') {
                $update['html_dir'] = 'html';
            }
            $this->configService->update('template', $update);
        } catch (Throwable $e) {
            $this->restorePointer($dir, $previousVersion);

            throw $e;
        }

        // `invalidateForPack()` 在 `template.active === $dir` 时本来就失效默认站点（含手机域名），同时失效所有引用该包的具体站点——一次调用覆盖。
        // 本地其它版本的清理交给各节点下一次 `materialize()`（预热阶段 `$prune=false` 不清，避免清掉此刻还在被渲染的旧版本）。
        $this->cacheInvalidation->invalidateForPack($dir);
        $this->mergePackageDefaults($dir, $version);

        return ['dir' => $dir, 'version' => $version, 'previous_version' => $previousVersion, 'active' => $dir];
    }

    /**
     * @return array{dir: string, version: null, previous_version: null, active: string}
     */
    private function activateBuiltin(string $dir): array
    {
        $update = ['active' => $dir];
        if ((string) $this->configService->get('template')['html_dir'] === '') {
            $update['html_dir'] = 'html';
        }
        $this->configService->update('template', $update);
        $this->cacheInvalidation->invalidateDefaultSite();

        return ['dir' => $dir, 'version' => null, 'previous_version' => null, 'active' => $dir];
    }

    /**
     * 对象存储里该 `dir` 已有 manifest 的版本，降序（版本号 `YmdHis[-随机]`，字典序即时间序）。
     *
     * @return list<string>
     */
    private function installedVersions(string $dir): array
    {
        $versions = [];
        try {
            foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::dirPrefix($dir) . '/manifest/', false) as $item) {
                $name = basename((string) $item->path());
                if ($item->isFile() && str_ends_with($name, '.json') && preg_match(self::VERSION_PATTERN, substr($name, 0, -5)) === 1) {
                    $versions[] = substr($name, 0, -5);
                }
            }
        } catch (Throwable $e) {
            Log::warning('TemplateActivationService 列出已安装版本失败：dir=' . $dir . '，' . $e->getMessage());
            throw new ApiException(ErrorCode::TemplatePackageUnavailable);
        }
        rsort($versions);

        return $versions;
    }

    private function writePointer(string $dir, string $version): void
    {
        Filesystem::disk('s3')->write(
            TemplatePackageKeys::currentKey($dir),
            (string) json_encode(['version' => $version, 'published_at' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
        $this->registry->invalidate();
    }

    private function restorePointer(string $dir, ?string $previousVersion): void
    {
        try {
            if ($previousVersion === null) {
                Filesystem::disk('s3')->delete(TemplatePackageKeys::currentKey($dir));
            } else {
                $this->writePointer($dir, $previousVersion);
            }
        } catch (Throwable $e) {
            Log::warning('TemplateActivationService 还原指针失败：dir=' . $dir . '，' . $e->getMessage());
        }
        $this->registry->invalidate();
    }

    private function mergePackageDefaults(string $dir, string $version): void
    {
        try {
            $manifest = $this->registry->readManifest($dir, $version) ?? [];
            if (!array_key_exists('config.defaults.json', $manifest)) {
                return;
            }
            $raw     = (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $version, 'config.defaults.json'));
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return;
            }
            $patch = isset($decoded['theme']) && is_array($decoded['theme']) ? $decoded['theme'] : $decoded;
            $this->themeDisplayConfigService->mergeDefaults($patch);
        } catch (Throwable $e) {
            Log::warning('TemplateActivationService 合并包内默认呈现配置失败（不影响启用）：dir=' . $dir . '，' . $e->getMessage());
        }
    }
}
