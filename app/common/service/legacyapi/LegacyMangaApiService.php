<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\TypeVisibilityService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\db\Query;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Manga.php`（挂 `PublicApi` trait，6 个
 * 公开方法，**没有 `index`**）兼容层（阶段 19L「v10 旧入口兼容」计划
 * 批次五，设计文档第 16 节）。全部动作游客可访问；登录态只影响
 * `get_detail` 的收藏标记与 `get_chapter` 的阅读权限。
 *
 * **过滤条件逐动作照抄 v10**：
 * - `get_list`：`Manga::listData()`——`manga_status=1` + 回收站过滤；响应是
 *   `listData()` 原样（`{code,msg:"数据列表",page,pagecount,limit,total,list}`），
 *   不是 `info.rows` 包装。
 * - `get_detail`/`get_chapter`：`Manga::infoData()`（`manga_status=1` +
 *   回收站过滤），查不到 `{"code":1002,"msg":"获取失败"}`。
 * - `get_hot`/`get_latest`：`Db::table()` + `manga_status=1`，不过滤回收站。
 */
final class LegacyMangaApiService extends AbstractLegacyApiService
{
    /** v10 `application/api/validate/Manga.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'id'    => 'require|number',
        'sid'   => 'number',
        'nid'   => 'number',
        't'     => 'number',
        'page'  => 'number',
        'limit' => 'number|between:1,500',
        'ids'   => 'max:255',
        'wd'    => 'max:100',
        'order' => 'in:manga_time desc,manga_time asc,manga_hits desc,manga_hits asc',
    ];

    /** v10 同文件的 `$message`。 */
    private const MESSAGES = [
        'id.require' => 'id is required',
        'id.number'  => 'id must be a number',
    ];

    private const SCENE_LIST = ['t', 'page', 'limit', 'ids', 'wd', 'order'];

    /** `order` 白名单取值 => v11 [列, 方向]。 */
    private const ORDERS = [
        'manga_time desc' => ['updated_at', 'desc'],
        'manga_time asc'  => ['updated_at', 'asc'],
        'manga_hits desc' => ['hits', 'desc'],
        'manga_hits asc'  => ['hits', 'asc'],
    ];

    private const HOT_FIELDS = [
        'manga_id', 'manga_name', 'manga_pic', 'manga_blurb', 'manga_remarks', 'manga_score', 'manga_time', 'manga_hits_month', 'type_id',
    ];

    private const LATEST_FIELDS = [
        'manga_id', 'manga_name', 'manga_pic', 'manga_blurb', 'manga_remarks', 'manga_score', 'manga_points', 'manga_time', 'type_id',
    ];

    private const HOT_BY = ['hits', 'hits_day', 'hits_week', 'hits_month', 'time'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly LegacySuggest $suggest,
        private readonly LegacyReadPopedom $popedom,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'get_list'    => $this->getList($request),
            'get_detail'  => $this->getDetail($request),
            'get_chapter' => $this->getChapter($request),
            'get_hot'     => $this->getHot($request),
            'get_latest'  => $this->getLatest($request),
            'suggest'     => $this->suggest->handle('manga', $request),
            default       => null,
        };
    }

    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $page  = self::intParam($params, 'page', 0);
        $page  = $page < 1 ? 1 : $page;
        $limit = self::intParam($params, 'limit', 0);
        $limit = $limit < 1 ? 20 : $limit;

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('manga')->where('status', 1)->whereNull('recycled_at'));
        $tid   = self::intParam($params, 't', 0);
        if ($tid > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $tid)->whereOr('type_id_1', $tid));
        }
        if (!empty($params['ids']) && is_scalar($params['ids'])) {
            $query->whereIn('id', self::inList((string) $params['ids']));
        }
        if (!empty($params['wd']) && is_scalar($params['wd'])) {
            $query->whereLike('name', '%' . trim((string) $params['wd']) . '%');
        }

        [$column, $dir] = self::ORDERS[self::strParam($params, 'order')] ?? self::ORDERS['manga_time desc'];

        $total = (clone $query)->count();
        $rows  = $query->order($column, $dir)->order('id', $dir)->limit($limit * ($page - 1), $limit)->select()->toArray();

        $types = $this->support->typeList();
        $list  = [];
        foreach ($this->rows->rows('manga', $rows, ['*']) as $v) {
            $v['type_is_vip_exclusive'] = $this->support->isVipExclusive((int) $v['type_id']);
            if ((int) $v['type_id'] !== 0) {
                $v['type']   = $types[(int) $v['type_id']]                 ?? null;
                $v['type_1'] = $types[(int) ($v['type']['type_pid'] ?? 0)] ?? null;
            }
            if ((int) $v['group_id'] !== 0) {
                $v['group'] = $this->support->groupRow((int) $v['group_id']);
            }
            if ((string) $v['manga_pic'] !== '') {
                $v['manga_pic'] = LegacyApiSupport::imageUrl($v['manga_pic']);
            }
            $v['manga_link'] = $this->detailLink($v);
            $list[]          = $v;
        }

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $list,
        ]);
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['id'], $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        // v10 `if (!empty($param['id'])) $where['manga_id'] = ...`：`id=0`
        // 通过校验（`require` 认 `'0'`）但不加 id 条件，`infoData()` 按
        // `manga_status=1` 取到第一条——照抄（按主键升序）。
        $id   = self::intParam($params, 'id', 0);
        $info = $this->activeInfo(empty($params['id']) ? null : $id);
        if ($info === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $info['manga_pic']       = LegacyApiSupport::imageUrl($info['manga_pic']);
        $info['manga_pic_thumb'] = LegacyApiSupport::imageUrl($info['manga_pic_thumb']);
        $info['manga_pic_slide'] = LegacyApiSupport::imageUrl($info['manga_pic_slide']);
        $info['manga_link']      = $this->detailLink($info);

        if (isset($info['manga_page_list']) && is_array($info['manga_page_list'])) {
            foreach ($info['manga_page_list'] as $sid => $grp) {
                foreach ($grp['urls'] as $nid => $ep) {
                    $info['manga_page_list'][$sid]['urls'][$nid]['play_link'] = $this->support->episodeLink(
                        'manga_chapter',
                        (int) $info['manga_id'],
                        (string) $info['manga_en'],
                        (int) $info['type_id'],
                        max(1, (int) $sid),
                        max(1, (int) $nid),
                    );
                }
            }
        }

        unset($info['manga_chapter_url'], $info['manga_chapter_from']);

        $fav                 = $this->support->favState($this->support->currentUserId($request), 12, (int) $info['manga_id']);
        $info['is_fav']      = $fav['is_fav'];
        $info['fav_ulog_id'] = $fav['fav_ulog_id'];

        return LegacyApiEnvelope::ok($info, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `get_chapter`：`id` 必填；`sid`/`nid` 默认 1、小于 1 取 1；阅读
     * 权限照抄 `check_user_popedom($type_id, 3, ..., 'manga_play', $info)`
     * （{@see LegacyReadPopedom}）；无权限时 `images` 为空数组。
     */
    private function getChapter(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['id'], $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $id  = self::intParam($params, 'id', 0);
        $sid = max(1, self::intParam($params, 'sid', 1));
        $nid = max(1, self::intParam($params, 'nid', 1));

        $info = $this->activeInfo($id);
        if ($info === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $popedom = $this->popedom->check('manga', $this->support->currentUserId($request), (int) $info['type_id'], $id, $this->popedom->points('manga', $info), $sid, $nid);

        $grp = $info['manga_page_list'][$sid] ?? null;
        if (!is_array($grp) || $grp['urls'] === []) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/chapter_not_found'));
        }
        $ep = $grp['urls'][$nid] ?? null;
        if (!is_array($ep)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/manga_ep_not_found'));
        }

        $epTotal = (int) $grp['url_count'];
        $name    = ($ep['name'] !== '' && $ep['name'] !== '0') ? $ep['name'] : '第' . $nid . '话';

        // v11 章节图片清单在 `manga_chapter.pages`（JSON 数组）；非空时优先用
        // 它，空时回落 v10 口径——把该话地址按逗号切成图片（第 16 节偏离表）。
        $pieces = $this->chapterPages($id, $sid, $nid);
        if ($pieces === [] && $ep['url'] !== '' && $ep['url'] !== '0') {
            $pieces = explode(',', $ep['url']);
        }

        $images = [];
        if ($pieces !== []) {
            foreach ($pieces as $piece) {
                $piece = trim($piece);
                if ($piece !== '') {
                    $images[] = LegacyApiSupport::imageUrl($piece);
                }
            }
        }

        $canRead = $popedom['code'] === 1 ? 1 : 0;

        return LegacyApiEnvelope::ok([
            'can_read'      => $canRead,
            'deny_code'     => $popedom['code'],
            'deny_msg'      => $canRead === 1 ? '' : $popedom['msg'],
            'points_hint'   => $popedom['points'] ?? 0,
            'manga_id'      => $id,
            'manga_name'    => (string) $info['manga_name'],
            'manga_jumpurl' => (string) $info['manga_jumpurl'],
            'sid'           => $sid,
            'nid'           => $nid,
            'episode_name'  => $name,
            'episode_total' => $epTotal,
            'has_prev'      => $nid     > 1,
            'has_next'      => $epTotal > 0 && $nid < $epTotal,
            'images'        => $canRead === 1 ? $images : [],
        ], 'ok');
    }

    /**
     * 第 `$sid` 组（按 v11 `sid` 升序的位置，1 起，同 `manga_page_list` 的
     * 组键）第 `$nid` 话（组内按 `nid` 升序的位置，1 起）的 `pages`。
     *
     * @return array<int, string>
     */
    private function chapterPages(int $mangaId, int $sid, int $nid): array
    {
        $rows = Db::name('manga_chapter')->where('manga_id', $mangaId)->order('sid', 'asc')->order('nid', 'asc')
            ->field('sid, pages')->select()->toArray();

        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['sid']][] = $row['pages'];
        }
        $group = array_values($groups)[$sid - 1] ?? [];
        $raw   = $group[$nid - 1]                ?? null;
        $pages = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($pages) ? array_values(array_map(static fn (mixed $p): string => is_scalar($p) ? (string) $p : '', $pages)) : [];
    }

    /**
     * v10 `Manga::infoData(['manga_status'=>1, 'manga_id'=>...])`：整行之后
     * 依次追加 `manga_page_list`/`manga_page_total`（章节地址非空时）与
     * {@see LegacyApiSupport::decorateInfo()} 的派生键。`$id=null` 表示不加
     * id 条件（见 {@see getDetail()}）。
     *
     * @return array<string, mixed>|null
     */
    private function activeInfo(?int $id): ?array
    {
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('manga')->where('status', 1)->whereNull('recycled_at'));
        if ($id !== null) {
            $query->where('id', $id);
        }

        /** @var array<string, mixed>|null $row */
        $row = $query->order('id', 'asc')->find();
        if ($row === null) {
            return null;
        }

        $info = $this->rows->row('manga', $row);
        if ((string) $info['manga_chapter_url'] !== '' && (string) $info['manga_chapter_url'] !== '0') {
            $info['manga_page_list']  = LegacyPlayList::manga((string) $info['manga_chapter_from'], (string) $info['manga_chapter_url']);
            $info['manga_page_total'] = count($info['manga_page_list']);
        }

        return $this->support->decorateInfo('manga', $info);
    }

    private function getHot(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 6);
        $start  = self::intParam($params, 'start', 0);
        $by     = self::strParam($params, 'by', 'hits_month');
        if (!in_array($by, self::HOT_BY, true)) {
            $by = 'hits_month';
        }

        $column = LegacyContentRows::column('manga', 'manga_' . $by) ?? 'hits_month';
        $rows   = self::tp5Limited($this->typeVisibility->excludeDisabled(LegacyContentFilter::table('manga')->where('status', 1))->order($column, 'desc')->order('id', 'desc'), $start, $num);

        $list = $this->rows->rows('manga', $rows, self::HOT_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['manga_pic']       = LegacyApiSupport::imageUrl($v['manga_pic']);
            $list[$i]['manga_time_text'] = LegacyApiSupport::monthDay((int) $v['manga_time']);
            $list[$i]['manga_link']      = $this->detailLink($v);
        }

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private function getLatest(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 24);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;

        $rows = self::tp5Limited($this->typeVisibility->excludeDisabled(LegacyContentFilter::table('manga')->where('status', 1))->order('updated_at', 'desc')->order('id', 'desc'), $start, $num);

        $list = $this->rows->rows('manga', $rows, self::LATEST_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['manga_pic']       = LegacyApiSupport::imageUrl($v['manga_pic']);
            $list[$i]['manga_time_text'] = LegacyApiSupport::monthDay((int) $v['manga_time']);
            $list[$i]['manga_link']      = $this->detailLink($v);
        }
        $list = $this->support->appendVipExclusive($list);

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('manga', (int) $v['manga_id'], (string) ($v['manga_en'] ?? ''), (int) ($v['type_id'] ?? 0));
    }
}
