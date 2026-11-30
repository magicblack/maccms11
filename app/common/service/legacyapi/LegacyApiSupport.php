<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\UrlRuleService;
use app\common\service\user\LegacyPublicApiGate;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\service\UserAccessService;
use app\common\util\ClientIp;
use app\common\util\ExternalImageProxy;
use app\common\util\ImageProtocol;
use app\common\util\InstallDir;
use app\common\util\LegacyUploadUrl;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `PublicApi` 家族 G1 控制器共用的一组"v10 全局函数"的 v11 落点（阶段
 * 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。每个方法都对应 v10
 * `application/common.php`/`Base.php`/`PublicApi.php` 里的一个具体函数，
 * 类文档/方法文档写明对照关系；业务数据来自 v11 既有 Service/表，不另起
 * 一套判定：
 *
 * - `gate()`：`PublicApi::check_config()`（复用批次四 `LegacyPublicApiGate`）。
 * - `currentUser()`：`$GLOBALS['user']`（`Base::label_user()` →
 *   `User::checkLogin()`，复用批次四 `LegacyUserAuthResolver`），同一请求内只
 *   解析一次。
 * - `formatSqlString()`：`PublicApi::format_sql_string()` 逐行照抄。
 * - `imageUrl()`：`mac_url_img()`（`mac:` 协议前缀按 `upload.protocol` 替换，`upload.mode=remote` 时相对路径拼
 *   `remoteurl`，否则站内相对路径按 v10 `MAC_PATH`=`/` 前缀）。
 * - `typeList()`：`Type::getCache('type_list')`——**同一请求只查一次 `type`
 *   表**，四个 `Type` 动作与内容详情的 `type`/`type_1` 嵌套对象都从这一份
 *   加工（批次五测试要点「查库次数不随形状翻倍」）。
 * - `vipExclusiveTypeIds()`：`mac_get_vip_exclusive_type_ids()`（判定复用
 *   `UserAccessService::vipExclusiveTypeIds()`）。
 * - `contentLink()`/`playLink()`/`typeLink()`：`mac_url_<type>_detail()`/
 *   `mac_url_vod_play()`/`mac_url_type()`（复用 `UrlRuleService` 当前生效的
 *   伪静态规则与 `id_mode`）。
 * - `favState()`：`mac_user_fav_state()`（v10 `mac_ulog` 收藏 = v11
 *   `user_record.type=2`）。
 * - `hasDigg()`：`mac_user_has_digg()`（v10 靠 `<前缀>-digg-<id>` Cookie）。
 */
final class LegacyApiSupport
{
    /** v10 内容模型编号 => URL/Cookie 前缀（`mac_get_mid_code()`）。 */
    private const MID_CODE = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    /** @var array<int, array<string, mixed>>|null v10 `mac_type` 原始行（`type_extend` 未解码），按 `type_id` 升序 */
    private ?array $rawTypes = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $typeList = null;

    /** @var array<int, int>|null */
    private ?array $vipExclusive = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $groupList = null;

    private ?User $user = null;

    private bool $userResolved = false;

    public function __construct(
        private readonly LegacyPublicApiGate $gate,
        private readonly LegacyUserAuthResolver $authResolver,
        private readonly UrlRuleService $urlRuleService,
        private readonly UserAccessService $userAccessService,
        private readonly ThemeDisplayConfigService $themeDisplayConfigService,
        private readonly LegacyContentRows $contentRows,
    ) {
    }

    public function gate(Request $request): ?Response
    {
        return $this->gate->check($request);
    }

    public function currentUser(Request $request): ?User
    {
        if (!$this->userResolved) {
            $this->user         = $this->authResolver->resolve($request);
            $this->userResolved = true;
        }

        return $this->user;
    }

    public function currentUserId(Request $request): int
    {
        return $this->currentUser($request)->id ?? 0;
    }

    /**
     * v11 投票/密码解锁/限流等既有 Service 使用的身份串（`ClientIdentity`
     * 同一格式：会员 `u:<id>`、游客 `ip:<bucket>`），会员身份按 v10 凭证
     * （JWT/Cookie 三件套）解析，不认 v11 原生 Bearer token。
     */
    public function identity(Request $request): string
    {
        $userId = $this->currentUserId($request);

        return $userId > 0 ? 'u:' . $userId : 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request));
    }

    /**
     * v10 `PublicApi::format_sql_string()` 逐行照抄：去掉常见 SQL 关键字、
     * 只保留 Unicode 字母/数字/空白/连字号/点，压缩空白。
     */
    public static function formatSqlString(mixed $value): string
    {
        $str = is_scalar($value) ? (string) $value : '';
        $str = (string) preg_replace('/\b(SELECT|INSERT|UPDATE|DELETE|DROP|UNION|WHERE|FROM|JOIN|INTO|VALUES|SET|AND|OR|NOT|EXISTS|HAVING|GROUP BY|ORDER BY|LIMIT|OFFSET)\b/i', '', $str);
        $str = (string) preg_replace('/[^\p{L}\p{N}\s\-\.]/u', '', $str);

        return trim((string) preg_replace('/\s+/', ' ', $str));
    }

    /**
     * v10 `mac_filter_xss()`：URL 形态只去标签，其余文本去标签后
     * `htmlspecialchars(ENT_QUOTES)`。
     */
    public static function filterXss(mixed $value): string
    {
        $trimmed = trim(is_scalar($value) ? (string) $value : '');
        if ($trimmed !== '') {
            $isUrl = preg_match('/^(https?:\/\/|ftp:\/\/|\/\/|mac:)/i', $trimmed) === 1
                || str_contains($trimmed, '://')
                || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]*\.[a-zA-Z]{2,}(\/|\?|&|=|$)/', $trimmed) === 1;
            if ($isUrl) {
                return trim(strip_tags($trimmed));
            }
        }

        return trim(htmlspecialchars(strip_tags($trimmed), ENT_QUOTES));
    }

    /**
     * v10 `mac_url_img()`。
     */
    public static function imageUrl(mixed $value): string
    {
        $url = is_scalar($value) ? (string) $value : '';
        if ($url === '') {
            return '';
        }

        if (str_starts_with($url, 'mac:')) {
            $url = ImageProtocol::apply($url, ImageProtocol::fromConfig(app(ConfigService::class)));
        } elseif (!str_starts_with($url, 'http') && !str_starts_with($url, '//') && !str_starts_with($url, '/')) {
            // ：v10 `upload.mode=remote` 时相对路径 = `remoteurl` + 路径（`mac_url_img()`）。
            // ：local 模式 v10 输出 `MAC_PATH . 'upload/…'`，由本机目录返回；v11 输出对象存储公开地址。
            $upload = app(ConfigService::class)->get('upload');
            $url    = (string) $upload['mode'] === 'remote' ? (string) $upload['remoteurl'] . $url : (LegacyUploadUrl::resolve($url) ?? '/' . $url);
        } else {
            $upload = app(ConfigService::class)->get('upload');
            // ：`/upload/…`、`<install_dir>upload/…`（v10 本机目录）→ 对象存储公开地址；remote 模式照 v10 不动。
            $legacy = (string) $upload['mode'] === 'remote' ? null : LegacyUploadUrl::resolveRooted($url, InstallDir::current());
            // ：外链图代理前缀（v10 `mac_url_img()` 末尾分支），与 Twig `img_url` 共用 `ExternalImageProxy`。
            $url = $legacy ?? ExternalImageProxy::apply($url, (string) $upload['img_key'], (string) $upload['img_api']);
        }

        $url = self::filterXss($url);
        $url = str_replace('&quot;&gt;', '', $url);

        return str_replace('&amp;', '&', $url);
    }

    /**
     * v10 `Art`/`Manga` 模型 `infoData()` 在整行之后追加的键（顺序照抄）：
     * `<kind>_pic_screenshot_list`（截图串非空时）、`type`/`type_1`
     * （`type_id` 非空时，取 {@see typeList()} 形状；v10 直接下标取值，
     * 顶级分类的 `type_1`、分类已删除时读到未定义下标——v10 `common.php`
     * 把 `error_reporting` 压到 `E_ERROR|E_PARSE`，结果是 `null`，照抄）、
     * `group`（`group_id` 非空时）、`type_is_vip_exclusive`。
     *
     * @param array<string, mixed> $info v10 形状整行
     *
     * @return array<string, mixed>
     */
    public function decorateInfo(string $kind, array $info): array
    {
        $shots = (string) ($info[$kind . '_pic_screenshot'] ?? '');
        if ($shots !== '' && $shots !== '0') {
            $info[$kind . '_pic_screenshot_list'] = self::screenshotList($shots);
        }

        $typeId = (int) ($info['type_id'] ?? 0);
        if ($typeId !== 0) {
            $types          = $this->typeList();
            $info['type']   = $types[$typeId] ?? null;
            $pid            = (int) ($info['type']['type_pid'] ?? 0);
            $info['type_1'] = $types[$pid] ?? null;
        }

        $groupId = (int) ($info['group_id'] ?? 0);
        if ($groupId !== 0) {
            $info['group'] = $this->groupRow($groupId);
        }

        $info['type_is_vip_exclusive'] = $this->isVipExclusive($typeId);

        return $info;
    }

    /**
     * v10 `mac_screenshot_list()`：`#` 分条、`$` 分名称与地址，键从 1 起；
     * 只有地址时名称取序号。
     *
     * @return array<int, array{name: string|int, url: string}>
     */
    public static function screenshotList(string $screenshot): array
    {
        $list = [];
        foreach (explode('#', $screenshot) as $key => $val) {
            if ($val === '' || $val === '0') {
                continue;
            }
            $parts          = explode('$', $val);
            $url            = $parts[1] ?? '';
            $list[$key + 1] = ($url === '' || $url === '0')
                ? ['name' => $key + 1, 'url' => $parts[0]]
                : ['name' => $parts[0], 'url' => $url];
        }

        return $list;
    }

    /**
     * v10 `mac_art_list()`：`art_title`/`art_note`/`art_content` 三列按 `$$$`
     * 对齐切页，键从 1 起。v10 标题/备注条数少于正文页数时读未定义下标得
     * `null`；`get_detail`/`get_read_page` 两个出口都再做 `?? ''`，最终
     * 输出同为空串，这里直接取空串。
     *
     * @return array<int, array{page: int, title: string, note: string, content: string}>
     */
    public static function artPages(string $title, string $note, string $content): array
    {
        $titles   = $title   === '' ? [] : explode('$$$', $title);
        $notes    = $note    === '' ? [] : explode('$$$', $note);
        $contents = $content === '' ? [] : explode('$$$', $content);

        $list = [];
        foreach ($contents as $k => $v) {
            $list[$k + 1] = ['page' => $k + 1, 'title' => $titles[$k] ?? '', 'note' => $notes[$k] ?? '', 'content' => $v];
        }

        return $list;
    }

    /**
     * v10 `mac_url_content_img()`：正文里的 `mac:` 协议前缀替换成 `upload.protocol`；`/upload/…` 见 。
     */
    public static function contentImages(string $html): string
    {
        $config = app(ConfigService::class);
        $html   = ImageProtocol::apply($html, ImageProtocol::fromConfig($config));

        // ：正文里 v10 本地上传的 `/upload/…`（v10 由本机目录返回）→ 对象存储公开地址；remote 模式照 v10 不动。
        return (string) $config->get('upload')['mode'] === 'remote' ? $html : LegacyUploadUrl::rewriteContent($html, InstallDir::current());
    }

    /**
     * v10 `Group::getCache('group_list')[$groupId]`（`mac_group` 整行，
     * `group_popedom` 已 JSON 解码）：v11 `user_group` 反向换算——
     * `type_rules` 数组按 v10 `Group::saveData()` 的 `','.join(',').','`
     * 拼回 `group_type`，`activity_*` 三个 JSON 对象拆回 12 个
     * `group_activity_*_<day|week|month|year>` 列（时间列转 Unix 时间戳）。
     * 全部会员组同一请求只查一次；不存在的组返回 `null`。
     *
     * @return array<string, mixed>|null
     */
    public function groupRow(int $groupId): ?array
    {
        if ($this->groupList === null) {
            $this->groupList = [];
            foreach (Db::name('user_group')->order('id', 'asc')->select()->toArray() as $g) {
                $this->groupList[(int) $g['id']] = self::legacyGroup($g);
            }
        }

        return $this->groupList[$groupId] ?? null;
    }

    /**
     * @param array<string, mixed> $g
     *
     * @return array<string, mixed>
     */
    private static function legacyGroup(array $g): array
    {
        $json = static function (mixed $raw): array {
            $v = is_string($raw) ? json_decode($raw, true) : $raw;

            return is_array($v) ? $v : [];
        };

        $rules = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $json($g['type_rules'] ?? null));
        $row   = [
            'group_id'           => (int) $g['id'],
            'group_name'         => (string) $g['name'],
            'group_status'       => (int) $g['status'],
            'group_type'         => $rules === [] ? '' : ',' . implode(',', $rules) . ',',
            'group_popedom'      => $json($g['popedom'] ?? null),
            'group_points_day'   => (int) $g['points_day'],
            'group_points_week'  => (int) $g['points_week'],
            'group_points_month' => (int) $g['points_month'],
            'group_points_year'  => (int) $g['points_year'],
            'group_points_free'  => (int) $g['points_free'],
        ];

        $activity = $json($g['activity_points'] ?? null);
        $start    = $json($g['activity_start_at'] ?? null);
        $end      = $json($g['activity_end_at'] ?? null);
        foreach (['day', 'week', 'month', 'year'] as $d) {
            $row['group_activity_points_' . $d] = (int) ($activity[$d] ?? 0);
        }
        foreach (['day', 'week', 'month', 'year'] as $d) {
            $row['group_activity_start_time_' . $d] = self::anyTs($start[$d] ?? null);
        }
        foreach (['day', 'week', 'month', 'year'] as $d) {
            $row['group_activity_end_time_' . $d] = self::anyTs($end[$d] ?? null);
        }

        return $row;
    }

    private static function anyTs(mixed $v): int
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return (int) $v;
        }

        return LegacyContentRows::unixTs($v);
    }

    /**
     * v10 `mac_type` 原始行（`Db::table('mac_type')->select()` 形状：
     * `type_extend` 是 JSON 原串），按 `type_id` 升序，同一请求只查一次。
     *
     * @return array<int, array<string, mixed>>
     */
    public function rawTypes(): array
    {
        if ($this->rawTypes === null) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name('type')->order('id', 'asc')->select()->toArray();

            $this->rawTypes = [];
            foreach ($this->contentRows->rows('type', $rows, ['*']) as $row) {
                $this->rawTypes[(int) $row['type_id']] = $row;
            }
        }

        return $this->rawTypes;
    }

    /**
     * v10 `Type::getCache('type_list')`（= `Type::listData([], 'type_id asc')`）：
     * 以 `type_id` 为键，`type_extend` 已 JSON 解码；顶级分类多一个 `childids`
     * （直属子分类 id 逗号串），子分类多一个 `type_1`（父分类整行）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function typeList(): array
    {
        if ($this->typeList !== null) {
            return $this->typeList;
        }

        $list   = [];
        $childs = [];
        foreach ($this->rawTypes() as $id => $row) {
            $row['type_extend']               = self::decodeExtend($row['type_extend']);
            $list[$id]                        = $row;
            $childs[(int) $row['type_pid']][] = $id;
        }

        foreach ($list as $id => $row) {
            if ((int) $row['type_pid'] === 0) {
                $list[$id]['childids'] = implode(',', $childs[$id] ?? []);
            } else {
                $list[$id]['type_1'] = $list[(int) $row['type_pid']] ?? null;
            }
        }

        return $this->typeList = $list;
    }

    /**
     * v10 `Type` 各动作里 `json_decode($v['type_extend'], true)` 的写法：
     * 非空串解码（解码失败得 `null`，同 v10），空值给空数组。
     */
    public static function decodeExtend(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        return is_string($raw) ? json_decode($raw, true) : $raw;
    }

    /**
     * v10 `mac_vod_type_filter_ids_for_list()`：自身 + 直属子分类。
     *
     * @return array<int, int>
     */
    public function typeFilterIds(int $typeId): array
    {
        if ($typeId <= 0) {
            return [];
        }

        $ids = [];
        foreach ($this->rawTypes() as $row) {
            if ((int) $row['type_id'] === $typeId || (int) $row['type_pid'] === $typeId) {
                $ids[] = (int) $row['type_id'];
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));

        return $ids !== [] ? $ids : [$typeId];
    }

    /**
     * @return array<int, int>
     */
    public function vipExclusiveTypeIds(): array
    {
        if ($this->vipExclusive === null) {
            $candidates = [];
            foreach ($this->rawTypes() as $row) {
                if (in_array((int) $row['type_mid'], [1, 2, 12], true)) {
                    $candidates[] = (int) $row['type_id'];
                }
            }
            $this->vipExclusive = $this->userAccessService->vipExclusiveTypeIds($candidates);
        }

        return $this->vipExclusive;
    }

    public function isVipExclusive(int $typeId): int
    {
        return in_array($typeId, $this->vipExclusiveTypeIds(), true) ? 1 : 0;
    }

    /**
     * v10 `mac_append_type_is_vip_exclusive_for_rows()`。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function appendVipExclusive(array $rows): array
    {
        foreach ($rows as $i => $row) {
            $rows[$i]['type_is_vip_exclusive'] = $this->isVipExclusive((int) ($row['type_id'] ?? 0));
        }

        return $rows;
    }

    /**
     * 内容详情链接（v10 `mac_url_<type>_detail()`）。站长自定义的伪静态
     * 模板要求当前行给不出的占位符时返回空串（v10 同样只是拼出一个不可用
     * 地址，不会报错）。
     */
    public function contentLink(string $type, int $id, string $en, int $typeId = 0): string
    {
        return $this->build($type, $type, $id, $en, $typeId, []);
    }

    /**
     * v10 `mac_url_vod_play()`/`mac_url_vod_down()`/`mac_url_manga_play()`。
     */
    public function episodeLink(string $pageType, int $id, string $en, int $typeId, int $sid, int $nid): string
    {
        $aliasType = $pageType === 'manga_chapter' ? 'manga' : 'vod';

        return $this->build($pageType, $aliasType, $id, $en, $typeId, ['sid' => $sid, 'nid' => $nid]);
    }

    /**
     * v10 `mac_url('art/read', …)`（v10 阅读页与详情页分开，第 1 页也是阅读页）→ v11 原生分页路由
     * `/art/{id}/{page}`（`app/web/route/route.php`，不随 URL 规则变化）。不新增 `url_rule` 页型——
     * 新页型会让站长已有的自定义规则在保存时与之冲突（PR #1026 审核）。
     */
    public function artReadLink(int $id, int $page): string
    {
        return $id < 1 ? '' : '/art/' . $id . '/' . max(1, $page);
    }

    /**
     * v10 `mac_url_type()`（`$flag` 取 `type`/`show` 两种，v11 分类页与筛选
     * 列表页是同一个页面型 `type`，见第 16 节偏离表）。
     *
     * @param array<string, mixed> $typeRow v10 形状分类行
     */
    public function typeLink(array $typeRow): string
    {
        $id = (int) ($typeRow['type_id'] ?? 0);
        if ($id < 1) {
            return '';
        }

        try {
            return $this->urlRuleService->build('type', [
                'id' => $id,
                'en' => $this->urlRuleService->resolveAlias('type', $id, (string) ($typeRow['type_en'] ?? '')),
            ]);
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * v10 `mac_tpl_vod_playlink_on()`：主题呈现配置 `playlink.btn`。
     */
    public function playlinkOn(): bool
    {
        $playlink = $this->themeDisplayConfigService->get()['playlink'] ?? [];

        return is_array($playlink) && ($playlink['btn'] ?? false) === true;
    }

    /**
     * v10 `mac_user_fav_state()`。
     *
     * @return array{is_fav: int, fav_ulog_id: int}
     */
    public function favState(int $userId, int $mid, int $rid): array
    {
        if ($userId < 1 || $rid < 1 || $mid < 1) {
            return ['is_fav' => 0, 'fav_ulog_id' => 0];
        }

        $id = (int) Db::name('user_record')->where(['user_id' => $userId, 'mid' => $mid, 'type' => 2, 'rid' => $rid])->value('id');

        return $id > 0 ? ['is_fav' => 1, 'fav_ulog_id' => $id] : ['is_fav' => 0, 'fav_ulog_id' => 0];
    }

    /**
     * v10 `mac_user_has_digg()`。
     */
    public static function hasDigg(Request $request, int $mid, int $id): int
    {
        $pre = self::MID_CODE[$mid] ?? '';
        if ($id < 1 || $pre === '') {
            return 0;
        }

        return self::cookieSet($request, $pre . '-digg-' . $id) ? 1 : 0;
    }

    public static function cookieSet(Request $request, string $name): bool
    {
        $value = $request->cookie($name);

        return $value !== null && $value !== '' && $value !== '0';
    }

    /**
     * v10 `date('m-d', $ts)`。
     */
    public static function monthDay(int $ts): string
    {
        return date('m-d', $ts);
    }

    /**
     * @param array<string, int> $extra
     */
    private function build(string $pageType, string $aliasType, int $id, string $en, int $typeId, array $extra): string
    {
        if ($id < 1) {
            return '';
        }

        $params = ['id' => $id, 'en' => $this->urlRuleService->resolveAlias($aliasType, $id, $en)] + $extra;

        $type = $typeId > 0 ? ($this->rawTypes()[$typeId] ?? null) : null;
        if ($type !== null) {
            $params['type_id'] = $typeId;
            $params['type_en'] = $this->urlRuleService->resolveAlias('type', $typeId, (string) $type['type_en']);
        }

        try {
            return $this->urlRuleService->build($pageType, $params);
        } catch (\InvalidArgumentException|\app\common\exception\ApiException) {
            return '';
        }
    }
}
