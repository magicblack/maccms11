<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\OptionsService;
use app\common\service\SitePresentationResolver;
use app\common\service\template\DynamicTemplatePackCache;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplatePackageService;
use app\common\service\TemplateListService;
use app\common\service\ThemeDisplayConfigService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `application/api/controller/Config.php`（挂 `PublicApi` trait，5 个
 * 公开方法，**没有 `index`**）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，
 * 设计文档第 16 节）。游客可访问；五个动作的 JSON 都带
 * `JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE`（v10 `->options([...])`）。
 *
 * 数据来源（v10 配置文件 → v11）：
 * - `maccms.site.*` → `ConfigService` `site` scope；`maccms.user/gbook/
 *   comment.status` → 同名 scope 的 `status`。
 * - `maccms.app.player_sort/encrypt/search_hot/extra_var` → `legacy` scope
 *   同名键；`maccms.app.<x>_extend_<y>` → `OptionsService` 字典；
 *   `maccms.app.filter_words` → `social.words`。
 * - 模板目录（v10 `resolveTemplateDir()`：`site_tpl_dir` → `template_dir`
 *   → `default`）→ `SitePresentationResolver::pcTemplate()`（站点
 *   `template_dir` → 全局 `template.active`），为空时同样回落 `default`。
 * - `config('mctheme')` → `ThemeDisplayConfigService::get()`（包成 v10 的根键
 *   `theme`）。
 * - 模板包文件（`config.json`、广告脚本）→ 阶段 19 TPL-1 模板包存储模型：
 *   内建包读镜像内 `theme/{dir}/`，动态包按 TPL-1 冷路径口径经
 *   `DynamicTemplatePackCache::materialize()` 读本地只读缓存、广告位经
 *   `TemplatePackageService::listAds()`（见各方法）。
 */
final class LegacyConfigApiService extends AbstractLegacyApiService
{
    /** v10 `$app['<name>']` 对应的 `OptionsService` 字典键。 */
    private const EXTEND_OPTIONS = [
        'art_extend_class'   => 'art_class',
        'vod_extend_class'   => 'vod_class',
        'vod_extend_state'   => 'vod_state',
        'vod_extend_version' => 'vod_version',
        'vod_extend_area'    => 'vod_area',
        'vod_extend_lang'    => 'vod_lang',
        'vod_extend_year'    => 'vod_year',
        'vod_extend_weekday' => 'vod_weekday',
        'actor_extend_area'  => 'actor_area',
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly ConfigService $configService,
        private readonly OptionsService $optionsService,
        private readonly SitePresentationResolver $presentation,
        private readonly ThemeDisplayConfigService $themeDisplay,
        private readonly TemplateListService $templateList,
        private readonly DynamicTemplatePackRegistry $packRegistry,
        private readonly DynamicTemplatePackCache $packCache,
        private readonly TemplatePackageService $templatePackages,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'get_config'     => $this->getConfig(),
            'get_extra_var'  => $this->getExtraVar(),
            'get_tpl_config' => $this->getTplConfig($request),
            'get_mctheme'    => $this->getMctheme($request),
            'get_ads_files'  => $this->getAdsFiles($request),
            default          => null,
        };
    }

    private function getConfig(): Response
    {
        $site = $this->configService->get('site');

        $banners = [];
        foreach ((array) $site['site_banner'] as $url) {
            $banners[] = LegacyApiSupport::imageUrl($url);
        }

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => LegacyLang::t('obtain_ok'),
            'data' => [
                'site_banner'           => $banners,
                'site_app_launch_image' => LegacyApiSupport::imageUrl($site['site_app_launch_image']),
            ],
        ], true);
    }

    /**
     * v10 `get_extra_var`：`msg` 是 `lang('api/get_ok')`——v10 全部语言包里
     * 都没有这个键，`lang()` 原样返回键名，照抄为字面量 `api/get_ok`。
     */
    private function getExtraVar(): Response
    {
        $legacy = $this->configService->get('legacy');

        $data = [
            'player_sort' => (bool) $legacy['player_sort'] ? '1' : '0',
            'encrypt'     => (string) $legacy['encrypt'],
            'search_hot'  => self::nonEmptyStrings((array) $legacy['search_hot']),
        ];
        foreach (self::EXTEND_OPTIONS as $name => $optionKey) {
            $data[$name] = self::nonEmptyStrings($this->optionsService->get($optionKey));
        }
        $data['filter_words'] = self::nonEmptyStrings((array) $this->configService->get('social')['words']);
        $data['extra_var']    = self::parseExtraVar((string) $legacy['extra_var']);

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'api/get_ok', 'data' => $data], true);
    }

    /**
     * v10 `get_extra_var` 实际下发的是 `config('maccms')['extra']`——后台
     * `System::config()` 保存时由 `extra_var` 预先解析好：按行切分，含
     * `$$$` 的行取前两段作 键 => 值，**键与值都不 trim**（只有 `extra`
     * 为空时控制器里那条回退路径才 trim，而 `extra_var` 非空时保存必然
     * 产出 `extra`，回退路径在正常运行下走不到）。照抄保存路径的口径。
     * 行分隔：v10 删 LF、把 CR 当 `#` 分隔（依赖表单 CRLF）；v11
     * `legacy.extra_var` 是 `multiline_string`，`FormatCharGuard` 拒绝 CR、
     * 库里只会有 LF——照抄会把所有行粘成一行，这里把 CRLF/CR/LF 都当作行
     * 分隔（第 16 节偏离表 D18）。行内的 `#` 仍按 v10 当作分隔符。
     *
     * @return array<string, string>
     */
    public static function parseExtraVar(string $raw): array
    {
        $extra = [];
        foreach (explode('#', (string) preg_replace('/\r\n|\r|\n/', '#', $raw)) as $a) {
            if (str_contains($a, '$$$')) {
                $parts            = explode('$$$', $a);
                $extra[$parts[0]] = $parts[1];
            }
        }

        return $extra;
    }

    private function getTplConfig(Request $request): Response
    {
        $site        = $this->configService->get('site');
        $templateDir = $this->templateDir($request);

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => LegacyLang::t('obtain_ok'),
            'info' => [
                'site' => [
                    'site_name'        => (string) $site['name'],
                    'site_url'         => (string) $site['url'],
                    'site_logo'        => LegacyApiSupport::imageUrl($site['site_logo']),
                    'site_wap_logo'    => LegacyApiSupport::imageUrl($site['site_waplogo']),
                    'site_keywords'    => (string) $site['keywords'],
                    'site_description' => (string) $site['description'],
                    'site_icp'         => (string) $site['icp'],
                    'site_email'       => (string) $site['email'],
                    'template_dir'     => $templateDir,
                ],
                'features' => [
                    'user_status'    => (int) (bool) $this->configService->get('user')['status'],
                    'gbook_status'   => (int) (bool) $this->configService->get('gbook')['status'],
                    'comment_status' => (int) (bool) $this->configService->get('comment')['status'],
                ],
                'search' => [
                    'search_hot' => implode(',', (array) $this->configService->get('legacy')['search_hot']),
                ],
                'tpl_config' => $this->packConfigJson($templateDir),
            ],
        ], true);
    }

    private function getMctheme(Request $request): Response
    {
        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => LegacyLang::t('obtain_ok'),
            'info' => [
                'template_dir' => $this->templateDir($request),
                'mctheme'      => ['theme' => $this->themeDisplay->getPublic()],
            ],
        ], true);
    }

    /**
     * v10 扫描 `template/{dir}/{ads_dir}/*.js`；v11 广告位脚本在模板包
     * `asset/{生效ads_dir}/*.js`，
     * 经 `TemplatePackageService::listAds()` 取当前
     * 生效版本的清单（与后台广告位管理页同一数据源）。每项 `name` 照 v10
     * `basename()` 带 `.js` 扩展名；`path` 是包内相对路径；`url` 是对象存储
     * 公开地址（动态包），内建包没有可公开访问的地址时为空串（第 16 节
     * 偏离表）。模板包不存在时同 v10 `is_dir()` 为假：空列表。
     */
    private function getAdsFiles(Request $request): Response
    {
        $templateDir = $this->templateDir($request);
        $adsDir      = $this->presentation->adsDirectory($request->domainContext['site_id'] ?? null);

        try {
            $ads = $this->templatePackages->listAds($templateDir, $adsDir);
        } catch (ApiException) {
            $ads = [];
        }

        $files = [];
        foreach ($ads as $item) {
            $files[] = ['name' => basename($item['path']), 'path' => $item['path'], 'url' => $item['url'] ?? ''];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => LegacyLang::t('obtain_ok'),
            'info' => [
                'template_dir' => $templateDir,
                'ads_dir'      => 'asset/' . $adsDir,
                'files'        => $files,
            ],
        ], true);
    }

    /**
     * v10 `resolveTemplateDir()`：当前请求命中站点的 PC 模板目录，空时 `default`。
     */
    private function templateDir(Request $request): string
    {
        /** @var array{site_id?: ?int}|null $context */
        $context = $request->domainContext;
        $dir     = trim($this->presentation->pcTemplate($context['site_id'] ?? null));

        return $dir !== '' ? $dir : 'default';
    }

    /**
     * v10 读 `./template/{dir}/config.json` 并 JSON 解码，不存在或解码结果
     * 不是数组时 `[]`。v11 按 TPL-1 两条存储路径：动态包经
     * `DynamicTemplatePackCache::materialize()`（本地只读缓存已存在时零对象
     * 存储访问，不存在时按 TPL-1 冷路径懒拉取一次；对象存储不可达返回
     * `null` → 视同文件不存在）；内建包读镜像内 `theme/{dir}/config.json`，
     * 两者都做 `realpath()` 容器化校验（同 `ThemeRenderer`）。
     *
     * @return array<mixed>
     */
    private function packConfigJson(string $dir): array
    {
        if (!TemplateListService::isValidName($dir)) {
            return [];
        }

        $root = $this->packRegistry->exists($dir) ? $this->packCache->materialize($dir) : $this->builtinPackRoot($dir);
        if ($root === null) {
            return [];
        }

        $file = realpath($root . DIRECTORY_SEPARATOR . 'config.json');
        if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            return [];
        }

        $content = file_get_contents($file);
        $decoded = $content === false ? null : json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 内建包 `theme/{dir}/` 的真实路径，解析结果必须仍在扫描根目录内
     * （同 `TemplatePackageService::walkBuiltin()` 的容器化校验）。
     */
    private function builtinPackRoot(string $dir): ?string
    {
        $base = realpath($this->templateList->basePath());
        if ($base === false) {
            return null;
        }

        $root = realpath($base . DIRECTORY_SEPARATOR . $dir);

        return ($root !== false && str_starts_with($root, $base . DIRECTORY_SEPARATOR)) ? $root : null;
    }

    /**
     * v10 `$toArray`：逗号串 trim 后去空值、重新编号。v11 字典已是数组，
     * 同样逐项 trim 去空。
     *
     * @param array<mixed> $values
     *
     * @return array<int, string>
     */
    private static function nonEmptyStrings(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $v = trim(is_scalar($v) ? (string) $v : '');
            if ($v !== '') {
                $out[] = $v;
            }
        }

        return $out;
    }
}
