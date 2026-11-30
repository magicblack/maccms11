<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\UserRecordService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use think\App;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 前台下载页（docs/contracts/theme-data.md「下载页」，阶段 6A「播放/阅读/
 * 下载流程」计划）。与 `Play` 控制器同构——v10 的 `down`（下载线路列表）与
 * `downer`（具体下载链接 + 密码墙）两个页面在 v11 合并成一个：单集下载
 * 直接携带 `sid`/`nid` 定位，`VodPublicService::webDownPage()` 一次性给出
 * 该集的下载线路、直链、前后集导航。
 *
 * 路由 `/down/{id}/{sid}/{nid}`（默认语言）与 `/{lang}/down/{id}/{sid}/{nid}`。
 * `sid`/`nid` 不存在、线路被过滤时照 v10 照常出页、地址为空。受限影片照 v10 照常渲染：地址清空，按 `down_gate` 显示
 * 版权提示（`closed`）、购买/升级门与锁定集名（`locked`），或下载密码未验证时把下载区换成指向下载器页的 iframe
 * （`embed`，下载器页出密码表单）。数据与 `GET /api/vods/{id}`
 * 的 `down_sources` 同源，主题模板未落地时由 `ThemeRenderer` 以 JSON 输出。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('down', …)`（`id`/`sid`/`nid` 三个占位符，
 * `{en}` 复用所属影片的 `vod_id_mode`，与 `Play` 控制器同一先例），不再
 * 硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **下载历史（阶段 19U「前台会员中心」计划新增）**：已登录访客成功看到
 * 下载页（走到本方法末尾，代表未被 404/密码墙拦下）时，用
 * {@see UserRecordService::recordDownload()} 记一条 `user_record`
 * type=5 行，供 `/user/downs` 会员中心页读取。游客（`ClientIdentity`
 * 解出的 user id 为 0）不记录——下载历史是会员专属数据。记录失败
 * （异常）只记警告日志，不影响下载页本身的渲染结果，见该方法类文档。
 */
final class Down extends BaseController
{
    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly UrlRuleService $urlRuleService,
        private readonly UserRecordService $userRecordService,
        private readonly PageCacheService $pageCacheService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, int $sid, int $nid, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $render   = function () use ($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity): array {
            $data = $this->downData($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity, false);
            if ($data === null) {
                abort(404);
            }
            // abort() 必抛异常，但声明里没有 `@return never`，PHPStan 收窄不了。
            /** @var array<string, mixed> $data */
            $typeId = (int) ($data['vod']['type_id'] ?? 0);

            return [
                'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'vod', $id, 'tpl_down', $typeId, 'tpl_down', 'down'), $data, false, 'vod/down'),
                'tags'     => [PageCacheInvalidator::contentTag('vod', $id), PageCacheInvalidator::categoryTag('vod', $typeId), PageCacheInvalidator::HOME_TAG],
            ];
        };

        // ：下载页走页面缓存（预热页型 `vod_pages=["down"]`），只缓存与身份无关的结果——已登录访客不读不写（下载地址随购买、
        // 会员组变化，还要记下载历史），影片设了密码时游客也不读不写，同 `Play::show()`。
        if (ClientIdentity::parseUserId($identity) !== 0 || !$this->vodPublicService->episodePageCacheable($id, 'down', $activeLang)) {
            return $render()['response'];
        }

        return PageCacheGate::remember($this->app, $this->pageCacheService, $activeLang, '/down/' . $id . '/' . $sid . '/' . $nid, 'detail', [], false, $render);
    }

    /**
     * 独立下载器页 `/vod/downer/{id}/{sid}/{nid}`：权限（不通过 404）→ 下载密码（没通过渲染
     * `vod/downer_pwd`）→ `vod/downer`。数据与 `/down` 页同一份（{@see downData()}，含已登录会员的下载记录）。主题缺对应模板时 404。
     */
    public function downer(int $id, int $sid, int $nid, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];
        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }
        $activeLang = $lang === '' ? $defaultLang : $lang;
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        $gate = $this->vodPublicService->playerGate($id, 'down', $activeLang, $identity);
        if ($gate['state'] === VodPublicService::GATE_BLOCKED) {
            abort(404);
        }

        if ($gate['state'] === VodPublicService::GATE_PASSWORD) {
            return $this->renderRequired('vod/downer_pwd', [
                'site'     => ['name' => (string) $this->configService->get('site')['name'], 'default_lang' => $defaultLang, 'enabled_langs' => $enabledLangs],
                'lang'     => $activeLang,
                'page'     => ['canonical' => '/vod/downer/' . $id . '/' . $sid . '/' . $nid, 'alternates' => []],
                'trace_id' => (string) $this->request->traceId,
                'vod'      => $gate['vod'],
                'sid'      => $sid,
                'nid'      => $nid,
                'password' => ['url' => $gate['password_url'], 'text' => $gate['password_url'] === '' ? $gate['password'] : ''],
            ]);
        }

        $data = $this->downData($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity, true);
        if ($data === null) {
            abort(404);
        }
        // abort() 必抛异常，但声明里没有 `@return never`，PHPStan 收窄不了。
        /** @var array<string, mixed> $data */

        return $this->renderRequired('vod/downer', $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderRequired(string $template, array $data): Response
    {
        if (!ThemeRenderer::templateExists($this->app, $template)) {
            abort(404);
        }

        return ThemeRenderer::render($this->app, $template, $data);
    }

    /**
     * `/down` 与 `/vod/downer` 共用的下载页数据（可下载且已登录时记一条下载历史）；`null` = 404（影片不可见；线路、集数不存在照常出页，）。
     * 下载页（`$standalone=false`）受限照常渲染；下载器页（`$standalone=true`）只放行 `ok`。
     *
     * @param array<int, string> $enabledLangs
     *
     * @return array<string, mixed>|null
     */
    private function downData(int $id, int $sid, int $nid, string $activeLang, string $defaultLang, array $enabledLangs, string $identity, bool $standalone): ?array
    {
        $page = $this->vodPublicService->webDownPage($id, $sid, $nid, $activeLang, $identity);
        if ($page === null) {
            return null;
        }

        /** @var array{state: string, reason: string, code: int, points: int, trysee: int} $gate */
        $gate = $page['gate'];
        if ($standalone && $gate['state'] !== VodPublicService::PAGE_OK) {
            return null;
        }

        /** @var array{vod: array<string, mixed>, source: array<string, mixed>, episode: array<string, mixed>, prev: array<string, mixed>|null, next: array<string, mixed>|null, missing: bool} $page */
        $rawAlias = isset($page['vod']['en']) && is_string($page['vod']['en']) ? $page['vod']['en'] : null;
        $path     = $this->urlRuleService->build('down', [
            'id'  => $id,
            'sid' => $sid,
            'nid' => $nid,
            'en'  => $this->urlRuleService->resolveAlias('vod', $id, $rawAlias),
        ]);

        $translatedLangs = $this->vodPublicService->translatedLangs($id);
        $alternates      = [];
        foreach ($translatedLangs as $altLang) {
            $alternates[] = [
                'lang' => $altLang,
                'href' => $altLang === $defaultLang ? $path : '/' . $altLang . $path,
            ];
        }

        $canonical = $activeLang === $defaultLang ? $path : '/' . $activeLang . $path;

        // ：线路或集数不存在时照常出页但没有可下载的地址，不记下载历史
        $viewer = $gate['state'] === VodPublicService::PAGE_OK && empty($page['missing']) ? $this->userAuthService->resolveRequestUser($this->request) : null;
        if ($viewer !== null) {
            try {
                $this->userRecordService->recordDownload($viewer, 1, $id, $sid, $nid);
            } catch (Throwable $e) {
                Log::warning('UserRecordService::recordDownload() 失败，不影响下载页渲染：' . $e->getMessage());
            }
        }

        return [
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => $enabledLangs,
            ],
            'lang' => $activeLang,
            'page' => [
                'canonical'  => $canonical,
                'alternates' => $alternates,
            ],
            'trace_id' => (string) $this->request->traceId,
            'vod'      => $page['vod'],
            'source'   => $page['source'],
            'episode'  => $page['episode'],
            'prev'     => $page['prev'],
            'next'     => $page['next'],
            // ：下载页状态（`VodPublicService::downPageGate()`）；`embed` 时下载区 iframe 指向下载器页，
            // `closed` 时 `copyright_notice` 为站点配置的版权提示（v10 `down.html:55-61`，空则显示「资源已关闭」）。
            'down_gate' => $gate + [
                'downer_url'       => ($activeLang === $defaultLang ? '' : '/' . $activeLang) . '/vod/downer/' . $id . '/' . $sid . '/' . $nid,
                'copyright_notice' => (string) $this->configService->get('site')['copyright_notice'],
            ],
        ];
    }
}
