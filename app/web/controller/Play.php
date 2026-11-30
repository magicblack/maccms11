<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ai\SeoAiService;
use app\common\service\ConfigService;
use app\common\service\CopyrightNoticeService;
use app\common\service\legacyapi\LegacyPlayList;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\plugin\lulutheme\LuluThemeConfig;
use app\common\service\SearchService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\LegacyUploadUrl;
use app\common\util\PageCacheGate;
use app\common\util\PlayUrlEncoder;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use think\App;
use think\Response;

/**
 * 前台播放页（docs/contracts/theme-data.md「播放页」，阶段 2D「前台接口与
 * 计数」计划 2D2 节；阶段 6A「播放/阅读/下载流程」计划补全密码解锁）。
 *
 * 路由 `/play/{id}/{sid}/{nid}`（默认语言）与 `/{lang}/play/{id}/{sid}/{nid}`。
 * `sid`/`nid` 不存在、线路被过滤时照 v10 照常出页、地址为空。受限影片照 v10 `label_vod_play()` 照常渲染：地址清空，
 * 按 `play_gate`（`VodPublicService::webPlayPage()` 的 `gate`）显示购买/升级引导（`locked`）、版权提示（`closed`），
 * 或把播放器区换成指向独立播放器页的 iframe（`embed`：试看、内容页密码、播放密码、`copyright_status=4`）。数据与 `GET /api/vods/{id}` 同源
 * （`VodPublicService::webPlayPage()` 内部同样调用详情组装逻辑），主题模板
 * 未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('play', …)`（`id`/`sid`/`nid` 三个占位符，
 * `{en}` 复用所属影片的 `vod_id_mode`，与 `UrlRuleService::
 * buildFromResolved()`「play/down 复用 vod_id_mode」同一先例），不再
 * 硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 */
final class Play extends BaseController
{
    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly UrlRuleService $urlRuleService,
        private readonly SeoAiService $seoAiService,
        private readonly CopyrightNoticeService $copyrightNoticeService,
        private readonly LegacyPlayList $legacyPlayList,
        private readonly PageCacheService $pageCacheService,
        private readonly SearchService $searchService,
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

        // lulu 剧集型：播放页改走浅色「剧集详情」/series/:id，不渲染黑底 vod/play.twig。
        // 电影单片不改；旧 /play 链用 location.replace 落地，避免中间 URL 进栈。
        $luluSeriesRedirect = $this->luluSeriesPlayRedirect($id, $nid, $activeLang);
        if ($luluSeriesRedirect !== null) {
            return $luluSeriesRedirect;
        }

        $render = function () use ($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity): array {
            // 版权提示（`site.copyright_status`=3，v10 `Vod::play()`）：版权片的播放页改渲染提示页而不是 404。
            if ($this->copyrightNoticeService->status() === CopyrightNoticeService::PHASE_PLAY) {
                $detail = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
                if ($detail !== null && $this->copyrightNoticeService->shouldShow($detail['vod'], CopyrightNoticeService::PHASE_PLAY)) {
                    return [
                        'response' => ThemeRenderer::render($this->app, 'vod/copyright', [
                            'site' => [
                                'name'          => (string) $this->configService->get('site')['name'],
                                'default_lang'  => $defaultLang,
                                'enabled_langs' => $enabledLangs,
                            ],
                            'lang'      => $activeLang,
                            'page'      => ['canonical' => '/vod/' . $id, 'alternates' => []],
                            'trace_id'  => (string) $this->request->traceId,
                            'vod'       => $detail['vod'],
                            'type'      => $detail['type'],
                            'copyright' => $this->copyrightNoticeService->payload($detail['vod']),
                        ]),
                        'tags' => self::cacheTags($id, (int) ($detail['vod']['type_id'] ?? 0)),
                    ];
                }
            }

            $data = $this->playData($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity, false);
            if ($data === null) {
                abort(404);
            }
            // abort() 必抛异常，但声明里没有 `@return never`，PHPStan 收窄不了。
            /** @var array<string, mixed> $data */
            $typeId = (int) ($data['vod']['type_id'] ?? 0);
            // ：标签墙热词栏（v10 `widget/vod_tagwall.html` 的 `data-hot`），与首页/频道页同源
            $data['hot_words'] = $this->searchService->tagwallHotWords();
            // kanju：继续发现 — 同分类热门片 chips（真数据，排除当前）
            $data['discover_related'] = $this->discoverRelatedChips($id, $typeId, $activeLang, $identity);
            // ：播放页页面缓存不写死推荐 9；轮播广告 SSR + 客户端水合片单。
            $data['banner_vods']          = [];
            $data['rec_carousel_hydrate'] = true;

            return [
                'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'vod', $id, 'tpl_play', $typeId, 'tpl_play', 'play'), $data, false, 'vod/play'),
                'tags'     => self::cacheTags($id, $typeId),
            ];
        };

        // ：播放页走页面缓存（v10 静态播放页的等价物，预热页型 `vod_pages=["play"]`），但只缓存与身份无关的结果——已登录访客
        // 不读不写（播放地址随购买、会员组变化），影片设了密码时游客也不读不写（游客的解锁状态按 IP 区分），见
        // `VodPublicService::episodePageCacheable()`。
        if (ClientIdentity::parseUserId($identity) !== 0 || !$this->vodPublicService->episodePageCacheable($id, 'play', $activeLang)) {
            return $render()['response'];
        }

        return PageCacheGate::remember($this->app, $this->pageCacheService, $activeLang, '/play/' . $id . '/' . $sid . '/' . $nid, 'detail', [], false, $render);
    }

    /**
     * v10 `All.php:864-869`：`upload` 开头的播放地址（站内上传的成片，如 AI 短视频插件写回的 `upload/mpt/...`，）前加站点路径。
     * v11 这些文件在默认磁盘同名键下（v10 迁来的由 `upload_files` 步骤搬入），换成磁盘公开地址；磁盘没有公开地址前缀或键不合法时退回 `/` + 原值。
     */
    private static function uploadPlayUrl(string $url): string
    {
        if (!str_starts_with($url, 'upload')) {
            return $url;
        }

        return LegacyUploadUrl::resolve($url) ?? '/' . $url;
    }

    /**
     * @return array<int, string>
     */
    private static function cacheTags(int $id, int $typeId): array
    {
        return [PageCacheInvalidator::contentTag('vod', $id), PageCacheInvalidator::categoryTag('vod', $typeId), PageCacheInvalidator::HOME_TAG];
    }

    /**
     * 独立播放器页 `/vod/player/{id}/{sid}/{nid}`：只含播放器，供站内 iframe 嵌入。顺序照 v10：
     * 权限（不通过 404）→ 版权（`copyright_status=4` 且版权片渲染 `vod/copyright`）→ 内容页密码/播放密码（没通过渲染
     * `vod/player_pwd`）→ `vod/player`。数据与 `/play` 页同一份（{@see playData()}）。主题缺对应模板时 404，不以 JSON 输出。
     */
    public function player(int $id, int $sid, int $nid, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];
        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }
        $activeLang = $lang === '' ? $defaultLang : $lang;
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        $gate = $this->vodPublicService->playerGate($id, 'play', $activeLang, $identity);
        if ($gate['state'] === VodPublicService::GATE_BLOCKED) {
            abort(404);
        }

        $site = ['name' => (string) $this->configService->get('site')['name'], 'default_lang' => $defaultLang, 'enabled_langs' => $enabledLangs];

        if ($this->copyrightNoticeService->status() === CopyrightNoticeService::PHASE_PLAYER) {
            $detail = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
            if ($detail !== null && $this->copyrightNoticeService->shouldShow($detail['vod'], CopyrightNoticeService::PHASE_PLAYER)) {
                return $this->renderRequired('vod/copyright', [
                    'site'      => $site, 'lang' => $activeLang, 'page' => ['canonical' => '/vod/' . $id, 'alternates' => []],
                    'trace_id'  => (string) $this->request->traceId, 'vod' => $detail['vod'], 'type' => $detail['type'],
                    'copyright' => $this->copyrightNoticeService->payload($detail['vod']),
                ]);
            }
        }

        if ($gate['state'] === VodPublicService::GATE_PASSWORD) {
            // v10 `player_pwd.html`：内容页密码与播放密码共用密码页，验证类型区分 `view`/`play`。
            return $this->renderRequired('vod/player_pwd', [
                'site'      => $site, 'lang' => $activeLang, 'page' => ['canonical' => '/vod/player/' . $id . '/' . $sid . '/' . $nid, 'alternates' => []],
                'trace_id'  => (string) $this->request->traceId, 'vod' => $gate['vod'], 'sid' => $sid, 'nid' => $nid,
                'dimension' => $gate['dimension'],
                'password'  => [
                    'url'  => $gate['password_url'],
                    'text' => $gate['password_url'] === '' ? $gate['password'] : '',
                    'type' => $gate['type'],
                ],
            ]);
        }

        $data = $this->playData($id, $sid, $nid, $activeLang, $defaultLang, $enabledLangs, $identity, true);
        if ($data === null) {
            abort(404);
        }
        // abort() 必抛异常，但声明里没有 `@return never`，PHPStan 收窄不了。
        /** @var array<string, mixed> $data */

        return $this->renderRequired('vod/player', $data);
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
     * `/play` 与 `/vod/player` 共用的播放页数据；`null` = 404。
     *
     * 播放页（`$standalone=false`）：受限照常渲染，密码、版权、积分等非 `ok` 状态时 `player_aaaa` 不带地址（v10 此时
     * `$player_data` 为空）；试看例外——地址照常下发，主题播放器按 `trysee` 分钟数截断（v11 取舍 3）。独立播放器页
     * （`$standalone=true`）：调用方已按 `playerGate()` 处理过密码与版权，这里只放行 `ok` 与试看，其余 404。
     *
     * @param array<int, string> $enabledLangs
     *
     * @return array<string, mixed>|null
     */
    private function playData(int $id, int $sid, int $nid, string $activeLang, string $defaultLang, array $enabledLangs, string $identity, bool $standalone): ?array
    {
        $page = $this->vodPublicService->webPlayPage($id, $sid, $nid, $activeLang, $identity);
        if ($page === null) {
            return null;
        }

        /** @var array{state: string, reason: string, code: int, points: int, trysee: int} $gate */
        $gate     = $page['gate'];
        $playable = $gate['state'] === VodPublicService::PAGE_OK || $gate['reason'] === 'trysee';
        if ($standalone && !$playable) {
            return null;
        }

        /** @var array{vod: array<string, mixed>, source: array<string, mixed>, episode: array<string, mixed>, prev: array<string, mixed>|null, next: array<string, mixed>|null, player_js: string, missing: bool} $page */
        $rawAlias = isset($page['vod']['en']) && is_string($page['vod']['en']) ? $page['vod']['en'] : null;
        $path     = $this->urlRuleService->build('play', [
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

        $vod     = $page['vod'];
        $source  = $page['source'];
        $episode = $page['episode'];
        $prev    = $page['prev'];
        $next    = $page['next'];

        $en = $this->urlRuleService->resolveAlias('vod', $id, $rawAlias);
        // MacPlayer 的 link 模板用占位符 {sid}/{nid}；UrlRule 只接受整数，故先用哨兵再替换
        $linkTpl = str_replace(
            ['999991', '999992'],
            ['{sid}', '{nid}'],
            $this->urlRuleService->build('play', [
                'id'  => $id,
                'sid' => 999991,
                'nid' => 999992,
                'en'  => $en,
            ])
        );
        $linkPre = '';
        if (is_array($prev) && isset($prev['nid'])) {
            $linkPre = $this->urlRuleService->build('play', [
                'id'  => $id,
                'sid' => $sid,
                'nid' => (int) $prev['nid'],
                'en'  => $en,
            ]);
        }
        $linkNext = '';
        $urlNext  = '';
        if (is_array($next) && isset($next['nid'])) {
            $linkNext = $this->urlRuleService->build('play', [
                'id'  => $id,
                'sid' => $sid,
                'nid' => (int) $next['nid'],
                'en'  => $en,
            ]);
            foreach ((array) ($source['urls'] ?? []) as $u) {
                if ((int) ($u['nid'] ?? 0) === (int) $next['nid']) {
                    $urlNext = (string) ($u['url'] ?? '');
                    break;
                }
            }
        }

        // kanju 发现网格：与详情同形注入 type / actors；persons 展平为 actor/director 串供 url_search 回退。
        [$type, $actors, $vod] = $this->themePlayMeta($id, $vod, $activeLang, $identity);

        // ：v10 `app.encrypt`（v11 `legacy.encrypt`）0/1/2，只作用于 player_aaaa 的 url / url_next。
        $encrypt = (int) $this->configService->get('legacy')['encrypt'];

        // MacPlayer / 播放器适配脚本读取的全局 player_aaaa（对齐 v10 label_vod_play）
        $playerAaaa = [
            'flag'      => 'play',
            'encrypt'   => $encrypt,
            'trysee'    => (int) ($vod['trysee_minutes'] ?? 0),
            'points'    => (int) (($vod['purchase']['play']['points'] ?? 0)),
            'link'      => $linkTpl,
            'link_next' => $linkNext,
            'link_pre'  => $linkPre,
            'url'       => $playable ? PlayUrlEncoder::encode(self::uploadPlayUrl((string) ($episode['url'] ?? '')), $encrypt) : '',
            'url_next'  => $playable ? PlayUrlEncoder::encode(self::uploadPlayUrl($urlNext), $encrypt) : '',
            'from'      => (string) ($source['flag'] ?? ''),
            'server'    => (string) ($source['server'] ?? ''),
            'note'      => (string) ($source['note'] ?? ''),
            'id'        => $id,
            'sid'       => $sid,
            'nid'       => $nid,
            'vod_data'  => [
                'vod_name'     => (string) ($vod['name'] ?? ''),
                'vod_actor'    => (string) ($vod['actor'] ?? ''),
                'vod_director' => (string) ($vod['director'] ?? ''),
                'vod_class'    => is_array($vod['classes'] ?? null)
                    ? implode(',', $vod['classes'])
                    : (string) ($vod['class'] ?? ''),
            ],
        ];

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
            'trace_id'    => (string) $this->request->traceId,
            'vod'         => $vod,
            'type'        => $type,
            'actors'      => $actors,
            'seo_ai'      => ($this->configService->get('ai_seo')['template_inject'] ?? false) ? $this->seoAiService->find(1, $id, $activeLang) : null,
            'source'      => $source,
            'episode'     => $episode,
            'prev'        => $prev,
            'next'        => $next,
            'player_js'   => $page['player_js'],
            'player_aaaa' => $playerAaaa,
            // ：播放页状态（`VodPublicService::playPageGate()`）；`embed` 时播放器区 iframe 指向独立播放器页。
            'play_gate' => $gate + ['player_url' => ($activeLang === $defaultLang ? '' : '/' . $activeLang) . '/vod/player/' . $id . '/' . $sid . '/' . $nid],
            // v10 `static/js/playerconfig.js` 的同形状配置，见 LegacyPlayList::macPlayerConfig()。
            'player_config' => $this->legacyPlayList->macPlayerConfig(),
            'k_cfg'         => (static function (): array {
                try {
                    return app(KanjuThemeConfig::class)->bag();
                } catch (\Throwable $e) {
                    return ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
                }
            })(),
        ];
    }
    /**
     * 播放页「继续发现」同分类推荐 chips（kanju theme）。
     *
     * @return list<array{id: int, name: string, href: string}>
     */

    /**
     * 播放页主题发现网格元数据（与详情同形）：type + actors；并把 persons 展成 actor/director 串。
     *
     * @param array<string, mixed> $vod
     *
     * @return array{0: array<string, mixed>, 1: list<array{id: int, name: string}>, 2: array<string, mixed>}
     */
    private function themePlayMeta(int $vodId, array $vod, string $lang, string $identity): array
    {
        $type   = [];
        $actors = [];

        $detail = $this->vodPublicService->webVodPage($vodId, $lang, $identity);
        if ($detail !== null) {
            /** @var array<string, mixed> $type */
            $type = $detail['type'];
            // 模板同时认 type.name / type.type_name、type.en / type.type_en
            $name              = (string) ($type['name'] ?? '');
            $en                = (string) ($type['en'] ?? '');
            $type['type_name'] = $name !== '' ? $name : (string) ($type['type_name'] ?? '');
            $type['type_en']   = $en   !== '' ? $en : (string) ($type['type_en'] ?? '');
            $type['name']      = $type['type_name'];
            $type['en']        = $type['type_en'];

            // 详情 present 已带 persons；播放页 vod 同源，兜底合并
            if (!isset($vod['persons']) && isset($detail['vod']['persons'])) {
                $vod['persons'] = $detail['vod']['persons'];
            }
            if (!isset($vod['classes']) && isset($detail['vod']['classes'])) {
                $vod['classes'] = $detail['vod']['classes'];
            }
        }

        /** @var array{actor?: list<string>, director?: list<string>} $persons */
        $persons    = is_array($vod['persons'] ?? null) ? $vod['persons'] : [];
        $actorNames = array_values(array_filter(array_map('strval', $persons['actor'] ?? [])));
        $dirNames   = array_values(array_filter(array_map('strval', $persons['director'] ?? [])));

        if (trim((string) ($vod['actor'] ?? '')) === '' && $actorNames !== []) {
            $vod['actor'] = implode(',', $actorNames);
        }
        if (trim((string) ($vod['director'] ?? '')) === '' && $dirNames !== []) {
            $vod['director'] = implode(',', $dirNames);
        }

        $vod['type_name'] = (string) ($type['name'] ?? $vod['type_name'] ?? '');
        $vod['type_en']   = (string) ($type['en'] ?? $vod['type_en'] ?? '');

        // actors：仅带可链 actor_id 的行（与详情 url_actor(a.id) 同形）；无 id 时模板走 _v.actor + url_search
        try {
            $rows = \think\facade\Db::name('vod_person')
                ->where('vod_id', $vodId)
                ->where('role', 1)
                ->where('actor_id', '>', 0)
                ->order('sort', 'asc')
                ->limit(8)
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $aid = (int) ($row['actor_id'] ?? 0);
                $nm  = trim((string) ($row['name'] ?? ''));
                if ($aid > 0 && $nm !== '') {
                    $actors[] = ['id' => $aid, 'name' => $nm];
                }
            }
        } catch (\Throwable) {
            $actors = [];
        }

        return [$type, $actors, $vod];
    }

    /**
     * @return list<array{id: int, name: string, href: string}>
     */
    private function discoverRelatedChips(int $vodId, int $typeId, string $lang, string $identity): array
    {
        if ($typeId <= 0) {
            return [];
        }

        try {
            $list = $this->vodPublicService->list(
                ['type_id' => $typeId, 'per_page' => 12, 'order' => 'hits'],
                $lang,
                $identity,
            );
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($list['items'] as $it) {
            $rid  = (int) ($it['id'] ?? 0);
            $name = trim((string) ($it['name'] ?? ''));
            if ($rid <= 0 || $rid === $vodId || $name === '') {
                continue;
            }
            $out[] = [
                'id'   => $rid,
                'name' => $name,
                'href' => '/play/' . $rid . '/1/1.html',
            ];
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }
    /**
     * lulu 主题下，剧集型影片的 /play/:id/:sid/:nid 落到 /series/:id?ep=。
     * 用 200 + location.replace，避免把 /play 推进历史；非 lulu 或非剧集型返回 null。
     */
    private function luluSeriesPlayRedirect(int $id, int $nid, string $lang): ?Response
    {
        $pack = $this->request->activeTemplatePack
            ?? (string) $this->configService->get('template')['active'];
        if ($pack !== 'lulu') {
            return null;
        }
        try {
            $typeId = $this->vodPublicService->webTypeId($id, $lang);
            if ($typeId === null || !app(LuluThemeConfig::class)->isSeriesPlayType((int) $typeId)) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        $query = $this->request->get();
        $clean = [];
        if (is_array($query)) {
            foreach ($query as $key => $value) {
                if (!is_string($key) || is_array($value)) {
                    continue;
                }
                $clean[$key] = (string) $value;
            }
        }
        if ($nid > 0) {
            $clean['ep'] = (string) $nid;
        }
        $url = '/series/' . $id;
        if ($clean !== []) {
            $url .= '?' . http_build_query($clean);
        }

        // 旧书签 / 历史 /play 链仍要落到详情，但不能把 /play 推进历史。
        // 纯 HTTP 302 在 hx-boost 或部份跳转链上仍可能让中间 URL 进栈，故回 200 + location.replace。
        $jsonUrl = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $htmlUrl = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html    = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $htmlUrl . '">'
            . '<title>Redirecting</title></head><body>'
            . '<script>location.replace(' . $jsonUrl . ');</script>'
            . '<p><a href="' . $htmlUrl . '">继续</a></p>'
            . '</body></html>';

        return response($html, 200, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

}
