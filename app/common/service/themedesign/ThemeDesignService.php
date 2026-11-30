<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Type;
use app\common\service\ConfigService;
use app\common\service\pagebuilder\PageBuilderAuthModalConfig;
use app\common\service\pagebuilder\PageBuilderHomepageSanitizer;
use app\common\service\pagebuilder\PageBuilderPaletteRules;
use app\common\service\pagebuilder\PageBuilderPresetApplier;
use app\common\service\pagebuilder\PageBuilderService;
use app\common\service\pagebuilder\PageRegistry;
use app\common\service\pagebuilder\PageScaffolder;
use app\common\service\storage\ObjectWriteRetrier;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplateCacheInvalidationService;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\template\TemplatePackageService;
use app\common\service\TemplateListService;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\TemplatePackPbMeta;
use app\common\util\ThemePreset;
use League\Flysystem\FileAttributes;
use think\facade\Filesystem;
use Throwable;

/**
 * 可视化主题设计器 A 段（草稿 / 发布 / 历史 / 回滚 / 预览 / 生效切换，
 * ，设计文档  3.4 节第一层）。
 * 范围与取舍见 。
 *
 * 对应 v10 `application/admin/controller/ThemeDesign.php`（分支 `self-operated-site`）：
 * `load:3234`、`save_step:3269`、`preview:3489`、`publish:3573`、`publishAsNew:3752`
 * （`base=draft`）、`activate_site_theme:3735`、`trimHistory:3911`、`history:3937`、
 * `rollback:3964`、`buildDefaults:2531`、`currentDraft:2663`。持久化介质由
 * v10 的 `application/data/theme_design/` 本地 JSON 换成对象存储
 * （键见 {@see TemplatePackageKeys::draftKey()} 等），业务口径不变。
 *
 * **发布顺序**：先经 `TemplatePackageService::publishFiles()` 写新版本（`current.json`
 * 指针是其最后一步，失败则线上不变），指针切换成功之后才写 `published.json`、历史快照、
 * 回收旧快照。产物写入中途失败时三者都不会出现。指针切换之后的写入失败会让接口报错而
 * 线上已生效，此时重新发布一次即可（每次发布都是产生新版本的幂等操作）。
 */
final class ThemeDesignService
{
    /** v10 `trimHistory(20)`：只留最近 20 份发布快照。 */
    public const HISTORY_KEEP = 20;

    /** v10 `isReservedThemeDir:142`：建站复制源目录名，禁止作为站长主题实例目录。 */
    private const RESERVED_DIRS = ['np2-starter', 'pb-starter', 'starter'];

    /** v10 `publishAsNew:3763`：新主题目录名必须字母开头、2–32 位。 */
    private const NEW_DIR_PATTERN = '/^[a-z][a-z0-9_-]{1,31}\z/';

    public function __construct(
        private readonly TemplateListService $templateListService,
        private readonly TemplatePackageService $packageService,
        private readonly ThemeDesignArtifactBuilder $artifacts,
        private readonly ThemePreviewService $previewService,
        private readonly ConfigService $configService,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
        private readonly PageBuilderHomepageSanitizer $pageBuilderHomepage,
        private readonly PageBuilderService $pageBuilder,
        private readonly PageBuilderPresetApplier $presetApplier,
        private readonly PageScaffolder $pageScaffolder,
        private readonly DynamicTemplatePackRegistry $registry,
        // ：草稿 JSON 的读写包一层「可恢复对象存储错误」的耐久重试。
        private readonly ObjectWriteRetrier $objectWrites,
    ) {
    }

    /**
     * @return array{version: int, items: list<array<string, mixed>>}
     */
    public function pageBuilderCatalog(string $dir): array
    {
        $this->assertDirExists($dir);

        $catalog      = $this->pageBuilder->catalog();
        $previewPaths = [];
        foreach (PageRegistry::routes() as $meta) {
            if (!PageRegistry::isEditableRoute($meta['route'])) {
                continue;
            }
            $previewPaths[$meta['route']] = $this->normalizeThemePreviewPath(
                PageRegistry::previewPath($meta['route']),
            );
        }

        $catalog['items'] = $this->enrichCatalogCategoryOptions($catalog['items']);

        return array_merge($catalog, [
            'page_registry'       => PageRegistry::groupedForPicker(),
            'route_preview_paths' => $previewPaths,
            'route_palette'       => PageBuilderPaletteRules::allowlistByEditableRoutes(),
        ]);
    }

    /**
     * v10 `init_page:3509`：将可编辑路由重置为默认脚手架并写入草稿。
     *
     * @return array{route: string, page: array<string, mixed>, preview_path: string}
     */
    public function initPage(string $dir, string $route): array
    {
        $this->assertDirExists($dir);
        $route   = PageRegistry::normalizeRoute($route);
        $invalid = $route === '' || !PageRegistry::isEditableRoute($route);
        if ($invalid || $route === PageRegistry::AUTH_MODAL_VIRTUAL_ROUTE) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $config   = $this->readJson(TemplatePackageKeys::draftKey($dir)) ?? $this->currentDraft($dir);
        $presetId = ThemePreset::normalizeId((string) (($config['attributes']['preset_id'] ?? '') ?: ThemePreset::DEFAULT_ID));
        $page     = $this->pageScaffolder->defaultPageForRoute($route, $presetId, $dir);
        if ($page === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $step    = $route === 'index/index' ? 'homepage' : 'page';
        $payload = $route === 'index/index' ? ['page' => $page] : ['route' => $route, 'page' => $page];
        $this->saveStep($dir, $step, $payload);

        return [
            'route'        => $route,
            'page'         => $page,
            'preview_path' => $this->normalizeThemePreviewPath(PageRegistry::previewPath($route)),
        ];
    }

    /**
     * v10 `load:3234`：草稿、已发布、出厂默认三合一。
     *
     * @return array<string, mixed>
     */
    public function load(string $dir): array
    {
        $this->assertDirExists($dir);

        $published = $this->readJson(TemplatePackageKeys::publishedKey($dir));

        // ：照 v10 `design:584-609` 清理早期预填的站点 logo / 占位版权（仅已存在草稿时回写）。
        $draft = $this->cleanLegacyDraft($dir, $this->currentDraft($dir));

        $schemes = [];
        foreach (ThemeDesignSanitizer::schemePresets() as $key => $colors) {
            $schemes[] = ['key' => $key, 'name' => lang('theme_design.scheme.' . $key), 'colors' => $colors];
        }

        $fonts = [];
        foreach (ThemeDesignSanitizer::FONT_STACKS as $value => $labelKey) {
            $fonts[] = ['value' => $value, 'label' => lang($labelKey)];
        }

        $curPreset = ThemePreset::normalizeId((string) (($draft['attributes']['preset_id'] ?? '') ?: ThemePreset::DEFAULT_ID));

        $sectionsCatalog = [];
        foreach (ThemeDesignSanitizer::EFFECTIVE_SECTION_KEYS as $key) {
            $sectionsCatalog[] = ['key' => $key, 'label' => lang('theme_design.section.' . $key)];
        }

        return [
            'theme'               => $dir,
            'pb_theme'            => TemplatePackPbMeta::isPageBuilderTheme($dir, $this->templateListService, $this->registry),
            'draft'               => $draft,
            'published'           => $published,
            'has_published'       => $published !== null,
            'defaults'            => $this->buildDefaults($dir),
            'schemes'             => $schemes,
            'fonts'               => $fonts,
            'pb_presets'          => ThemePreset::presetsForApi($curPreset),
            'sections_catalog'    => $sectionsCatalog,
            'theme_logo'          => $this->themeLogoUrl($dir),
            'theme_avatar'        => $this->themeAvatarUrl($dir),
            'footer_copyright_ph' => $this->defaultFooterCopyright(),
            'themes'              => $this->themes($dir),
        ];
    }

    /**
     * v10 `save_step:3269`（A 段四个 step）。其余 step 由控制器层校验拒绝。
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed> 保存后的完整草稿
     */
    public function saveStep(string $dir, string $step, array $data): array
    {
        $this->assertDirExists($dir);
        $this->assertPbThemeForStep($dir, $step);
        if (!in_array($step, ThemeDesignSanitizer::STEPS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $config = $this->readJson(TemplatePackageKeys::draftKey($dir)) ?? $this->currentDraft($dir);

        if ($step === 'site_chrome') {
            if (isset($data['attributes']) && is_array($data['attributes'])) {
                $config['attributes'] = array_merge(
                    $this->arrayOf($config['attributes'] ?? null),
                    ThemeDesignSanitizer::sanitizeSiteChromeAttributes($data['attributes']),
                );
            }
            if (isset($data['navbar']) && is_array($data['navbar'])) {
                $config['navbar'] = ThemeDesignSanitizer::sanitizeWizardStep('navbar', $data['navbar']);
            }
            if (isset($data['footer']) && is_array($data['footer'])) {
                $config['footer'] = ThemeDesignSanitizer::sanitizeWizardStep('footer', $data['footer']);
            }
        } elseif ($step === 'attributes') {
            $config['attributes'] = array_merge(
                $this->arrayOf($config['attributes'] ?? null),
                ThemeDesignSanitizer::sanitizeWizardStep('attributes', $data),
            );
        } elseif ($step === 'homepage' && !isset($data['page']) && array_key_exists('sections', $data)) {
            // 首页区块开关与排序。v10 self-operated-site `save_step:3313` 按载荷分流：
            // 带 `page` 走 Page Builder 页面树，只带 `sections` 走区块；两者并存于 `homepage`，互不覆盖。
            $config['homepage'] = array_merge(
                $this->arrayOf($config['homepage'] ?? null),
                ThemeDesignSanitizer::sanitizeWizardStep('homepage', $data),
            );
        } elseif ($step === 'homepage') {
            $existing           = $this->existingPbPageFromConfig($config, 'index/index');
            $merged             = $this->pageBuilderHomepage->sanitizeHomepageStep($data, $existing);
            $merged             = $this->rehydrateMergedHomepageFromPreset($merged, $config);
            $config['homepage'] = array_merge($this->arrayOf($config['homepage'] ?? null), $merged);
            if (isset($merged['page']) && is_array($merged['page'])) {
                if (!isset($config['pages']) || !is_array($config['pages'])) {
                    $config['pages'] = [];
                }
                $config['pages']['index/index'] = $merged['page'];
            }
        } elseif ($step === 'page') {
            $route    = $this->pageBuilderHomepage->normalizeRoute((string) ($data['route'] ?? 'index/index'));
            $existing = $this->existingPbPageFromConfig($config, $route);
            $merged   = $this->pageBuilderHomepage->sanitizePageStep($route, $data, $existing);
            if ($merged === []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($route === 'index/index') {
                $merged = $this->rehydrateMergedHomepageFromPreset($merged, $config);
            }
            if ($route === 'index/index') {
                $config['homepage'] = array_merge($this->arrayOf($config['homepage'] ?? null), $merged);
            }
            if (isset($merged['page']) && is_array($merged['page'])) {
                if (!isset($config['pages']) || !is_array($config['pages'])) {
                    $config['pages'] = [];
                }
                $config['pages'][$route] = $merged['page'];
            }
        } elseif ($step === 'preset') {
            $presetId     = ThemePreset::normalizeId((string) ($data['preset_id'] ?? ''));
            $keepHomepage = true;
            if (array_key_exists('keep_homepage', $data)) {
                $keepHomepage = $this->isTruthy($data['keep_homepage']);
            } elseif (array_key_exists('keep_draft', $data)) {
                $keepHomepage = $this->isTruthy($data['keep_draft']);
            }
            $this->mergePbDraftAttributes($config, $presetId);
            if (!$keepHomepage) {
                $this->applyHomepageSeed($config, $presetId);
            }
            $this->presetApplier->applyShellToPackage($dir, $presetId);
        } elseif ($step === 'auth_modal') {
            // ：v10 `save_step` `auth_modal` 分支——整体换成「kit 默认 + 本次提交」，不与旧值合并。
            $config['auth_modal'] = PageBuilderAuthModalConfig::merge($data);
        } elseif ($step === 'preset_reset') {
            // 「以版式重置」= 换排版，不重置站点资料：`keep_chrome`（默认 true）把配色/字体/Logo/版权/头像/导航/页脚/
            // 登录弹窗从旧草稿带过来，页面树仍按新版式种子重建（这才是重置的目的：拿到最新区块与组件）。
            $presetId   = ThemePreset::normalizeId((string) ($data['preset_id'] ?? ''));
            $keepChrome = !array_key_exists('keep_chrome', $data) || $this->isTruthy($data['keep_chrome']);
            $previous   = $this->readJson(TemplatePackageKeys::draftKey($dir));
            if (is_array($previous) && $previous !== []) {
                $this->writeHistory($dir, $previous);
            }
            $config = $this->buildDefaults($dir);
            $this->mergePbDraftAttributes($config, $presetId);
            $this->bootstrapPbPagesConfig($dir, $presetId, $config);
            $config['auth_modal'] = PageBuilderAuthModalConfig::merge(null);
            if ($keepChrome && is_array($previous) && $previous !== []) {
                $config = ThemeDesignPresetChrome::carryOver($config, $previous);
            }
        } else {
            $config[$step] = ThemeDesignSanitizer::sanitizeWizardStep($step, $data);
        }

        $config['theme']      = $dir;
        $config['updated_at'] = time();
        $this->writeJson(TemplatePackageKeys::draftKey($dir), $config);
        if ($step === 'preset_reset') {
            $presetId = ThemePreset::normalizeId((string) ($data['preset_id'] ?? ''));
            $this->rebaseThemePackForPreset($dir, $presetId, $config);
        } elseif ($this->shouldMaterializePackOnDraftSave($step)) {
            $this->ensurePublishPageSeeds($dir, $config);
            $this->pageBuilder->applyAfterDraftSave($dir, $config);
        }

        return $config;
    }

    /**
     * PB 页 autosave 只写 `draft.json`；前台预览在 `preparePreviewPack()` 写本地 overlay。
     * 勿在每次 homepage/page 保存时 `publishFiles()` 克隆整包（动态主题数百个 S3 copy，常 >2s）。
     * 切换版式 / 重置仍须同步包内 PB 产物；正式发布走 {@see self::publish()}。
     */
    /**
     * 草稿是否已启用 Page Builder：草稿里有 Page Builder 页面树 `pages`（`preset_reset` / `create_from_preset` /
     * `homepage`·`page` 步骤带 `page` 时写入），对应 v10 `ThemePreset::isPbEnabled()` 读主题目录 pb.ini 的判定。
     * 不看 `attributes.preset_id`：出厂默认值就带它，普通主题也有。
     *
     * @param array<string, mixed> $config
     */
    private static function isPbDesign(array $config): bool
    {
        return isset($config['pages']) && is_array($config['pages']) && $config['pages'] !== [];
    }

    private function shouldMaterializePackOnDraftSave(string $step): bool
    {
        return $step === 'preset';
    }

    /**
     * v10 `publish:3573`。`$mode='new'` 对应 `publishAsNew:3752` 的 `base=draft` 语义：
     * 复制当前包全部文件为新主题 `$newDir`，并把当前草稿作为新主题的线上设计；
     * 源包不受任何影响。
     *
     * @return array{dir: string, version: string, history_ts: string}
     */
    public function publish(string $dir, string $mode, ?string $newDir, ?string $newName, ?string $newIntro): array
    {
        $this->assertDirExists($dir);
        TemplatePackPbMeta::assertPageBuilderTheme($dir, $this->templateListService, $this->registry);

        $config = $this->readJson(TemplatePackageKeys::draftKey($dir));
        if ($config === null) {
            throw new ApiException(ErrorCode::ThemeDesignNoDraft);
        }

        $target = $dir;
        $name   = '';
        $intro  = '';
        if ($mode === 'new') {
            $target = $this->assertNewDirAvailable($newDir);
            $name   = trim((string) $newName);
            if ($name === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $intro          = trim((string) $newIntro);
            $config['meta'] = ['name' => $name, 'intro' => $intro];
        }

        $config['theme']      = $target;
        $config['updated_at'] = time();

        $files = [
            ThemeDesignArtifactBuilder::CSS_PATH  => $this->artifacts->buildOverrideCss($config),
            ThemeDesignArtifactBuilder::JSON_PATH => $this->artifacts->buildDesignJson($config),
        ];
        if (self::isPbDesign($config)) {
            // 照 v10 `publish:3601` 只对启用 Page Builder 的主题编译 PB 产物；普通主题发布只带两份设计产物，
            // 不把整套 kit 灌进包里（PR #1026 审核：分支原实现对任何主题都编译，内建 default 发布后变成 PB 壳）。
            $this->ensurePublishPageSeeds($target, $config);
            $files = array_merge($files, $this->pageBuilder->publishArtifacts($target, $config));

            // ：旧 PB 包可能缺少后续 starter 新增的固定播放器/密码门模板。
            // 只补源包当前不存在的文件，避免覆盖主题已有模板；另存新主题时也按源包判断。
            $existingFiles = array_column($this->packageService->tree($dir), 'path');
            $files         = array_merge($this->presetApplier->missingFixedPlayerTemplates($existingFiles), $files);
        }
        if ($mode === 'new') {
            // ：照 v10 `publishAsNew:792` 把名称/简介写进新包 `info.ini`（v10 无 `meta` 配置，v11 两者都保留）。
            //  / #1130：源主题为 PB 但草稿无 `pages`（仅首页板块/配色）时，新包仍须带 `pb_enabled`，避免门禁误拦。
            $pbPreset = null;
            if (self::isPbDesign($config)) {
                $pbPreset = ThemePreset::normalizeId((string) ($config['attributes']['preset_id'] ?? ThemePreset::DEFAULT_ID));
            } elseif (TemplatePackPbMeta::isPageBuilderTheme($dir, $this->templateListService, $this->registry)) {
                $pbPreset = $this->readPbPresetFromPackIni($dir) ?? ThemePreset::DEFAULT_ID;
            }
            $files['info.ini'] = $this->buildInfoIni($name, $intro, 'Theme Designer', $pbPreset);
        }

        $written = $this->packageService->publishFiles($dir, $target, $files);

        $this->writeJson(TemplatePackageKeys::draftKey($target), $config);
        $this->writeJson(TemplatePackageKeys::publishedKey($target), $config);
        $ts = $this->writeHistory($target, $config);
        $this->trimHistory($target, self::HISTORY_KEEP);

        return ['dir' => $target, 'version' => $written['version'], 'history_ts' => $ts];
    }

    /**
     * v10 `create_from_preset:3638`：从版式脚手架克隆新主题包，不修改当前编辑中的主题。
     *
     * @return array{dir: string, new_theme: string, version: string, history_ts: string}
     */
    public function createFromPreset(
        string $presetId,
        string $newDir,
        string $newName,
        string $newIntro = '',
        ?string $baseDir = null,
    ): array {
        $target   = $this->assertNewDirAvailable($newDir);
        $name     = trim($newName);
        $intro    = trim($newIntro);
        $presetId = ThemePreset::normalizeId($presetId);
        if ($name === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cloneBaseDir = $this->resolveCreateFromPresetBaseDir($presetId, $baseDir);

        $config = $this->buildDefaults($target);
        $this->mergePbDraftAttributes($config, $presetId);
        $this->applyHomepageSeed($config, $presetId);
        $config['meta'] = ['name' => $name, 'intro' => $intro];

        $this->bootstrapPbPagesConfig($target, $presetId, $config);
        $this->ensurePublishPageSeeds($target, $config);
        $pbFiles = $this->pageBuilder->publishArtifacts($target, $config);
        $files   = array_merge([
            ThemeDesignArtifactBuilder::CSS_PATH  => $this->artifacts->buildOverrideCss($config),
            ThemeDesignArtifactBuilder::JSON_PATH => $this->artifacts->buildDesignJson($config),
            'info.ini'                            => $this->buildInfoIni($name, $intro, 'Theme AI', $presetId),
        ], $pbFiles);
        $files = $this->presetApplier->mergeStarterPublishFiles($presetId, $files);

        if ($cloneBaseDir !== null) {
            $this->assertDirExists($cloneBaseDir);
            $written = $this->packageService->publishFiles($cloneBaseDir, $target, $files);
        } else {
            $starterRoot = ThemePreset::sharedStarterKitRoot();
            if (!is_dir($starterRoot)) {
                throw new ApiException(ErrorCode::NotFound);
            }
            $written = $this->packageService->publishFromFilesystem($starterRoot, $target, $files);
        }
        $this->presetApplier->applyShellToPackage($target, $presetId);

        $this->writeJson(TemplatePackageKeys::draftKey($target), $config);
        $this->writeJson(TemplatePackageKeys::publishedKey($target), $config);
        $ts = $this->writeHistory($target, $config);
        $this->trimHistory($target, self::HISTORY_KEEP);

        return [
            'dir'        => $target,
            'new_theme'  => $target,
            'version'    => $written['version'],
            'history_ts' => $ts,
        ];
    }

    /**
     * ：v10 Page Builder 主题迁移时的设计数据消毒——`pages`（路由 => 页面树）与 `auth_modal` 照 v11 设计器写入口处理：
     * `index/index` 走 `homepage` 步骤的消毒器（{@see PageBuilderHomepageSanitizer::sanitizeHomepageStep()}），其余路由走
     * `page` 步骤的 {@see PageBuilderHomepageSanitizer::sanitizePbPage()}；`auth_modal` 同 `preset_reset` 走
     * {@see PageBuilderAuthModalConfig::merge()}。只返回出现过的键。
     *
     * @param array<mixed> $raw v10 设计配置（未消毒）
     *
     * @return array{pages?: array<string, array<string, mixed>>, homepage_page?: array<string, mixed>, auth_modal?: array<string, array<string, string>>}
     */
    public function sanitizeImportedPageBuilder(array $raw): array
    {
        $out = [];
        if (isset($raw['pages']) && is_array($raw['pages'])) {
            $pages = [];
            foreach ($raw['pages'] as $route => $page) {
                $route = $this->pageBuilderHomepage->normalizeRoute((string) $route);
                if ($route === '' || $route === PageRegistry::AUTH_MODAL_VIRTUAL_ROUTE || !is_array($page)) {
                    continue;
                }
                if ($route === 'index/index') {
                    $merged = $this->pageBuilderHomepage->sanitizeHomepageStep(['page' => $page]);
                    if (isset($merged['page']) && is_array($merged['page'])) {
                        $pages[$route]        = $merged['page'];
                        $out['homepage_page'] = $merged['page'];
                    }

                    continue;
                }
                $pages[$route] = $this->pageBuilderHomepage->sanitizePbPage($route, $page);
            }
            $out['pages'] = $pages;
        }
        if (isset($raw['auth_modal']) && is_array($raw['auth_modal'])) {
            $out['auth_modal'] = PageBuilderAuthModalConfig::merge($raw['auth_modal']);
        }

        return $out;
    }

    /**
     * ：用 v11 自己的 Page Builder 流水线重建一个 v10 PB 主题包（与 {@see self::createFromPreset()} 同一条：
     * starter 为底、`publishArtifacts()` 编译、`mergeStarterPublishFiles()` 叠版式壳）。`$config` 是已消毒的已发布设计配置
     * （含 `pages`），`$extraFiles` 是 v10 主题目录里带过来的文件（`asset/**`、`info.ini`，调用方已过白名单）。
     * 文件优先级：starter < `$extraFiles` < v11 生成的产物（壳 CSS、PB 编译产物、两份设计产物）。
     *
     * 编译前照设计器发布补齐发布路由的 kit 默认页（{@see self::ensurePublishPageSeeds()}），只用于编译，不改调用方的配置。
     * 动态包已存在且本次全部文件与当前版本 manifest 的 sha256 逐个相同时不发布（幂等，迁移重复执行不新增包版本），返回 null。
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $extraFiles
     *
     * @return string|null 新版本号；null 表示当前版本已是这份产物
     */
    public function rebuildPageBuilderTheme(string $dir, array $config, array $extraFiles): ?string
    {
        if (!TemplateListService::isValidName($dir) || in_array($dir, self::RESERVED_DIRS, true) || $this->templateListService->builtinPackRoot($dir) !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $presetId         = ThemePreset::normalizeId((string) ($config['attributes']['preset_id'] ?? ''));
        $compile          = $config;
        $compile['theme'] = $dir;
        $this->ensurePublishPageSeeds($dir, $compile);

        $generated = array_merge([
            ThemeDesignArtifactBuilder::CSS_PATH  => $this->artifacts->buildOverrideCss($compile),
            ThemeDesignArtifactBuilder::JSON_PATH => $this->artifacts->buildDesignJson($compile),
        ], $this->pageBuilder->publishArtifacts($dir, $compile));
        $files = array_merge($extraFiles, $this->presetApplier->mergeStarterPublishFiles($presetId, $generated));

        $version = $this->registry->currentVersion($dir);
        if ($version !== null) {
            $manifest = $this->registry->readManifest($dir, $version) ?? [];
            $same     = true;
            foreach ($files as $relpath => $content) {
                $same = $same && isset($manifest[$relpath]['hash']) && $manifest[$relpath]['hash'] === hash('sha256', $content);
            }
            if ($same) {
                return null;
            }

            return $this->packageService->publishFiles($dir, $dir, $files)['version'];
        }

        $starterRoot = ThemePreset::sharedStarterKitRoot();
        if (!is_dir($starterRoot)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->packageService->publishFromFilesystem($starterRoot, $dir, $files)['version'];
    }

    /**
     * （TPL-5）AI 产线专用写口：把一份**已消毒**的设计配置直接落为
     * `$targetDir` 的草稿 + 已发布产物 + 历史（v10 `createOrUpdateNewTheme:5206`
     * 的 v11 等价物）。`$targetDir` 不存在时以 `$baseDir` 当前内容为底座克隆
     * （{@see TemplatePackageService::publishFiles()} 的「另存为新主题」语义：
     * 全部文件带到新版本再覆盖产物，底座不受影响）；已存在时原地发布（v10
     * 的「创建或更新」语义，区别于 {@see self::publish()} mode=new 的「已存在
     * 即拒」）。目标目录合法性/保留目录检查照 {@see self::assertNewDirAvailable()}
     * 的规则，但不检查“已存在”。
     *
     * `$meta`（审核 P2-6）：v10 `createOrUpdateNewTheme` 在**新建**时写 `info.ini`
     * （name/lastdate/version/author/intro）。`$created && $meta !== null` 时同样写入包根
     * `info.ini`（v10 格式，覆盖克隆自底座的同名文件）并把 `meta` 记进 config（同设计器
     * `publish` mode=new）；已存在目录原地更新不动 info.ini（v10 同）。
     *
     * @param array<string, mixed>                  $config
     * @param array{name: string, intro: string}|null $meta
     *
     * @return array{dir: string, version: string, created: bool}
     */
    public function applyDesignConfig(string $baseDir, string $targetDir, array $config, ?array $meta = null): array
    {
        if (!self::isAllowedNewDir($targetDir)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->assertDirExists($baseDir);

        $created = !$this->templateListService->exists($targetDir);

        $config['theme']      = $targetDir;
        $config['updated_at'] = time();

        $infoIni = null;
        if ($created && $meta !== null) {
            $config['meta'] = $meta;
            $infoIni        = $this->buildInfoIni($meta['name'], $meta['intro']);
        }

        $files = [
            ThemeDesignArtifactBuilder::CSS_PATH  => $this->artifacts->buildOverrideCss($config),
            ThemeDesignArtifactBuilder::JSON_PATH => $this->artifacts->buildDesignJson($config),
        ];
        if ($infoIni !== null) {
            $files['info.ini'] = $infoIni;
        }

        $written = $this->packageService->publishFiles($created ? $baseDir : $targetDir, $targetDir, $files);

        $this->writeJson(TemplatePackageKeys::draftKey($targetDir), $config);
        $this->writeJson(TemplatePackageKeys::publishedKey($targetDir), $config);
        $ts = $this->writeHistory($targetDir, $config);
        $this->trimHistory($targetDir, self::HISTORY_KEEP);

        return ['dir' => $targetDir, 'version' => $written['version'], 'created' => $created, 'history_ts' => $ts];
    }

    /** 新建主题目录名是否合法且不是保留目录（`applyDesignConfig` 与 AI 产线的逐条原因共用）。 */
    public static function isAllowedNewDir(string $dir): bool
    {
        return preg_match(self::NEW_DIR_PATTERN, $dir) === 1 && !in_array($dir, self::RESERVED_DIRS, true);
    }

    /** v10 `createOrUpdateNewTheme` 写的 info.ini 格式（制表符对齐、换行折成空格）。 */
    private function buildInfoIni(string $name, string $intro, string $author = 'Theme AI', ?string $pbPresetId = null): string
    {
        $oneLine = static fn (string $v): string => str_replace(["\r", "\n"], ' ', $v);

        $pb = '';
        if ($pbPresetId !== null && $pbPresetId !== '') {
            $pb = "pb_enabled\t= 1\n"
                . 'pb_preset\t= ' . $oneLine(ThemePreset::normalizeId($pbPresetId)) . "\n";
        }

        return "name\t= " . $oneLine($name) . "\n"
            . "lastdate\t= " . date('Y-m-d') . "\n"
            . "version\t= V1.0\n"
            . "engine\t= twig\n"
            . "author\t= " . $oneLine($author) . "\n"
            . "intro\t= " . $oneLine($intro) . "\n"
            . $pb;
    }

    private function assertPbThemeForStep(string $dir, string $step): void
    {
        if (TemplatePackPbMeta::isPageBuilderTheme($dir, $this->templateListService, $this->registry)) {
            return;
        }
        if ($step === 'preset_reset') {
            throw new ApiException(ErrorCode::ThemeDesignPresetResetRequiresPbTheme);
        }
        if ($step === 'preset') {
            throw new ApiException(ErrorCode::ThemeDesignPresetRequiresPbTheme);
        }

        throw new ApiException(ErrorCode::ThemeDesignRequiresPbTheme);
    }

    /**
     * v10 `history:3937`：新到旧。
     *
     * @return array<int, array{ts: string, time: string}>
     */
    public function history(string $dir): array
    {
        $this->assertDirExists($dir);

        $items = [];
        foreach ($this->historyTimestamps($dir) as $ts) {
            $time    = \DateTimeImmutable::createFromFormat('YmdHis', substr($ts, 0, 14));
            $items[] = [
                'ts'   => $ts,
                'time' => $time === false ? '' : $time->format('Y-m-d H:i:s'),
            ];
        }

        return $items;
    }

    /**
     * v10 `rollback:3964`：快照写回**草稿**，不动 `current.json`，需再发布才生效。
     *
     * @return array<string, mixed> 回滚后的完整草稿
     */
    public function rollback(string $dir, string $ts): array
    {
        $this->assertDirExists($dir);
        //  审核 P1：回滚也会写 draft.json，属于设计器写入口，必须与 save/publish/activate 同样只允许 PB。
        TemplatePackPbMeta::assertPageBuilderTheme($dir, $this->templateListService, $this->registry);
        if (preg_match('/^\d{17}\z/', $ts) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $config = $this->readJson(TemplatePackageKeys::designHistoryKey($dir, $ts));
        if ($config === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $config['theme']      = $dir;
        $config['updated_at'] = time();
        $this->writeJson(TemplatePackageKeys::draftKey($dir), $config);

        return $config;
    }

    /**
     * v10 `activate_site_theme:3735`（`TemplateCloudService::activateTemplate:230`）：把该包设为
     * 默认站点生效模板。**不**复刻 v10 里「`html_dir` 为空则写 `html`」——v11 `html_dir` 出厂就是
     * `html`，空串在 v11 表示包根目录，照搬会改变动态扁平包的路径（计划偏离表第 5 条）。
     *
     * @return array{dir: string, active: bool}
     */
    public function activate(string $dir): array
    {
        $this->assertDirExists($dir);
        TemplatePackPbMeta::assertPageBuilderTheme($dir, $this->templateListService, $this->registry);

        $this->configService->update('template', ['active' => $dir]);
        $this->cacheInvalidation->invalidateDefaultSite();

        return ['dir' => $dir, 'active' => true];
    }

    /**
     * v10 `preview:3489`：签发令牌并给出带预览参数的相对地址。
     *
     * @return array{theme: string, token: string, expires_at: int, url: string}
     */
    public function previewLink(string $dir, string $path): array
    {
        $this->assertDirExists($dir);
        $path = $this->normalizeThemePreviewPath($path);
        // 路径段照旧白名单；Page Builder 预览路由可带查询串（如 `/user/findpass?ac=email`），查询串也只收
        // `http_build_query()` 产出的字符集，且不得自带 `td_*` 预览参数（PR #1026 审核：分支原实现对 `?` 之后不做任何校验）。
        $parts    = explode('?', $path, 2);
        $pathOnly = $parts[0];
        $query    = $parts[1] ?? null;
        if (preg_match('#^/(?!/)[A-Za-z0-9_\-./%~]{0,199}\z#', $pathOnly) !== 1
            || ($query !== null && preg_match('#^[A-Za-z0-9_\-.%~=&+]{1,200}\z#', $query) !== 1)
            || ($query !== null && preg_match('#(^|&)td_#', $query) === 1)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $issued = $this->previewService->issue($dir);
        $sep    = str_contains($path, '?') ? '&' : '?';

        return [
            'theme'      => $dir,
            'token'      => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'url'        => $path . $sep . 'td_preview=1&td_theme=' . rawurlencode($dir) . '&td_pt=' . rawurlencode($issued['token']),
        ];
    }

    /**
     * 首页预览须用 `/`，勿用 `/index/index`（本机常 301 到 :80 且丢 td_preview → ServBay 假首页）。
     */
    private function normalizeThemePreviewPath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === 'index/index' || $path === '/index/index') {
            return '/';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        if ($path === '/index/index' || rtrim($path, '/') === '/index/index') {
            return '/';
        }

        return $path;
    }

    /**
     * 前台预览态（令牌已由 `ThemePreviewResolve` 校验）传给模板的数据：草稿配置与现算的覆盖样式。
     * 模板变量名 `theme_design_preview`，由 `ThemeRenderer::render()` 注入。
     *
     * @return array{theme: string, draft: array<string, mixed>, override_css: string}
     */
    public function previewPayload(string $dir): array
    {
        $draft = $this->currentDraft($dir);

        return ['theme' => $dir, 'draft' => $draft, 'override_css' => $this->artifacts->buildOverrideCss($draft)];
    }

    /**
     * 预览请求渲染前：把草稿 homepage 编译进本地物化目录（含 pb-block-host 与 kit 静态文件）。
     */
    public function preparePreviewPack(string $dir, string $packRoot, string $pbRoute = 'index/index'): void
    {
        $draft   = $this->currentDraft($dir);
        $draft   = $this->rehydrateDraftHomepageSlots($draft);
        $pbRoute = $this->pageBuilderHomepage->normalizeRoute($pbRoute);
        $this->pageBuilder->writePreviewOverlay($dir, $draft, $packRoot, $pbRoute);

        $css = trim($this->artifacts->buildOverrideCss($draft));
        if ($css === '') {
            return;
        }

        $rel         = ThemeDesignArtifactBuilder::CSS_PATH;
        $overlayRoot = rtrim($packRoot, '/\\') . '/' . \app\common\service\pagebuilder\PageBuilderPackOverlay::PREVIEW_OVERLAY_SUBDIR;
        $path        = $overlayRoot . '/' . $rel;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $css);
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $config
     */
    private function mergePbDraftAttributes(array &$config, string $presetId): void
    {
        $presetId = ThemePreset::normalizeId($presetId);
        if (!isset($config['attributes']) || !is_array($config['attributes'])) {
            $config['attributes'] = [];
        }
        $config['attributes']['preset_id'] = $presetId;
        $config['attributes']['pb_shell']  = ThemePreset::shellModeFor($presetId);

        $schemeId = ThemePreset::defaultSchemeForPreset($presetId);
        $cur      = trim((string) ($config['attributes']['color_scheme'] ?? ''));
        if ($schemeId !== '' && $schemeId !== 'indigo' && ($cur === '' || $cur === 'indigo')) {
            $presets = ThemeDesignSanitizer::schemePresets();
            if (isset($presets[$schemeId])) {
                $config['attributes']['color_scheme'] = $schemeId;
                $config['attributes']['colors']       = $presets[$schemeId];
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function applyHomepageSeed(array &$config, string $presetId): void
    {
        $seed = ThemePreset::readHomepageSeed($presetId);
        if ($seed === null) {
            return;
        }
        $merged             = $this->pageBuilderHomepage->sanitizeHomepageStep(['page' => $seed]);
        $config['homepage'] = array_merge($this->arrayOf($config['homepage'] ?? null), $merged);
        if (isset($merged['page']) && is_array($merged['page'])) {
            if (!isset($config['pages']) || !is_array($config['pages'])) {
                $config['pages'] = [];
            }
            $config['pages']['index/index'] = $merged['page'];
        }
    }

    /**
     * v10 `bootstrapPbPagesConfig`：可编辑路由全量 pages + homepage.page 指向 index/index。
     *
     * @param array<string, mixed> $config
     */
    private function bootstrapPbPagesConfig(string $dir, string $presetId, array &$config): void
    {
        $rawPages = $this->pageScaffolder->buildEditablePagesConfig($presetId, $dir);
        if ($rawPages === []) {
            return;
        }

        $pages = [];
        foreach ($rawPages as $route => $page) {
            if ($route === 'index/index') {
                $merged = $this->pageBuilderHomepage->sanitizeHomepageStep(['page' => $page]);
                if (isset($merged['page']) && is_array($merged['page'])) {
                    $pages[$route]      = $merged['page'];
                    $config['homepage'] = array_merge($this->arrayOf($config['homepage'] ?? null), $merged);
                }
                continue;
            }
            $pages[$route] = $this->pageBuilderHomepage->sanitizePbPage($route, $page);
        }

        $config['pages'] = $pages;
    }

    /**
     * 发布 / 版式重置前：为 {@see PageRegistry::shouldPublishCompileRoute()} 路由补 kit 默认页配置，
     * 避免旧草稿缺 `user/dynamics` 等键时虽能编译但设计器与历史不一致。
     *
     * @param array<string, mixed> $config
     */
    private function ensurePublishPageSeeds(string $packDir, array &$config): void
    {
        $presetId = ThemePreset::normalizeId((string) ($config['attributes']['preset_id'] ?? ThemePreset::DEFAULT_ID));
        if (!isset($config['pages']) || !is_array($config['pages'])) {
            $config['pages'] = [];
        }

        foreach (PageRegistry::routes() as $meta) {
            $route = $meta['route'];
            if ($route === '' || !PageRegistry::shouldPublishCompileRoute($route)) {
                continue;
            }
            $existing = $config['pages'][$route] ?? null;
            if (is_array($existing) && $existing !== []) {
                continue;
            }
            $page = $this->pageScaffolder->defaultPageForRoute($route, $presetId, $packDir);
            if ($page === []) {
                continue;
            }
            $config['pages'][$route] = $this->pageBuilderHomepage->sanitizePbPage($route, $page);
        }
    }

    private function isTruthy(mixed $value): bool
    {
        if ($value === false || $value === 0 || $value === null) {
            return false;
        }
        if (is_string($value)) {
            return !in_array(strtolower($value), ['', '0', 'false', 'no', 'off'], true);
        }

        return true;
    }

    private function assertDirExists(string $dir): void
    {
        if (!TemplateListService::isValidName($dir)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$this->templateListService->exists($dir)) {
            throw new ApiException(ErrorCode::TemplateInvalid);
        }
    }

    /**
     * @return string|null `null` 表示用 v10 `_shared/starter`（kit 磁盘路径）物化，而非克隆已有模板包
     */
    private function resolveCreateFromPresetBaseDir(string $presetId, ?string $explicit): ?string
    {
        $explicit = strtolower(trim((string) $explicit));
        if ($explicit === '' || $explicit === 'default' || in_array($explicit, self::RESERVED_DIRS, true)) {
            return null;
        }

        if (!$this->templateListService->exists($explicit) || $this->isExcludedStarterDir($explicit)) {
            throw new ApiException(ErrorCode::TemplateInvalid);
        }

        return $explicit;
    }

    /**
     * @param array<string, mixed> $config 已写入 homepage 种子的草稿
     */
    private function rebaseThemePackForPreset(string $dir, string $presetId, array $config): void
    {
        $this->ensurePublishPageSeeds($dir, $config);
        $pbFiles = $this->pageBuilder->publishArtifacts($dir, $config);
        $css     = trim($this->artifacts->buildOverrideCss($config));
        if ($css !== '') {
            $pbFiles[ThemeDesignArtifactBuilder::CSS_PATH] = $css;
        }
        try {
            $this->presetApplier->rebasePackageToSkeleton($dir, $presetId, $pbFiles);
        } catch (\Throwable) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    private function isExcludedStarterDir(string $name): bool
    {
        if (str_starts_with($name, '_')) {
            return true;
        }

        return in_array($name, self::RESERVED_DIRS, true);
    }

    private function assertNewDirAvailable(?string $newDir): string
    {
        $newDir = strtolower(trim((string) $newDir));
        if (preg_match(self::NEW_DIR_PATTERN, $newDir) !== 1 || in_array($newDir, self::RESERVED_DIRS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($this->templateListService->exists($newDir)) {
            throw new ApiException(ErrorCode::ThemeDesignDirExists);
        }

        return $newDir;
    }

    /**
     * v10 `currentDraft:2663`（去掉 Page Builder 迁移）：草稿，无则已发布，再无则出厂默认。
     *
     * @return array<string, mixed>
     */
    private function currentDraft(string $dir): array
    {
        return $this->readJson(TemplatePackageKeys::draftKey($dir))
            ?? $this->readJson(TemplatePackageKeys::publishedKey($dir))
            ?? $this->buildDefaults($dir);
    }

    /**
     *  / v10 `design:584-609`：早期版本把站点 logo 预填进设计、把「© 年份 站点名」预填进版权。
     * `logo` 恰为站点 `site.site_logo` 时清空；版权匹配 `^©\s*\d{4}\s+(.+)$` 且捕获组 `trim` 后等于站点名时清空。
     * 与 v10 一致：**只在草稿对象已存在时回写**，不把展示用的默认值固化成草稿；清理后的配置照常返回给前端。
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function cleanLegacyDraft(string $dir, array $config): array
    {
        if (!isset($config['attributes']) || !is_array($config['attributes'])) {
            return $config;
        }

        $site     = $this->configService->get('site');
        $siteLogo = trim(is_scalar($site['site_logo'] ?? null) ? (string) $site['site_logo'] : '');
        $siteName = trim(is_scalar($site['name'] ?? null) ? (string) $site['name'] : '');

        $attributes = $config['attributes'];
        $changed    = false;
        if ($siteLogo !== '' && isset($attributes['logo']) && is_scalar($attributes['logo']) && (string) $attributes['logo'] === $siteLogo) {
            $attributes['logo'] = '';
            $changed            = true;
        }

        $copy = isset($attributes['footer_copyright']) && is_scalar($attributes['footer_copyright']) ? (string) $attributes['footer_copyright'] : '';
        if ($siteName !== '' && $copy !== '' && preg_match('/^©\s*\d{4}\s+(.+)$/u', $copy, $m) === 1 && trim($m[1]) === $siteName) {
            $attributes['footer_copyright'] = '';
            $changed                        = true;
        }

        $config['attributes'] = $attributes;
        if ($changed && $this->readJson(TemplatePackageKeys::draftKey($dir)) !== null) {
            $config['theme']      = $dir;
            $config['updated_at'] = time();
            $this->writeJson(TemplatePackageKeys::draftKey($dir), $config);
        }

        return $config;
    }

    /** 该主题自带的 logo 地址（v10 `themeLogoUrl:292` 的 v11 资源布局：`public/theme/{dir}/` 下的候选）。 */
    private function themeLogoUrl(string $dir): string
    {
        $candidates = [
            'asset/img/logo.svg',
            'asset/img/logo.png',
            'asset/img/logo_black.png',
            'asset/img/logo.jpg',
            'images/la/logo_white.png',
            'images/logo.svg',
            'images/logo.png',
        ];
        foreach ($candidates as $rel) {
            if (is_file($this->publicThemeRoot() . '/' . $dir . '/' . $rel)) {
                return '/theme/' . $dir . '/' . $rel;
            }
        }

        return '';
    }

    /** 该主题自带的默认头像（v10 `themeAvatarUrl:305`：主题自带优先，否则全局默认图）。 */
    private function themeAvatarUrl(string $dir): string
    {
        foreach (['asset/img/touxiang.png', 'images/member/touxiang.png', 'images/touxiang.png'] as $rel) {
            if (is_file($this->publicThemeRoot() . '/' . $dir . '/' . $rel)) {
                return '/theme/' . $dir . '/' . $rel;
            }
        }

        return LegacyUserPortrait::DEFAULT;
    }

    /** 内建主题静态资源根（`public/theme/`）；目录不存在时返回一个不会命中的路径。 */
    private function publicThemeRoot(): string
    {
        return dirname($this->templateListService->basePath()) . '/public/theme';
    }

    /** v10 `defaultFooterCopyright:319`：版权留空时主题实际显示的默认文案，仅用于输入框占位。 */
    private function defaultFooterCopyright(): string
    {
        $site  = $this->configService->get('site');
        $url   = trim(is_scalar($site['url'] ?? null) ? (string) $site['url'] : '');
        $copy  = '© ' . date('Y') . ($url !== '' ? ' ' . $url : '');
        $email = trim(is_scalar($site['email'] ?? null) ? (string) $site['email'] : '');
        if ($email !== '') {
            $copy .= '  E-Mail：' . $email;
        }
        $icp = trim(is_scalar($site['icp'] ?? null) ? (string) $site['icp'] : '');
        if ($icp !== '') {
            $copy .= '  ' . $icp;
        }

        return $copy;
    }

    /**
     * v10 `availableThemes:65` 的 v11 版：模板包清单 + 包内 `info.ini` 的 `name`/`intro`。
     * 内建包读 `theme/{dir}/info.ini`；动态包读当前版本里的 `info.ini`（`mode=new` 刚写入的那份）。
     *
     * @return array<int, array{dir: string, name: string, intro: string, active: bool, selected: bool}>
     */
    private function themes(string $selectedDir): array
    {
        $active = (string) ($this->configService->get('template')['active'] ?? '');
        if ($active === '') {
            $active = 'default';
        }

        $themes = [];
        foreach ($this->templateListService->list() as $dir) {
            $meta     = $this->themeMeta($dir);
            $themes[] = [
                'dir'      => $dir,
                'name'     => $meta['name'] !== '' ? $meta['name'] : ucfirst($dir),
                'intro'    => $meta['intro'],
                'active'   => $dir === $active,
                'selected' => $dir === $selectedDir,
                'pb_theme' => TemplatePackPbMeta::isPageBuilderTheme($dir, $this->templateListService, $this->registry),
            ];
        }

        return $themes;
    }

    /**
     * @return array{name: string, intro: string}
     */
    private function themeMeta(string $dir): array
    {
        $ini = $this->parsePackInfoIni($dir);

        return [
            'name'  => trim((string) ($ini['name'] ?? '')),
            'intro' => trim((string) ($ini['intro'] ?? '')),
        ];
    }

    private function readPbPresetFromPackIni(string $dir): ?string
    {
        $preset = trim((string) ($this->parsePackInfoIni($dir)['pb_preset'] ?? ''));
        if ($preset === '') {
            return null;
        }

        return ThemePreset::normalizeId($preset);
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePackInfoIni(string $dir): array
    {
        $raw = null;
        if ($this->registry->exists($dir)) {
            $version = $this->registry->currentVersion($dir);
            if ($version !== null) {
                try {
                    $raw = (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $version, 'info.ini'));
                } catch (Throwable) {
                    $raw = null;
                }
            }
        } else {
            $path = $this->templateListService->basePath() . '/' . $dir . '/info.ini';
            if (is_file($path)) {
                $raw = (string) file_get_contents($path);
            }
        }

        return $raw !== null && $raw !== '' ? (parse_ini_string($raw, false, INI_SCANNER_RAW) ?: []) : [];
    }

    /**
     * 为 type=category 的 props 填入站点分类下拉选项（按 mid 分组）。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function enrichCatalogCategoryOptions(array $items): array
    {
        $byMid = [];
        try {
            $rows = Type::where(['status' => 1])
                ->order('mid', 'asc')
                ->order('sort', 'asc')
                ->order('id', 'asc')
                ->field('id,name,mid,pid')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $mid = (int) ($row['mid'] ?? 0);
                if ($mid <= 0) {
                    continue;
                }
                if (!isset($byMid[$mid])) {
                    $byMid[$mid] = [
                        ['label' => '全部', 'label_key' => 'pb_trait_category_all', 'value' => '0'],
                    ];
                }
                $byMid[$mid][] = [
                    'label'     => (string) ($row['name'] ?? ('#' . ($row['id'] ?? ''))),
                    'label_key' => '',
                    'value'     => (string) (int) ($row['id'] ?? 0),
                ];
            }
        } catch (\Throwable) {
            $byMid = [];
        }

        foreach ($items as &$item) {
            $schema = $item['props_schema'] ?? null;
            if (!is_array($schema)) {
                continue;
            }
            foreach ($schema as $key => &$field) {
                if (!is_array($field)) {
                    continue;
                }
                if (($field['option_source'] ?? '') !== 'category') {
                    continue;
                }
                $mid     = (int) ($field['mid'] ?? 1);
                $options = $byMid[$mid] ?? [
                    ['label' => '全部', 'label_key' => 'pb_trait_category_all', 'value' => '0'],
                ];
                // allow_all === false：环绕等单分类场景去掉「全部」(value 0)
                if (array_key_exists('allow_all', $field) && $field['allow_all'] === false) {
                    $options = array_values(array_filter(
                        $options,
                        static fn (array $opt): bool => (string) $opt['value'] !== '0',
                    ));
                }
                $field['options'] = $options;
            }
            unset($field);
            $item['props_schema'] = $schema;
        }
        unset($item);

        return $items;
    }

    /**
     * v10 `buildDefaults:2531` 的非 Page Builder 分支：indigo 预设、默认字体、16px、
     * 空 logo/版权/头像、全部启用的顶级分类、空页脚链接。
     *
     * @return array<string, mixed>
     */
    private function buildDefaults(string $dir): array
    {
        $typeIds = array_map('intval', Type::where(['status' => 1, 'pid' => 0])->order('sort', 'asc')->order('id', 'asc')->column('id'));

        // 出厂默认：仅 effective 键（default 主题能真正渲染的板块）。
        $sections = [];
        foreach (ThemeDesignSanitizer::EFFECTIVE_SECTION_KEYS as $key) {
            $sections[] = ['key' => $key, 'enabled' => true];
        }

        return [
            'theme'      => $dir,
            'updated_at' => time(),
            'attributes' => [
                'preset_id'        => ThemePreset::DEFAULT_ID,
                'pb_shell'         => ThemePreset::shellModeFor(ThemePreset::DEFAULT_ID),
                'color_scheme'     => ThemeDesignSanitizer::DEFAULT_SCHEME,
                'colors'           => ThemeDesignSanitizer::schemePresets()[ThemeDesignSanitizer::DEFAULT_SCHEME],
                'font_family'      => ThemeDesignSanitizer::DEFAULT_FONT,
                'font_size'        => ThemeDesignSanitizer::FONT_SIZE_DEFAULT,
                'logo'             => '',
                'footer_copyright' => '',
                'default_avatar'   => '',
            ],
            'navbar'   => ['type_ids' => $typeIds, 'links' => []],
            'footer'   => ['links' => []],
            'homepage' => ['sections' => $sections],
        ];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return string 17 位 ts
     */
    private function writeHistory(string $dir, array $config): string
    {
        $ts      = self::newHistoryTimestamp();
        $attempt = 0;
        // 版本指针可能已经切换；历史探测只使用一个短重试预算。
        (new ObjectWriteRetrier(budgetSeconds: 2.0))->run(static function () use ($dir, &$ts, &$attempt): void {
            for (; $attempt < 5 && Filesystem::disk('s3')->fileExists(TemplatePackageKeys::designHistoryKey($dir, $ts)); ++$attempt) {
                usleep(1000);
                $ts = self::newHistoryTimestamp();
            }
        });

        $this->writeJson(TemplatePackageKeys::designHistoryKey($dir, $ts), $config);

        return $ts;
    }

    /**
     * v10 `trimHistory:3911`：删掉最旧的，只留最新 `$keep` 份。
     */
    private function trimHistory(string $dir, int $keep): void
    {
        $timestamps = $this->historyTimestamps($dir);
        foreach (array_slice($timestamps, $keep) as $ts) {
            Filesystem::disk('s3')->delete(TemplatePackageKeys::designHistoryKey($dir, $ts));
        }
    }

    /**
     * 历史快照时间戳，新到旧。只认 `history/` 下 `^\d{17}\.json$` 的直接子项
     * （`history/edits/` 是 TPL-1 在线编辑快照，不是设计历史）。
     *
     * @return array<int, string>
     */
    private function historyTimestamps(string $dir): array
    {
        $timestamps = [];
        foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::designHistoryPrefix($dir), false) as $entry) {
            if (!$entry instanceof FileAttributes) {
                continue;
            }

            if (preg_match('/^(\d{17})\.json\z/', basename($entry->path()), $m) === 1) {
                $timestamps[] = $m[1];
            }
        }

        rsort($timestamps, SORT_STRING);

        return $timestamps;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>|null
     */
    private function existingPbPageFromConfig(array $config, string $route): ?array
    {
        $route = $this->pageBuilderHomepage->normalizeRoute($route);
        $pages = $config['pages'] ?? null;
        if (is_array($pages) && isset($pages[$route]) && is_array($pages[$route])) {
            return $pages[$route];
        }
        if ($route === 'index/index') {
            $home = $config['homepage']['page'] ?? null;
            if (is_array($home)) {
                return $home;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null 对象不存在或内容不是 JSON 对象时为 null
     */
    private function readJson(string $key): ?array
    {
        $disk = Filesystem::disk('s3');

        // ：远程 S3 单次读可能抖动（连接重置、cURL 28、RequestTimeout），
        // 读天然幂等，重试只延长耗时，不改变结果。
        /** @var array<string, mixed>|null $decoded */
        $decoded = $this->objectWrites->run(function () use ($disk, $key): ?array {
            if (!$disk->fileExists($key)) {
                return null;
            }

            /** @var mixed $json */
            $json = json_decode((string) $disk->read($key), true);

            return is_array($json) ? $json : null;
        });

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $key, array $data): void
    {
        // JSON_INVALID_UTF8_IGNORE：v10 `writeJson:2624` 对非法 UTF-8 先修复再写，避免整次保存悄悄丢失。
        $payload = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_IGNORE);

        // ：同一 key 覆盖写，重试写的是同一份字节，幂等。
        $this->objectWrites->run(static function () use ($key, $payload): void {
            Filesystem::disk('s3')->write($key, $payload, ['mimetype' => 'application/json']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** `YmdHis` + 3 位毫秒，17 位，字典序即时间序（同 `TemplatePackageService::historyTimestamp()` 的口径）。 */
    private static function newHistoryTimestamp(): string
    {
        $now          = microtime(true);
        $milliseconds = min(999, (int) round(($now - floor($now)) * 1000));

        return date('YmdHis', (int) $now) . sprintf('%03d', $milliseconds);
    }

    /**
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    private function rehydrateDraftHomepageSlots(array $draft): array
    {
        $presetId = ThemePreset::normalizeId((string) ($draft['attributes']['preset_id'] ?? ''));
        if ($presetId === '') {
            return $draft;
        }
        if (isset($draft['homepage']['page']) && is_array($draft['homepage']['page'])) {
            $draft['homepage']['page'] = $this->pageBuilderHomepage->rehydratePageSlotsFromPreset(
                $draft['homepage']['page'],
                $presetId,
            );
        }
        if (isset($draft['pages']['index/index']) && is_array($draft['pages']['index/index'])) {
            $draft['pages']['index/index'] = $draft['homepage']['page'] ?? $this->pageBuilderHomepage->rehydratePageSlotsFromPreset(
                $draft['pages']['index/index'],
                $presetId,
            );
        }

        return $draft;
    }

    /**
     * @param array<string, mixed> $merged sanitize 后的 homepage/page step
     * @param array<string, mixed> $config 保存前草稿
     *
     * @return array<string, mixed>
     */
    private function rehydrateMergedHomepageFromPreset(array $merged, array $config): array
    {
        $presetId = ThemePreset::normalizeId((string) ($config['attributes']['preset_id'] ?? ''));
        if ($presetId === '' || !isset($merged['page']) || !is_array($merged['page'])) {
            return $merged;
        }
        $merged['page'] = $this->pageBuilderHomepage->rehydratePageSlotsFromPreset($merged['page'], $presetId);

        return $merged;
    }
}
