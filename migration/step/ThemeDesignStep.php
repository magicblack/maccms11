<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\template\TemplatePackageService;
use app\common\service\TemplateListService;
use app\common\service\themedesign\ThemeDesignArtifactBuilder;
use app\common\service\themedesign\ThemeDesignSanitizer;
use app\common\service\themedesign\ThemeDesignService;
use app\common\util\ThemePreset;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10PageBuilderTheme;
use migration\support\V10SiteRoot;
use think\facade\Filesystem;

/**
 * v10 可视化设计器数据 `application/data/theme_design/<主题目录>/` → v11 对象存储 `templates/<主题目录>/`。
 *
 * v10 `application/admin/controller/ThemeDesign.php`：`draft.json`（`save_step:667`，不消毒）、`published.json`（`publish:749`）、
 * `history/<unix 秒>.json`（`publish:772`，`trimHistory(20)`）。v11 键见 {@see TemplatePackageKeys::draftKey()} 等，历史文件名是
 * 17 位 `YmdHis` + 毫秒，这里取 `date('YmdHis', 秒) . '000'`。
 *
 * 每份配置照 v11 草稿写入口（{@see ThemeDesignSanitizer::sanitizeWizardStep()}）消毒后写入；`homepage`（首页区块开关，）
 * 保留并按 `sanitizeHomepageSections()` 宽容消毒（非法/重复区块丢弃）。字体栈例外：不在 v11 下拉白名单、但满足 v10 产物规则（非空、不含 `<>{};`，
 * `writeOverrideCss:451`）时保留原值，因为 v10 线上的 `theme-override.css` 就是用它生成的。 起还照 v10 `design:584-609` 清空「logo 等于 v10 站点 logo」
 * 与「版权 ✁ 年 站点名」两项（比较基准取 v10 `application/extra/maccms.php` 的 `site.site_logo`/`site.site_name`）。
 *
 * 主题目录在 v11 存在时，已发布配置经 {@see TemplatePackageService::publishFiles()} 重新生成 `theme-override.css` 与
 * `theme-design.json`，前台外观与 v10 一致；当前版本里的两份产物已经与之逐字节相同时不再发布（幂等，重复执行不新增包版本）。
 * 目录不存在（自定义模板，需先按 #539 转换）时只迁数据并报 warn。
 *
 * **Page Builder 主题**：配置额外保留
 * `pages`/`auth_modal`（经 {@see ThemeDesignService::sanitizeImportedPageBuilder()}，与设计器写入口同一套消毒）与
 * `attributes.preset_id`/`pb_shell`（`info.ini` 的 `pb_preset` 优先，没有时取 v10 配置里的 `preset_id`）；已发布配置带 `pages` 时用 v11
 * 自己的流水线重建主题包（{@see ThemeDesignService::rebuildPageBuilderTheme()}：v11 starter 为底，带上 v10 `asset/**` 与 `info.ini`），
 * v10 `site.template_dir`/`mob_template_dir` 是这个目录时写 `template.active`/`mobile_active`。v10 的编译产物不拷贝：它引用 v11 没有的
 * Twig 函数，装进 v11 整站 500。非 PB 主题不保留 `pages`（否则以后在 v11 包上发布会被当成 PB 编译）。v11 有同名内建包时不重建。
 */
final class ThemeDesignStep implements Step
{
    public const DATA_DIR = 'application/data/theme_design';

    public function __construct(
        private readonly string $v10Root,
        private readonly TemplateListService $templateListService,
        private readonly TemplatePackageService $packageService,
        private readonly ThemeDesignArtifactBuilder $artifacts,
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly ThemeDesignService $themeDesign,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'theme_design';
    }

    public function precheck(Report $report): void
    {
        $this->walk($report, false);
    }

    public function run(Report $report): void
    {
        $this->walk($report, true);
    }

    private function walk(Report $report, bool $write): void
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return;
        }

        $base = $root . '/' . self::DATA_DIR;
        if (!is_dir($base)) {
            $report->info($this->name(), ReportCode::THEME_DESIGN_MIGRATED, self::DATA_DIR, 0, 'v10 站点没有 theme_design 目录，无设计器数据可迁');

            return;
        }

        $names    = scandir($base);
        $identity = $this->v10SiteIdentity($root);
        foreach ($names === false ? [] : $names as $dir) {
            if ($dir === '.' || $dir === '..' || is_link($base . '/' . $dir) || !is_dir($base . '/' . $dir)) {
                continue;
            }
            if (!TemplateListService::isValidName($dir)) {
                $report->warn($this->name(), ReportCode::THEME_DESIGN_FILE_INVALID, self::DATA_DIR, $dir, "主题目录名 \"{$dir}\" 在 v11 不合法，整个目录跳过");

                continue;
            }
            $this->migrateTheme($report, $write, $root, $dir, $base . '/' . $dir, $identity);
        }
    }

    /**
     * v10 站点身份：`site.site_logo` 与 `site.site_name`； 另取 `site.template_dir`/
     * `mob_template_dir`（重建的 PB 主题是否启用）。
     * 文件缺失或不可信时返回空串——与 v10 `design:584-609` 一致，基准为空就不清理，不报错
     * （该文件的解析错误由 `SiteConfigStep` 报告，不在这里重复报）。
     *
     * @return array{logo: string, name: string, template_dir: string, mob_template_dir: string}
     */
    private function v10SiteIdentity(string $root): array
    {
        $file  = $root . '/application/extra/maccms.php';
        $empty = ['logo' => '', 'name' => '', 'template_dir' => '', 'mob_template_dir' => ''];
        if (!is_file($file)) {
            return $empty;
        }

        try {
            $raw = PhpArrayFileReader::read($file);
        } catch (UnsafePhpArrayFileException) {
            return $empty;
        }

        $site = is_array($raw['site'] ?? null) ? $raw['site'] : [];

        return [
            'logo'             => is_scalar($site['site_logo'] ?? null) ? trim((string) $site['site_logo']) : '',
            'name'             => is_scalar($site['site_name'] ?? null) ? trim((string) $site['site_name']) : '',
            'template_dir'     => is_scalar($site['template_dir'] ?? null) ? trim((string) $site['template_dir']) : '',
            'mob_template_dir' => is_scalar($site['mob_template_dir'] ?? null) ? trim((string) $site['mob_template_dir']) : '',
        ];
    }

    /**
     * @param array{logo: string, name: string, template_dir: string, mob_template_dir: string} $identity
     */
    private function migrateTheme(Report $report, bool $write, string $root, string $dir, string $path, array $identity): void
    {
        // ：v10 PB 主题（v11 没有同名内建包时）按 v11 流水线重建；`$pbPreset` 为 null 表示不是。
        $pbPreset = $this->templateListService->builtinPackRoot($dir) === null ? V10PageBuilderTheme::preset($root, $dir) : null;

        $draft     = $this->readConfig($report, $dir, $path, 'draft.json', $identity, $pbPreset);
        $published = $this->readConfig($report, $dir, $path, 'published.json', $identity, $pbPreset);

        /** @var array<string, array<string, mixed>> $history 17 位 ts => 配置 */
        $history = [];
        foreach (glob($path . '/history/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            $ts   = preg_match('/^\d+\z/', $name) === 1 && (int) $name > 0 ? date('YmdHis', (int) $name) . '000' : '';
            if (preg_match('/^\d{17}\z/', $ts) !== 1) {
                $report->warn($this->name(), ReportCode::THEME_DESIGN_FILE_INVALID, self::DATA_DIR, $dir . '/history/' . basename($file), '历史快照文件名不是 unix 时间戳（v10 历史列表同样不显示），跳过');

                continue;
            }
            $config = $this->readConfig($report, $dir, $path, 'history/' . basename($file), $identity, $pbPreset);
            if ($config !== null) {
                $history[$ts] = $config;
            }
        }

        $exists  = $this->templateListService->exists($dir);
        $rebuild = $pbPreset !== null && $published !== null && is_array($published['pages'] ?? null) && $published['pages'] !== [];
        $parts   = array_filter([$draft !== null ? '草稿' : '', $published !== null ? '已发布设计' : '', $history !== [] ? count($history) . ' 份历史' : '']);
        $what    = $parts === [] ? '无有效数据' : implode('、', $parts);
        if (!$write) {
            $report->info($this->name(), ReportCode::THEME_DESIGN_MIGRATED, self::DATA_DIR, $dir, "预检：将迁入{$what}" . ($rebuild ? '，并按 v11 Page Builder 重建主题包' : '') . '（precheck 不写对象存储）');
            if (!$exists && $published !== null && !$rebuild) {
                $report->warn($this->name(), ReportCode::THEME_DESIGN_THEME_MISSING, self::DATA_DIR, $dir, "主题目录 {$dir} 在 v11 不存在，迁入后前台样式不会生效");
            }

            return;
        }

        if ($draft !== null) {
            $this->writeJson(TemplatePackageKeys::draftKey($dir), $draft);
        }
        if ($published !== null) {
            $this->writeJson(TemplatePackageKeys::publishedKey($dir), $published);
        }
        foreach ($history as $ts => $config) {
            $this->writeJson(TemplatePackageKeys::designHistoryKey($dir, (string) $ts), $config);
        }

        $artifact = '';
        if ($rebuild) {
            $artifact = $this->rebuildPageBuilderTheme($report, $root, $dir, $published, $identity);
        } elseif ($published !== null && $exists) {
            $artifact = $this->publishArtifacts($dir, $published) ? '，已重新生成前台样式' : '，前台样式已是最新';
        } elseif ($published !== null) {
            $report->warn($this->name(), ReportCode::THEME_DESIGN_THEME_MISSING, self::DATA_DIR, $dir, "主题目录 {$dir} 在 v11 不存在，设计数据已迁入但前台样式未生成；先转换并安装该模板，再在后台「主题设计」发布一次");
        }

        $report->info($this->name(), ReportCode::THEME_DESIGN_MIGRATED, self::DATA_DIR, $dir, "已迁入{$what}{$artifact}");
    }

    /**
     * ：v10 PB 主题按 v11 流水线重建，并照 v10 `site.template_dir`/`mob_template_dir` 启用。
     *
     * @param array<string, mixed>                                                               $published
     * @param array{logo: string, name: string, template_dir: string, mob_template_dir: string} $identity
     *
     * @return string 报告里追加的说明
     */
    private function rebuildPageBuilderTheme(Report $report, string $root, string $dir, array $published, array $identity): string
    {
        $package = V10PageBuilderTheme::packageFiles($root, $dir);
        foreach ($package['rejected'] as $relpath => $reason) {
            $report->warn($this->name(), ReportCode::THEME_DESIGN_FILE_INVALID, V10PageBuilderTheme::TEMPLATE_DIR, $dir . '/' . $relpath, "v10 主题目录里的文件不在模板包白名单内（{$reason}），未带进 v11 主题包");
        }

        $version = $this->themeDesign->rebuildPageBuilderTheme($dir, $published, $package['files']);
        $this->registry->invalidate();

        $activated = [];
        if ($identity['template_dir'] === $dir) {
            $this->configService->update('template', ['active' => $dir]);
            $activated[] = '前台模板';
        }
        if ($identity['mob_template_dir'] === $dir) {
            $this->configService->update('template', ['mobile_active' => $dir]);
            $activated[] = '手机模板';
        }

        return ($version === null ? '，Page Builder 主题包已是最新' : "，已按 v11 Page Builder 重建主题包（版本 {$version}）")
            . ($activated === [] ? '' : '，已设为' . implode('与', $activated));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return bool 是否发布了新版本
     */
    private function publishArtifacts(string $dir, array $config): bool
    {
        $files = [
            ThemeDesignArtifactBuilder::CSS_PATH  => $this->artifacts->buildOverrideCss($config),
            ThemeDesignArtifactBuilder::JSON_PATH => $this->artifacts->buildDesignJson($config),
        ];

        // 内建包（尚无 current.json）一定要发布一次；动态包比对当前版本里的两份产物。
        $version = $this->registry->currentVersion($dir);
        if ($version !== null) {
            $disk = Filesystem::disk('s3');
            $same = true;
            foreach ($files as $relpath => $content) {
                $key  = TemplatePackageKeys::fileKey($dir, $version, $relpath);
                $same = $same && $disk->fileExists($key) && $disk->read($key) === $content;
            }
            if ($same) {
                return false;
            }
        }

        $this->packageService->publishFiles($dir, $dir, $files);

        return true;
    }

    /**
     * 读一份 v10 设计配置并照 v11 草稿写入口消毒；不存在返回 null，不是 JSON 对象报 warn 并返回 null。
     *
     * @param array{logo: string, name: string, template_dir: string, mob_template_dir: string} $identity
     * @param string|null                                                                     $pbPreset 非 null 表示 v10 PB 主题（`info.ini` 的 `pb_preset`，可为空串）
     *
     * @return array<string, mixed>|null
     */
    private function readConfig(Report $report, string $dir, string $path, string $rel, array $identity, ?string $pbPreset): ?array
    {
        $file = $path . '/' . $rel;
        if (!is_file($file)) {
            return null;
        }

        /** @var mixed $raw */
        $raw = json_decode((string) file_get_contents($file), true);
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $report->warn($this->name(), ReportCode::THEME_DESIGN_FILE_INVALID, self::DATA_DIR, $dir . '/' . $rel, '不是合法的 JSON 对象（v10 读取同样当作不存在），跳过');

            return null;
        }

        $config = ['theme' => $dir, 'updated_at' => isset($raw['updated_at']) && is_numeric($raw['updated_at']) ? (int) $raw['updated_at'] : 0];

        if (isset($raw['attributes']) && is_array($raw['attributes'])) {
            $attributes = ThemeDesignSanitizer::sanitizeWizardStep('attributes', $raw['attributes']);
            $font       = $raw['attributes']['font_family'] ?? null;
            if (!isset($attributes['font_family']) && is_string($font) && $font !== '' && preg_match('/[<>{};]/', $font) !== 1) {
                $attributes['font_family'] = $font;
            }
            $config['attributes'] = $attributes;
        }
        foreach (['navbar', 'footer'] as $step) {
            if (isset($raw[$step]) && is_array($raw[$step])) {
                $config[$step] = ThemeDesignSanitizer::sanitizeWizardStep($step, $raw[$step]);
            }
        }

        // ：首页区块不再丢弃，按目录白名单宽容消毒（未知/重复区块丢弃，不让整份迁移失败）。
        if (isset($raw['homepage']) && is_array($raw['homepage']) && is_array($raw['homepage']['sections'] ?? null)) {
            $config['homepage'] = ['sections' => ThemeDesignSanitizer::sanitizeHomepageSections($raw['homepage']['sections'])];
        }

        if ($pbPreset !== null) {
            $pb = $this->themeDesign->sanitizeImportedPageBuilder($raw);
            if (isset($pb['pages'])) {
                $config['pages'] = $pb['pages'];
            }
            if (isset($pb['homepage_page'])) {
                $config['homepage'] = array_merge(is_array($config['homepage'] ?? null) ? $config['homepage'] : [], ['page' => $pb['homepage_page']]);
            }
            if (isset($pb['auth_modal'])) {
                $config['auth_modal'] = $pb['auth_modal'];
            }
            // v10 `writePbIni`/`mergePbDraftAttributes`：版式以 `info.ini` 的 `pb_preset` 为准，壳模式由版式决定。
            $rawPreset                         = is_scalar($raw['attributes']['preset_id'] ?? null) ? (string) $raw['attributes']['preset_id'] : '';
            $presetId                          = ThemePreset::normalizeId($pbPreset !== '' ? $pbPreset : $rawPreset);
            $config['attributes']              = is_array($config['attributes'] ?? null) ? $config['attributes'] : [];
            $config['attributes']['preset_id'] = $presetId;
            $config['attributes']['pb_shell']  = ThemePreset::shellModeFor($presetId);
        }

        return $this->cleanLegacyIdentity($config, $identity);
    }

    /**
     * v10 `design:584-609`：早期预填的站点 logo 与占位版权清空（只在命中时）——
     * logo 恰为站点 `site_logo`；版权匹配 `^©\s*\d{4}\s+(.+)$` 且捕获组 `trim` 后等于站点名。
     *
     * @param array<string, mixed>             $config
     * @param array{logo: string, name: string, template_dir: string, mob_template_dir: string} $identity
     *
     * @return array<string, mixed>
     */
    private function cleanLegacyIdentity(array $config, array $identity): array
    {
        if (!isset($config['attributes']) || !is_array($config['attributes'])) {
            return $config;
        }

        $attributes = $config['attributes'];
        if ($identity['logo'] !== '' && isset($attributes['logo']) && is_scalar($attributes['logo']) && (string) $attributes['logo'] === $identity['logo']) {
            $attributes['logo'] = '';
        }

        $copy = isset($attributes['footer_copyright']) && is_scalar($attributes['footer_copyright']) ? (string) $attributes['footer_copyright'] : '';
        if ($identity['name'] !== '' && $copy !== '' && preg_match('/^©\s*\d{4}\s+(.+)$/u', $copy, $m) === 1 && trim($m[1]) === $identity['name']) {
            $attributes['footer_copyright'] = '';
        }

        $config['attributes'] = $attributes;

        return $config;
    }

    /**
     * 写法同 `ThemeDesignService::writeJson()`。
     *
     * @param array<string, mixed> $data
     */
    private function writeJson(string $key, array $data): void
    {
        Filesystem::disk('s3')->write(
            $key,
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_IGNORE),
            ['mimetype' => 'application/json'],
        );
    }
}
