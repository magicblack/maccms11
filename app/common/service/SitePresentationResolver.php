<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\MobileUserAgentDetector;

/**
 * PC/WAP 呈现决策（阶段 18W「多站（站群）能力」计划任务包 18W-3「请求识别
 * 与站点模板落地」，设计见 
 * 第 4、6 节）。
 *
 * 输入 `DomainResolver::resolve()` 的返回值（含本包新增的 `site_id` 字段）
 * 与当前请求 User-Agent，输出三选一的呈现决策。 起先看全局手机端模式 `site.mob_status`
 * （v10 `Init::pickTemplate()`）：0 一律 PC、1 只认手机域名（双向 302）、2 同域自适应，
 * 各分支细节见 {@see decide()} 内注释；下面三条是决策的形状：
 *
 * - `redirect_to` 非 `null`：PC 域名命中手机 UA，且该站点已绑定独立 WAP
 *   域名（或反过来 WAP 域名命中 PC UA，跳回 PC 域名，）——调用方（`app\common\middleware\PcWapSwitch`）必须 302 跳转，
 *   不得渲染、不得写页面缓存（302 响应从不经过 `PageCacheGate`，天然满足
 *   这条要求，见该中间件类文档）。这条分支的 `template` 恒为空串，调用方
 *   不应该使用它。
 * - `redirect_to` 为 `null` 且 `is_mobile=true`：直接用 `template` 渲染
 *   手机模板——WAP 域名被直接访问，或该站点只配置了 `mob_template_dir`
 *   未绑定独立 WAP 域名（同域名自适应场景）。
 * - `is_mobile=false`：PC 常规渲染，`template` 就是今天的
 *   `template.active`/`site.template_dir`。
 *
 * **站点被禁用/查不到时整体回落默认站点**（`effectiveSiteId()`），不是
 * 只把模板这一项回落——`site.status=0` 与 `SiteResolver` 降级失败（Valkey/
 * MySQL 都不可达）在这里是同一种处理：既不影响 PC 常规渲染判定的既有
 * 「域名解析降级」语义，也不会让"站点被禁用"和"站点存在但没配手机模板"
 * 混成同一种可观察行为的两个不同原因。
 *
 * **`html_dir`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
 * 集成、预热与推送按站点扇出」新增，验收方决定第 4 条，设计文档第 2.1
 * 节的真实语义）**：v10 的 `html_dir` 是模板包内的模板子目录
 * （`template/{template_dir}/{html_dir}/`），不是静态产物目录——v11 的
 * 对应物是 `theme/{模板包}/{html_dir}/` 这一层可选子目录。`site` 表
 * 只有一列 `html_dir`（不像 v10 domain.php 那样 PC/WAP 分开两列
 * `html_dir`/`mob_html_dir`——18W-1 建表时就只留了一列，18W-5 范围内
 * 不新增列），因此无论最终渲染用的是 PC 模板还是手机模板，`html_dir`
 * 分量都取同一个值（站点自己的 `site.html_dir`，空则跟随全局
 * `config.template.html_dir`，默认站点直接读全局键）——这是一处相对
 * v10（PC/WAP 可以各自配一份 html 子目录）的既知简化，因为 18W-1 的
 * `site` 表结构已经这样定了，18W-5 不追加列改动既有表结构。跳转分支
 * （`redirect_to` 非 `null`）不会渲染，`html_dir` 恒为空串，调用方不
 * 应该使用它（与 `template` 字段同款既定注释）。
 *
 * **手机渲染的 html/ads 目录**：上面那段「PC/WAP 共用一份 `html_dir`」
 * 的简化已按 v10 改回。手机渲染时模板与 html/ads 目录必须同源（v10 注释「html/ads 目录必须与模板目录成套留存」）：
 * 默认站点用全局 `template.mobile_html_dir`/`mobile_ads_dir`；站群站点配了 `mob_template_dir` 用站点自己的目录，
 * 没配而全局 `mobile_active` 非空时用全局手机模板与全局手机目录，都没配时用站点 PC 模板与站点目录。见 {@see mobileRender()}。
 */
final class SitePresentationResolver
{
    public function __construct(
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool} $domainContext
     *
     * @return array{redirect_to: ?string, template: string, is_mobile: bool, html_dir: string, ads_dir: string}
     */
    public function decide(array $domainContext, string $userAgent): array
    {
        $siteId  = $this->effectiveSiteId($domainContext['site_id']);
        $htmlDir = $this->effectiveHtmlDir($siteId);
        $adsDir  = $this->adsDirectory($siteId);
        $pc      = fn (): array => ['redirect_to' => null, 'template' => $this->resolvePcTemplate($siteId), 'is_mobile' => false, 'html_dir' => $htmlDir, 'ads_dir' => $adsDir];

        // ：全局手机端模式（v10 `site.mob_status`，`Init::pickTemplate()`），站群站点同样受它管。
        // 0=关闭：一律 PC 模板、不跳转，站点配的手机模板与手机域名都不生效（v10 出厂值）。
        $mode = $this->mobStatus();
        if ($mode === 0) {
            return $pc();
        }

        $isMobile = MobileUserAgentDetector::isMobile($userAgent);

        if ($mode === 1) {
            // 多域名：手机模板只在手机域名上用。手机域名被 PC UA 访问时 302 回该站 PC 域名（v10 `MAC.Adaptive()` 的另一半，
            // v11 在服务端做），站点没有 PC 域名可回时渲染 PC 模板。
            if ($domainContext['bind_type'] === 'mobile') {
                if ($isMobile) {
                    return $this->mobileRender($siteId, $this->resolveWapTemplate($siteId));
                }
                $pcDomain = $this->domainResolver->canonicalDomain($siteId);
                if ($pcDomain !== null && $pcDomain !== $domainContext['domain']) {
                    return ['redirect_to' => $pcDomain, 'template' => '', 'is_mobile' => false, 'html_dir' => '', 'ads_dir' => $adsDir];
                }

                return $pc();
            }

            $wapDomain = $this->domainResolver->mobileDomainForSite($siteId);
            if ($isMobile && $wapDomain !== null) {
                return ['redirect_to' => $wapDomain, 'template' => '', 'is_mobile' => true, 'html_dir' => '', 'ads_dir' => $adsDir];
            }

            // 没绑手机域名就从不切换（v10：`site_wapurl` 为空时 `HTTP_HOST === site_wapurl` 恒不成立）。
            return $pc();
        }

        // 2=单域名自适应：不跳转；手机域名当成该站普通域名（v10 此模式不识别 wap 域名）。默认站点手机 UA 恒用手机模板，
        // 站群站点只在自己配了手机模板时才切（v10：不能让存量站群条目在手机 UA 下突然改用全局手机模板）。
        if (!$isMobile) {
            return $pc();
        }
        if ($siteId === null) {
            return $this->mobileRender(null, $this->resolveWapTemplate(null));
        }
        $mobTemplate = $this->effectiveMobTemplate($siteId);

        return $mobTemplate !== '' ? $this->mobileRender($siteId, $mobTemplate) : $pc();
    }

    /** ：全局手机端模式 `site.mob_status`（0 关闭 / 1 多域名 / 2 单域名自适应）。 */
    public function mobStatus(): int
    {
        return (int) $this->configService->get('site')['mob_status'];
    }

    /**
     * ：手机渲染的模板与 html/ads 目录（照 v10 `Init::resolveSite()` 三分支 + `pickTemplate()`）。
     * `$siteTemplate` 是站点自己的回落链结果（{@see resolveWapTemplate()} 或站点 `mob_template_dir`）。
     *
     * @return array{redirect_to: null, template: string, is_mobile: true, html_dir: string, ads_dir: string}
     */
    private function mobileRender(?int $siteId, string $siteTemplate): array
    {
        $template     = $this->configService->get('template');
        $globalMobile = (string) $template['mobile_active'];
        $site         = $siteId === null ? null : $this->siteResolver->find($siteId);
        // 默认站点，或站群站点没配自己的手机模板而全局配了：模板与目录都用全局手机那一套（v10 resolveSite 第二分支）。
        $useGlobalDirs = $site === null || ($site['mob_template_dir'] === '' && $globalMobile !== '');

        return [
            'redirect_to' => null,
            'template'    => $useGlobalDirs && $globalMobile !== '' ? $globalMobile : $siteTemplate,
            'is_mobile'   => true,
            'html_dir'    => $useGlobalDirs ? (string) $template['mobile_html_dir'] : $this->effectiveHtmlDir($siteId),
            'ads_dir'     => $useGlobalDirs ? $this->validAdsDir((string) $template['mobile_ads_dir']) : $this->adsDirectory($siteId),
        ];
    }

    /**
     * ：页面缓存键的广告目录分量。手机渲染用的广告目录（`$activeAdsDir`）与该站 PC 广告目录不同时返回它，
     * 否则空串——同模板包、同 html 目录、只有广告目录不同的 PC/手机页面不能互相命中，其余情况键与改动前一致。
     */
    public function adsKeyVariant(?int $siteId, ?string $activeAdsDir): string
    {
        if ($activeAdsDir === null) {
            return '';
        }

        return $activeAdsDir === $this->adsDirectory($this->effectiveSiteId($siteId)) ? '' : $activeAdsDir;
    }

    private function validAdsDir(string $directory): string
    {
        return TemplateListService::isValidName($directory) ? $directory : 'ads';
    }

    /**
     * 站点的 PC 模板包名（不看 UA、不看 WAP 域名，只走 PC 回落链：站点
     * `template_dir` → 全局 `template.active`）。阶段 19L「v10 旧入口兼容」
     * 计划批次五新增，供 `api.php/config/get_tpl_config` 等三个动作对应 v10
     * `Config::resolveTemplateDir()`（优先 `site_tpl_dir`，否则
     * `template_dir`）；站点不存在/已禁用时同 {@see decide()} 按默认站点处理。
     */
    public function pcTemplate(?int $siteId): string
    {
        return $this->resolvePcTemplate($this->effectiveSiteId($siteId));
    }

    private function effectiveSiteId(?int $siteId): ?int
    {
        if ($siteId === null) {
            return null;
        }

        return $this->siteResolver->find($siteId) !== null ? $siteId : null;
    }

    /**
     * 当前请求生效的站点配置：全局 `config.site`，命中启用中的站点时用该站点行的 `name`/`keywords`/
     * `description` 覆盖——照 v10 `Init::resolveSite()`（`application/common/behavior/Init.php:319`
     * `array_merge($site, $hit['entry'])`，条目值为空串也覆盖），与 `SeoMetaService::meta()` 同口径。
     *
     * @return array<string, mixed>
     */
    public function siteConfig(?int $siteId): array
    {
        $config = $this->configService->get('site');
        $site   = $siteId === null ? null : $this->siteResolver->find($siteId);
        if ($site === null) {
            return $config;
        }

        return array_merge($config, ['name' => $site['name'], 'keywords' => $site['keywords'], 'description' => $site['description']]);
    }

    public function adsDirectory(?int $siteId): string
    {
        $site      = $siteId === null ? null : $this->siteResolver->find($siteId);
        $directory = $site !== null && $site['ads_dir'] !== ''
            ? $site['ads_dir']
            : (string) $this->configService->get('template')['ads_dir'];

        return $this->validAdsDir($directory);
    }

    /**
     * `html_dir` 分量（阶段 18W-5，类文档「`html_dir`」一节）：站点自己的
     * `site.html_dir` 非空则用它；为空（含站点不存在/禁用，`$siteId` 已
     * 经在 `effectiveSiteId()` 归一化过）则跟随全局
     * `config.template.html_dir`——与 `resolvePcTemplate()`/
     * `resolveWapTemplate()` 对 `template_dir`/`mob_template_dir` 的"空串
     * 跟随全局"既定语义一致，默认站点（`$siteId===null`）直接读全局键。
     */
    private function effectiveHtmlDir(?int $siteId): string
    {
        $globalHtmlDir = (string) $this->configService->get('template')['html_dir'];

        if ($siteId === null) {
            return $globalHtmlDir;
        }

        $site = $this->siteResolver->find($siteId);
        if ($site === null || $site['html_dir'] === '') {
            return $globalHtmlDir;
        }

        return $site['html_dir'];
    }

    /**
     * 站点是否配置了独立手机模板（默认站点＝全局 `template.mobile_active`，
     * 空串表示未配置）。
     */
    private function effectiveMobTemplate(?int $siteId): string
    {
        if ($siteId === null) {
            return (string) $this->configService->get('template')['mobile_active'];
        }

        $site = $this->siteResolver->find($siteId);

        return $site !== null ? $site['mob_template_dir'] : '';
    }

    private function resolvePcTemplate(?int $siteId): string
    {
        $globalActive = (string) $this->configService->get('template')['active'];

        if ($siteId === null) {
            return $globalActive;
        }

        $site = $this->siteResolver->find($siteId);
        if ($site === null || $site['template_dir'] === '') {
            return $globalActive;
        }

        return $site['template_dir'];
    }

    /**
     * WAP 域名直接渲染的回落链（设计文档第 4 节第二条）：站点自己的
     * `mob_template_dir` → 为空则退回 `template_dir` → 再退回全局
     * `template.active`；默认站点对应全局 `template.mobile_active` →
     * 退回全局 `template.active`。
     */
    private function resolveWapTemplate(?int $siteId): string
    {
        $globalActive = (string) $this->configService->get('template')['active'];

        if ($siteId === null) {
            $mobileActive = (string) $this->configService->get('template')['mobile_active'];

            return $mobileActive !== '' ? $mobileActive : $globalActive;
        }

        $site = $this->siteResolver->find($siteId);
        if ($site === null) {
            return $globalActive;
        }

        if ($site['mob_template_dir'] !== '') {
            return $site['mob_template_dir'];
        }

        if ($site['template_dir'] !== '') {
            return $site['template_dir'];
        }

        return $globalActive;
    }
}
