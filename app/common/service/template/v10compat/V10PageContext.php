<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\legacyapi\LegacyConfigApiService;
use app\common\service\legacyapi\LegacyContentRows;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\legacyapi\LegacyPlayList;
use app\common\service\OptionsService;
use app\common\service\seo\SeoModuleIndex;
use app\common\service\SitePresentationResolver;
use app\common\service\SiteResolver;
use app\common\service\social\WordFilterService;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\user\LegacyUserPortrait;
use app\common\service\UserAccessService;
use app\common\service\UserAuthService;
use app\common\twig\V10CompatExtension;
use app\common\util\ContentI18nOverlay;
use app\common\util\InstallDir;
use app\common\util\MacPlayerBootMarkup;
use app\common\util\SiteUrl;
use app\common\util\TypeTemplate;
use app\common\util\WallFilter;
use think\App;
use think\facade\Db;

/**
 * v10 转换模板的页面变量：在 v11 控制器交给模板的数据之外，照 v10 控制器补齐 v10 模板认识的变量。
 *
 * v10 出处（maccms10 `application/common/controller/All.php`）：`label_maccms()`（`$maccms`、`$tplconfig`、`$mac_vod_playlink`）、
 * `label_user()`（`$user`）、`label_type()`（`$param`、`$obj` 带 `parent`、`$GLOBALS['type_id'/'type_pid']`）、`label_*_detail()`
 * （`$obj` = v10 `infoData()` 整行 + `type`/`type_1`/播放列表等，`$comment_mid`/`$comment_rid`、`$comment`）、`label_vod_play()`
 * （`$popedom`、`$player_data`、`$player_js`）、`mac_param_url()`（`$param`）。
 *
 * 行一律是 v10 列名（{@see LegacyContentRows}），所以模板里的 `$obj.vod_name`、`$vo.type_name` 原样能用；当前语言的译文
 * 覆盖详情行的名称/简介/正文（v10 `mac_content_lang_overlay()`，取 v11 控制器已算好的回退结果）。
 */
final class V10PageContext
{
    /** 详情类页面：v10 控制器 => 内容表。 */
    private const DETAIL_KINDS = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website'];

    /** 详情行用 v11 当前语言值覆盖的字段（v10 `mac_content_lang_overlay()` 覆盖的展示字段）。 */
    private const OVERLAY = ['name', 'sub', 'remarks', 'blurb', 'content', 'area', 'lang', 'version', 'state', 'starsign', 'school', 'works'];

    /**
     * ：v11 详情键名与 v10 不同的可译字段（v11 => v10 后缀），以及 v11 是名称列表、v10 是逗号串的标签/扩展分类。
     * ：专题详情 `type`（`topic_type` 译文叠加在 `mid_scope` 上）。
     * 都只在 v10 行里本来就有这个键时才覆盖（同 `OVERLAY`）。
     */
    private const OVERLAY_RENAMED = ['birth_area' => 'birtharea', 'type' => 'type'];

    private const OVERLAY_LISTS = ['tags' => 'tag', 'classes' => 'class'];

    public function __construct(
        private readonly App $app,
        private readonly LegacyContentRows $rows,
        private readonly LegacyApiSupport $support,
        private readonly LegacyPlayList $playList,
        private readonly ConfigService $configService,
        private readonly OptionsService $options,
        private readonly ThemeDisplayConfigService $themeDisplay,
        private readonly UserAuthService $userAuth,
        private readonly UserAccessService $userAccess,
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly SitePresentationResolver $presentation,
    ) {
    }

    /**
     * v11 页面 → 要渲染的 v10 模板（`html/` 下相对路径，不带扩展名）。
     *
     * @param array<string, mixed> $data
     */
    public function v10Template(string $template, array $data): string
    {
        if (str_starts_with($template, 'type/')) {
            // 分类页的自定义模板（`type_tpl`/`type_tpl_list`）由 `TypeTemplate::typePage()` 选出，与原生主题同一套；
            // 这里只给 v10 的默认页：带筛选参数是 `show`，否则 `type`。
            $type = is_array($data['type'] ?? null) ? $data['type'] : [];
            $dir  = V10PageContextMaps::TYPE_DIR[(int) ($type['mid'] ?? 0)] ?? 'vod';

            return $dir . (TypeTemplate::isShowRequest($this->app->request) ? '/show' : '/type');
        }
        if ($template === 'vod/search') {
            $module = (string) ($data['module'] ?? 'vod');

            return (in_array($module, ['art', 'actor', 'website', 'manga', 'topic', 'role'], true) ? $module : 'vod') . '/search';
        }

        return V10PageContextMaps::TEMPLATE[$template] ?? $template;
    }

    /**
     * @param array<string, mixed> $data      v11 控制器交给模板的数据
     * @param string               $assetBase 当前模板包 `asset/` 的地址（以 `/` 结尾）
     *
     * @return array<string, mixed>
     */
    public function build(string $v10Template, array $data, string $assetBase, string $adsDir): array
    {
        [$controller, $action] = array_pad(explode('/', $v10Template, 2), 2, 'index');
        // ：片段接口 `ajax_show|ajax_search|ajax_detail` 与 `show|search|detail` 取同一份数据（v10 同一个 `label_*()`）；
        // `maccms.controller_action`、`aid` 仍用真实动作名（同 v10）。
        $dataAction = str_starts_with($action, 'ajax_') ? substr($action, 5) : $action;
        $request    = $this->app->request;
        $mid        = V10PageContextMaps::MID[$controller] ?? 0;
        $param      = self::requestMacParam($this->app);
        $user       = $this->user();
        $site       = $this->configService->get('site');

        $vars = [
            'param'            => $param,
            'user'             => $user,
            'tplconfig'        => ['theme' => self::mctheme($this->themeDisplay->getPublic())],
            'mac_vod_playlink' => $this->support->playlinkOn() ? 1 : 0,
            'comment'          => self::flags($this->configService->get('comment')),
            'gbook'            => self::flags($this->configService->get('gbook')),
            'popedom'          => ['code' => 1, 'msg' => '', 'trysee' => 0, 'confirm' => 0],
            'MAC_PATH'         => '/',
            'MAC_MOB'          => 0,
            'ENTRANCE'         => 'index',
            '_GET'             => $request->get(),
            '_SERVER'          => ['HTTP_HOST' => $request->host(), 'SERVER_NAME' => $request->host(true), 'REQUEST_URI' => InstallDir::prefix($request->url(), InstallDir::current()), 'HTTPS' => $request->isSsl() ? 'on' : ''],
        ];

        $obj    = null;
        $typeId = 0;
        if (in_array($dataAction, ['type', 'show'], true) || ($controller === 'vod' && $dataAction === 'search' && isset($data['type']))) {
            $typeId = (int) ($data['type']['id'] ?? 0);
            $types  = $this->support->typeList();
            $obj    = $types[$typeId] ?? null;
            if (is_array($obj)) {
                $obj['parent'] = $types[(int) $obj['type_pid']] ?? null;
                $param['id']   = (string) $typeId;
            }
        } elseif (in_array($controller, self::DETAIL_KINDS, true) && in_array($dataAction, ['detail', 'play', 'down', 'read', 'role', 'rss', 'detail_pwd', 'player', 'player_pwd', 'downer', 'downer_pwd'], true)) {
            $obj = $this->content($controller, (int) ($data[$controller]['id'] ?? 0), is_array($data[$controller] ?? null) ? $data[$controller] : [], is_string($data['lang'] ?? null) ? $data['lang'] : null);
            if ($obj !== null) {
                $typeId              = (int) ($obj['type_id'] ?? 0);
                $param['id']         = (string) ($obj[$controller . '_id'] ?? '');
                $vars['comment_mid'] = $mid === 12 ? 12 : $mid;
                $vars['comment_rid'] = (int) ($obj[$controller . '_id'] ?? 0);
                if ($controller === 'art') {
                    $vars['__PAGING__'] = V10Functions::pageParam((int) $obj['art_page_total'], 1, max(1, (int) ($param['page'] ?? 1)), '/art/' . $obj['art_id'] . '/PAGELINK');
                }
            }
        } elseif ($controller === 'live' && $action === 'play') {
            // ：v10 `index\Live::play()` assign `live_id`（= 参数 id），模板与 `live-play.js` 靠它取频道。
            // `param.id` 已由路由参数 `id` 带上（`/live/<id>`），不用另给。
            $vars['live_id'] = (int) ($data['live']['id'] ?? 0);
        } elseif ($controller === 'plot' && in_array($dataAction, ['detail', 'rss'], true)) {
            $obj = $this->content('vod', (int) ($data['vod']['id'] ?? $request->param('id', 0)), [], is_string($data['lang'] ?? null) ? $data['lang'] : null);
            // ：v10 `Plot::detail()`/`rss()` 走 `label_vod_detail()` → `mac_label_vod_detail()` 设 `$GLOBALS['type_id'/'type_pid']`
            // （`common.php:4059-4060`），`type="current"` 据此取当前影片分类。`param.id`（路由参数）与评论 mid/rid
            // （`ThemeRenderer::hydratePbContentObj()` 按 `$data['vod']` 给）已与 v10 一致，不在这里重复给。
            $typeId = (int) ($obj['type_id'] ?? 0);
        } elseif ($controller === 'user') {
            $obj = $user['user_id'] > 0 ? $user : null;
        }
        if (($controller === 'vod' && in_array($action, ['play', 'down', 'player', 'downer'], true))
            || ($controller === 'play' && $action === 'show')) {
            $playAction = $controller === 'play' ? 'play' : $action;
            $vars       = array_merge($vars, $this->playVars($playAction, $data, $obj));
        }
        if (is_array($obj) && $obj !== []) {
            $vars['obj'] = $obj;
        }
        $vars['param'] = $this->wallFilter($action, $this->filterWords($controller, $action, $param));

        $types           = $this->support->typeList();
        $vars['GLOBALS'] = [
            'config'   => $this->v10Config($site),
            'user'     => $user,
            'type_id'  => $typeId,
            'type_pid' => (int) ($types[$typeId]['type_pid'] ?? 0),
            'mid'      => $mid,
            'aid'      => V10PageContextMaps::aid($controller, $action),
        ];
        $vars['maccms'] = $this->maccms($site, $controller, $action, $mid, $assetBase, $adsDir);

        return $vars;
    }

    /**
     * ：v10 `label_search()`/`label_type()`/`label_role()`（`All.php:357-446`）交给模板的 `$param` 整组过
     * `mac_filter_words()`（过滤词替换成 `***`），先于 `wall_filter`。只影响回显；列表标签自己读请求原值查询（v10 同样）。
     *
     * @param array<string, mixed> $param
     *
     * @return array<string, mixed>
     */
    private function filterWords(string $controller, string $action, array $param): array
    {
        $labelled = in_array($action, ['type', 'show', 'ajax_show', 'search', 'ajax_search', 'search_hub'], true)
            || ($controller === 'role' && $action === 'index');
        if (!$labelled) {
            return $param;
        }
        $filter = $this->app->make(WordFilterService::class);
        foreach ($param as $key => $value) {
            if (is_string($value)) {
                $param[$key] = $filter->replaceV10($value);
            }
        }

        return $param;
    }

    /**
     * ：v10 `app.wall_filter`——`label_search()` 对整组 `$param`、`label_type()` 只对 `$param['wd']` 做
     * `mac_escape_param()`（`application/common/controller/All.php:357-378`），其余页面不做。
     *
     * @param array<string, mixed> $param
     *
     * @return array<string, mixed>
     */
    private function wallFilter(string $action, array $param): array
    {
        $mode = (int) $this->configService->get('search')['wall_filter'];
        if ($mode === WallFilter::MODE_OFF) {
            return $param;
        }
        if (in_array($action, ['search', 'search_hub', 'ajax_search'], true)) {
            return WallFilter::applyAll($param, $mode);
        }
        if (in_array($action, ['type', 'show', 'ajax_show'], true)) {
            $param['wd'] = WallFilter::apply($param['wd'] ?? '', $mode);
        }

        return $param;
    }

    /**
     * v10 `mac_param_url()`：整型键取整、字符串键 `htmlspecialchars(urldecode(trim()))`；来源是路由参数 + 查询串。
     * v11 分类页的查询键换回 v10 名（`vod_lang` → `lang`、`order` → `by`，与 {@see V10UrlBuilder::type()} 互逆）。
     *
     * @return array<string, mixed>
     */
    /**
     * v10 `mac_param_url()` 形状，供 PB 与 v10compat 共用。
     *
     * @return array<string, mixed>
     */
    public static function requestMacParam(App $app): array
    {
        $input = $app->request->param();
        if (isset($input['order']) && !isset($input['by']) && !in_array($input['order'], ['asc', 'desc'], true)) {
            $input['by'] = $input['order'];
            unset($input['order']);
        }

        // 影片语种筛选 `lang`/`vod_lang` 只读查询串：路由 `:lang`（界面 zh-Hant/en 等）
        // 会被 request->param() 并进 param.lang，若当 vod_lang 会把列表查空（PB vod_list）。
        // 对齐 Type::normalizeTypeListQueryInput 的 get()-only 语义。
        $get = $app->request->get();
        if (isset($get['lang']) && is_scalar($get['lang'])) {
            $input['lang'] = $get['lang'];
        } elseif (isset($get['vod_lang']) && is_scalar($get['vod_lang'])) {
            $input['lang'] = $get['vod_lang'];
        } else {
            unset($input['lang'], $input['vod_lang']);
        }

        $int   = ['page', 'ajax', 'tid', 'mid', 'rid', 'pid', 'sid', 'nid', 'uid', 'level', 'score', 'limit'];
        $str   = ['id', 'ids', 'wd', 'en', 'state', 'area', 'year', 'lang', 'letter', 'actor', 'director', 'tag', 'class', 'order', 'by', 'file', 'name', 'url', 'type', 'sex', 'version', 'blood', 'starsign', 'domain'];
        $param = [];
        foreach ($int as $k) {
            $param[$k] = (int) (is_scalar($input[$k] ?? null) ? $input[$k] : 0);
        }
        $param['page'] = max(1, $param['page']);
        foreach ($str as $k) {
            $v         = is_scalar($input[$k] ?? null) ? (string) $input[$k] : '';
            $param[$k] = htmlspecialchars($k === 'letter' ? trim($v) : urldecode(trim($v)));
        }

        // 防护：即便查询串显式带了界面语言码，也不当影片语种（天花板 = allow_lang_list）。
        $uiLangs    = (array) $app->config->get('lang.allow_lang_list', []);
        $filterLang = $param['lang'] ?? '';
        if ($filterLang !== '' && in_array($filterLang, $uiLangs, true)) {
            $param['lang'] = '';
        }

        return $param;
    }

    /**
     * v10 `label_user()`：未登录是游客行（`group_id=1`），登录是会员整行 + `group` + `vip_nav`。
     *
     * @return array<string, mixed>
     */
    private function user(): array
    {
        $guest = ['user_id' => 0, 'user_name' => LegacyLang::t('controller/visitor'), 'user_portrait' => LegacyUserPortrait::of(null), 'group_id' => 1, 'points' => 0, 'group' => $this->support->groupRow(1), 'vip_nav' => 0];
        /** @var \app\Request $request */
        $request = $this->app->request;
        try {
            $user = $this->userAuth->resolvePageUser($request);
        } catch (\Throwable) {
            $user = null;
        }
        if (!$user instanceof User) {
            return $guest;
        }
        $groupId = $this->userAccess->primaryGroupId((int) $user->id);
        /** @var array<string, mixed> $u */
        $u   = $user->toArray();
        $ts  = static fn (mixed $v): int => is_string($v) && $v !== '' ? (int) strtotime($v) : 0;
        $str = static fn (string $k): string => is_scalar($u[$k] ?? null) ? (string) $u[$k] : '';
        $int = static fn (string $k): int => is_numeric($u[$k] ?? null) ? (int) $u[$k] : 0;

        return [
            'user_id'              => (int) $user->id,
            'user_name'            => $str('name'),
            'user_nick_name'       => $str('nick_name'),
            'user_email'           => $str('email'),
            'user_phone'           => $str('phone'),
            'user_qq'              => $str('qq'),
            'user_status'          => $int('status'),
            'user_portrait'        => LegacyUserPortrait::of($str('portrait')),
            'user_points'          => $int('points'),
            'user_points_froze'    => $int('points_froze'),
            'user_down_quota'      => $int('down_quota'),
            'user_end_time'        => $ts($u['vip_end_at'] ?? null),
            'user_reg_time'        => $ts($u['created_at'] ?? null),
            'user_login_time'      => $ts($u['login_at'] ?? null),
            'user_last_login_time' => $ts($u['last_login_at'] ?? null),
            'user_login_num'       => $int('login_count'),
            'user_login_ip'        => $str('login_ip'),
            'user_invite_code'     => $str('invite_code'),
            'group_id'             => $groupId,
            'group'                => $this->support->groupRow($groupId),
            'vip_nav'              => $groupId >= 3 ? 1 : 0,
        ];
    }

    /**
     * Page Builder 详情组件读 v10 形状 `obj`（`vod_id` / `vod_play_list` 等）。
     *
     * @param array<string, mixed> $v11 v11 控制器已算好的同条内容（语言覆盖、access_restricted）
     *
     * @return array<string, mixed>|null
     */
    public function legacyDetailForPb(string $kind, int $id, array $v11): ?array
    {
        if (!in_array($kind, self::DETAIL_KINDS, true) || $id < 1) {
            return null;
        }

        return $this->content($kind, $id, $v11);
    }

    /**
     * v10 `infoData()` 形状的详情行（`LegacyApiSupport::decorateInfo()` 补 `type`/`type_1`/`group`），另按类型补派生键。
     *
     * @param array<string, mixed> $v11  v11 控制器给的同一条内容（用于当前语言覆盖与受限判定）
     * @param string|null          $lang 当前语言（页面数据的 `lang`），播放器/服务器组/下载器译文按它覆盖
     *
     * @return array<string, mixed>|null
     */
    private function content(string $kind, int $id, array $v11, ?string $lang = null): ?array
    {
        if ($id < 1) {
            return null;
        }
        /** @var array<string, mixed>|null $row */
        $row = Db::name($kind)->where('id', $id)->find();
        if ($row === null) {
            return null;
        }
        $info = $this->support->decorateInfo($kind, $this->rows->row($kind, $row));
        foreach (self::OVERLAY as $field) {
            if (isset($v11[$field]) && is_string($v11[$field]) && array_key_exists($kind . '_' . $field, $info)) {
                $info[$kind . '_' . $field] = $v11[$field];
            }
        }
        foreach (self::OVERLAY_RENAMED as $field => $suffix) {
            if (isset($v11[$field]) && is_string($v11[$field]) && array_key_exists($kind . '_' . $suffix, $info)) {
                $info[$kind . '_' . $suffix] = $v11[$field];
            }
        }
        foreach (self::OVERLAY_LISTS as $field => $suffix) {
            if (isset($v11[$field]) && is_array($v11[$field]) && array_key_exists($kind . '_' . $suffix, $info)) {
                $info[$kind . '_' . $suffix] = implode(',', array_map('strval', $v11[$field]));
            }
        }
        $type = is_array($info['type'] ?? null) ? $info['type'] : [];
        foreach (['tpl' => 'type_tpl_detail', 'tpl_play' => 'type_tpl_play', 'tpl_down' => 'type_tpl_down'] as $suffix => $typeKey) {
            if (array_key_exists($kind . '_' . $suffix, $info) && ($info[$kind . '_' . $suffix] ?? '') === '') {
                $info[$kind . '_' . $suffix] = (string) ($type[$typeKey] ?? '');
            }
        }

        if ($kind === 'vod') {
            $info['vod_play_list'] = $this->playList->vod($id, 'play', $lang);
            $info['vod_down_list'] = $this->playList->vod($id, 'down', $lang);
            // v11 判定为受限（会员组 / 访问密码）时，与 v11 原生详情一样不把真实地址交给模板。版权片照 v10 按
            // `copyright_status` 分维度：播放 1、4 锁，下载只有 1 锁。
            $restricted = ($v11['access_restricted'] ?? false) === true;
            $copyright  = (int) ($info['vod_copyright'] ?? 0)  === 1 ? (int) $this->configService->get('site')['copyright_status'] : 0;
            $lockLists  = array_keys(array_filter([
                'vod_play_list' => $restricted || $copyright === 1 || $copyright === 4,
                'vod_down_list' => $restricted || $copyright === 1,
            ]));
            if ($lockLists !== []) {
                foreach ($lockLists as $listKey) {
                    foreach ($info[$listKey] as $sid => $group) {
                        $info[$listKey][$sid]['url'] = '';
                        foreach (is_array($group['urls'] ?? null) ? $group['urls'] : [] as $nid => $_) {
                            $info[$listKey][$sid]['urls'][$nid]['url'] = '';
                        }
                    }
                }
            }
            $names                 = (string) ($info['vod_plot_name'] ?? '')   === '' ? [] : explode('$$$', (string) $info['vod_plot_name']);
            $details               = (string) ($info['vod_plot_detail'] ?? '') === '' ? [] : explode('$$$', (string) $info['vod_plot_detail']);
            $info['vod_plot_list'] = [];
            foreach ($names as $k => $name) {
                $info['vod_plot_list'][$k + 1] = ['name' => $name, 'detail' => $details[$k] ?? ''];
            }
        } elseif ($kind === 'art') {
            // ：分页正文不在 v11 详情里（`_page_bodies` 不出 `present()`），照 v10 `common/model/Art.php:492-495`
            // 直接取当前语言译文，title/note/content 各自非空才覆盖，再分页。
            if ($lang !== null && $lang !== (string) $this->configService->get('lang')['default']) {
                /** @var array<string, mixed>|null $tr */
                $tr = Db::name('art_i18n')->where('art_id', $id)->where('lang', $lang)->find();
                foreach (['title', 'note', 'content'] as $field) {
                    $info['art_' . $field] = ContentI18nOverlay::text($tr, $field, (string) ($info['art_' . $field] ?? ''));
                }
            }
            $info['art_page_list']  = LegacyApiSupport::artPages((string) ($info['art_title'] ?? ''), (string) ($info['art_note'] ?? ''), (string) ($info['art_content'] ?? ''));
            $info['art_page_total'] = count($info['art_page_list']);
        } elseif ($kind === 'manga') {
            $info['manga_page_list']  = LegacyPlayList::manga((string) ($info['manga_chapter_from'] ?? ''), (string) ($info['manga_chapter_url'] ?? ''));
            $info['manga_page_total'] = count($info['manga_page_list']);
        }

        return $info;
    }

    /**
     * v10 `label_vod_play()` 交给模板的播放器变量：`$obj.player_info` 与 `$player_data`（`var player_aaaa=…`）用 v11 播放页
     * 已算好的 `player_aaaa`（同一形状，未购集地址已置空），`$player_js` 用 v11 的播放器脚本。
     *
     * ：`$popedom` 与两段播放器变量按 v11 的页面状态（`play_gate`/`down_gate`，见 `VodPublicService::playPageGate()`）
     * 照 v10 给值——受限（`locked`）时 `$popedom` 带 v10 码（3001/3003/1001，3003 带 `points`、`confirm=1`），`$player_data`/
     * `$player_js` 为空（`All.php:751-830`）；试看、本维度密码、`copyright_status=4`（`embed`）时 `$player_data` 为空、
     * `$player_js` 是指向独立播放器页/下载器页的 iframe，试看时 `$popedom` 为 3002 带 `trysee`（`All.php:900-908`）。
     * 独立播放器页（`player`）照常给播放器变量，试看时 `$popedom` 同样为 3002（`player.html` 据此计时）。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $obj
     *
     * @return array<string, mixed>
     */
    private function playVars(string $action, array $data, ?array &$obj): array
    {
        $player = is_array($data['player_aaaa'] ?? null) ? $data['player_aaaa'] : [];
        if (is_array($obj)) {
            $obj['player_info'] = $player;
        }
        $gate    = is_array($data['play_gate'] ?? null) ? $data['play_gate'] : (is_array($data['down_gate'] ?? null) ? $data['down_gate'] : []);
        $state   = (string) ($gate['state'] ?? 'ok');
        $trysee  = (int) ($gate['trysee'] ?? 0);
        $points  = (int) ($gate['points'] ?? 0);
        $code    = (int) ($gate['code'] ?? 1);
        $popedom = match (true) {
            $state === 'locked' => ['code' => $code, 'msg' => $code === 3003 ? LegacyLang::t('controller/pay_play_points', $points) : LegacyLang::t('controller/no_popedom'), 'trysee' => 0, 'confirm' => $code === 3003 ? 1 : 0, 'points' => $points],
            $trysee > 0         => ['code' => 3002, 'msg' => LegacyLang::t('controller/in_try_see'), 'trysee' => $trysee, 'confirm' => 0],
            default             => ['code' => 1, 'msg' => '', 'trysee' => 0, 'confirm' => 0],
        };
        $json = (string) json_encode($player, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $playerData = $player === [] ? '' : '<script type="text/javascript">var player_aaaa=' . $json . '</script>';
        $playerJs   = is_string($data['player_js'] ?? null) ? $data['player_js'] : '';
        if (!in_array($action, ['player', 'downer'], true) && $state !== 'ok') {
            $playerData = '';
            $embedUrl   = (string) ($gate['player_url'] ?? $gate['downer_url'] ?? '');
            $playerJs   = $state === 'embed' && $embedUrl !== ''
                ? '<div class="MacPlayer" style="z-index:99999;width:100%;height:100%;margin:0px;padding:0px;"><iframe id="player_if" name="player_if" src="' . htmlspecialchars($embedUrl, ENT_QUOTES) . '" style="z-index:9;width:100%;height:100%;" border="0" marginWidth="0" frameSpacing="0" marginHeight="0" frameBorder="0" scrolling="no" allowfullscreen="allowfullscreen" mozallowfullscreen="mozallowfullscreen" msallowfullscreen="msallowfullscreen" oallowfullscreen="oallowfullscreen" webkitallowfullscreen="webkitallowfullscreen" ></iframe></div>'
                : '';
        }

        if (in_array($action, ['player', 'downer'], true) || $state === 'ok') {
            // 只在可播放时把适配器路径换成启动脚本；受限态（权限 / 密码 / 积分）上面已清空或换成 iframe，
            // 不得再补回播放器（PR #1026 审核：分支原实现无条件覆盖，受限会员也拿到播放脚本）。
            $playerJs = MacPlayerBootMarkup::forPlayPage($playerJs, $data);
        }

        return [
            'popedom'     => $popedom,
            'player_data' => V10CompatExtension::markup($playerData),
            'player_js'   => V10CompatExtension::markup($playerJs),
        ];
    }

    /**
     * `maccms.site_url`/`site_wapurl`：照 v10 是不带协议的域名。
     * ：站群站点没绑手机域名时 `site_wapurl` 回落它的 `site_url`（v10 `Init.php:325`，`MAC.Adaptive()` 便不跳）；默认站点照 v10
     * 用自己的手机域名，没绑就是空串。
     *
     * @param array<string, mixed> $site
     *
     * @return array{0: string, 1: string}
     */
    private function siteHosts(array $site): array
    {
        $siteId = $this->app->request->domainContext['site_id'] ?? null;
        $siteId = is_int($siteId) && $this->siteResolver->find($siteId) !== null ? $siteId : null;
        $url    = ($siteId !== null ? $this->domainResolver->canonicalDomain($siteId) : null) ?? SiteUrl::withoutScheme((string) ($site['url'] ?? ''));
        $wap    = $this->domainResolver->mobileDomainForSite($siteId);

        return [$url, $wap ?? ($siteId !== null ? $url : '')];
    }

    /**
     * v10 `label_maccms()` 的 `$maccms`。
     *
     * @param array<string, mixed> $site
     *
     * @return array<string, mixed>
     */
    private function maccms(array $site, string $controller, string $action, int $mid, string $assetBase, string $adsDir): array
    {
        $request = $this->app->request;
        $scheme  = $request->isSsl() ? 'https://' : 'http://';
        $joined  = fn (string $key): string => implode(',', $this->options->get($key));

        [$siteUrl, $siteWapurl] = $this->siteHosts($site);

        return [
            'site_name'              => (string) ($site['name'] ?? ''),
            'site_url'               => $siteUrl,
            'site_wapurl'            => $siteWapurl,
            'mob_status'             => $this->presentation->mobStatus(),
            'site_keywords'          => (string) ($site['keywords'] ?? ''),
            'site_description'       => (string) ($site['description'] ?? ''),
            'site_icp'               => (string) ($site['icp'] ?? ''),
            'site_qq'                => (string) ($site['qq'] ?? ''),
            'site_email'             => (string) ($site['email'] ?? ''),
            'site_tj'                => (string) ($site['analytics_code'] ?? ''),
            'site_logo'              => (string) ($site['site_logo'] ?? ''),
            'site_waplogo'           => (string) ($site['site_waplogo'] ?? ''),
            'path'                   => '/',
            'path_tpl'               => $assetBase,
            'path_ads'               => $assetBase . $adsDir . '/',
            'user_status'            => (int) (bool) ($this->configService->get('user')['status'] ?? 1),
            'user_auth_external_url' => trim((string) ($this->configService->get('user')['auth_external_url'] ?? '')),
            'date'                   => date('Y-m-d'),
            'search_hot'             => implode(',', (array) $this->configService->get('legacy')['search_hot']),
            'art_extend_class'       => $joined('art_class'),
            'vod_extend_class'       => $joined('vod_class'),
            'vod_extend_state'       => $joined('vod_state'),
            'vod_extend_version'     => $joined('vod_version'),
            'vod_extend_area'        => $joined('vod_area'),
            'vod_extend_lang'        => $joined('vod_lang'),
            'vod_extend_year'        => $joined('vod_year'),
            'vod_extend_weekday'     => $joined('vod_weekday'),
            'actor_extend_area'      => $joined('actor_area'),
            'http_type'              => $scheme,
            'http_url'               => $scheme . $request->host() . InstallDir::prefix($request->url(), InstallDir::current()),
            'seo'                    => SeoModuleIndex::v10Group($this->configService->get('seo')),
            'controller_action'      => $controller . '/' . $action,
            'mid'                    => $mid,
            'aid'                    => V10PageContextMaps::aid($controller, $action),
        ];
    }

    /**
     * 模板里会读到的 `$GLOBALS['config']` 子集（v10 键名 ← v11 配置）。
     *
     * @param array<string, mixed> $site
     *
     * @return array<string, mixed>
     */
    private function v10Config(array $site): array
    {
        return [
            'user'    => self::flags($this->configService->get('user')),
            'comment' => self::flags($this->configService->get('comment')),
            'gbook'   => self::flags($this->configService->get('gbook')),
            'app'     => [
                // ：v10 是 0-4 五种模式（`Vod.php:74,105,114`），模板按 `eq 1` 等判断，不能折成布尔。
                'copyright_status' => (int) ($site['copyright_status'] ?? 0),
                'copyright_notice' => (string) ($site['copyright_notice'] ?? ''),
            ],
            'site' => ['site_name' => (string) ($site['name'] ?? '')],
            // ：后台「自定义参数」（v10 `System.php:167-176` 把 `extra_var` 解析成 `config('maccms.extra')`）。
            'extra'     => LegacyConfigApiService::parseExtraVar((string) $this->configService->get('legacy')['extra_var']),
            'ai_search' => ['enabled' => (int) (bool) ($this->configService->get('ai_search')['enabled'] ?? false)],
        ];
    }

    /**
     * v11 主题呈现配置 → v10 `$tplconfig['theme']`（`application/extra/mctheme.php` 形状）：`ThemeDisplayConfigStep::normalize()` 的逆向——
     * 布尔、整数还原成 v10 配置文件里的字符串（`'1'`/`'0'`、`'12'`），`nav.customs` 拆回 `zdybtn`/`zdybtnN`/`zdynameN`/`zdylinkN`，
     * 专题格子的 `id` 还原成 `topic_id`。
     *
     * @param array<string, mixed> $theme
     *
     * @return array<string, mixed>
     */
    public static function mctheme(array $theme): array
    {
        $nav = is_array($theme['nav'] ?? null) ? $theme['nav'] : [];
        if (is_array($nav['customs'] ?? null)) {
            $any = false;
            foreach (array_values($nav['customs']) as $i => $custom) {
                $slot                   = $i + 1;
                $enabled                = is_array($custom) && ($custom['enabled'] ?? false) === true;
                $any                    = $any || $enabled;
                $nav['zdybtn' . $slot]  = $enabled ? '1' : '0';
                $nav['zdyname' . $slot] = is_array($custom) ? (string) ($custom['name'] ?? '') : '';
                $nav['zdylink' . $slot] = is_array($custom) ? (string) ($custom['link'] ?? '') : '';
            }
            $nav['zdybtn'] = $any ? '1' : '0';
            unset($nav['customs']);
            $theme['nav'] = $nav;
        }
        if (is_array($theme['topic']['cells'] ?? null)) {
            foreach ($theme['topic']['cells'] as $i => $cell) {
                if (is_array($cell) && array_key_exists('id', $cell)) {
                    $theme['topic']['cells'][$i]['topic_id'] = $cell['id'];
                    unset($theme['topic']['cells'][$i]['id']);
                }
            }
        }

        return self::stringify($theme);
    }

    private static function stringify(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return array_map(self::stringify(...), $value);
        }

        return $value;
    }

    /**
     * v10 配置是 `'0'`/`'1'` 字符串，v11 是布尔：换成整数，模板里 `eq 1`、`neq '0'` 的比较结果不变。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>
     */
    private static function flags(array $cfg): array
    {
        return array_map(static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v, $cfg);
    }
}
