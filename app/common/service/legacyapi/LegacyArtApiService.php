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
 * v10 `application/api/controller/Art.php`（挂 `PublicApi` trait，10 个公开
 * 方法：`index` 空壳 + 9 个数据动作）兼容层（阶段 19L「v10 旧入口兼容」
 * 计划批次五，设计文档第 16 节）。全部动作游客可访问；登录态只影响
 * `get_detail` 的收藏标记与 `get_read_page` 的阅读权限。
 *
 * **过滤条件逐动作照抄 v10**（第 16 节列表）：
 * - `get_list`：`getCountByCond()`/`getListByCond()`，**既不默认按
 *   `art_status` 过滤、也不过滤回收站**——只有显式传 `status` 才加条件
 *   （未审核文章对不带 `status` 的调用可见，见第 16 节「作者裁定」第 3 项，保持 v10）。
 * - `get_detail`：`infoData()`（过滤回收站，**不看 `status`**），查不到
 *   `{"code":1001,"msg":"获取失败"}`。
 * - `get_read_page`：`infoData()` + 显式 `art_status==1`。
 * - `get_hot`/`get_latest`：`Db::table()` + `art_status=1`，不过滤回收站。
 * - `digg`/`update_hits`/`update_score`：见 `LegacyContentInteraction`。
 */
final class LegacyArtApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Art.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'art_id'     => 'require|number|between:0,' . self::MAX,
        'page'       => 'number|between:1,' . self::MAX,
        'type_id'    => 'number|between:0,' . self::MAX,
        'offset'     => 'number|between:0,' . self::MAX,
        'limit'      => 'number|between:1,500',
        'orderby'    => 'in:id,time,time_add,score,hits,hits_day,hits_week,hits_month,up,down,level',
        'letter'     => 'max:1',
        'status'     => 'number|between:1,10',
        'name'       => 'max:100',
        'sub'        => 'max:100',
        'blurb'      => 'max:100',
        'title'      => 'max:50',
        'content'    => 'max:100',
        'class'      => 'max:50',
        'tag'        => 'max:50',
        'level'      => 'max:50',
        'time_start' => 'number|between:1,' . self::MAX,
        'time_end'   => 'number|between:1,' . self::MAX,
    ];

    private const SCENE_LIST = [
        'type_id', 'offset', 'limit', 'tag', 'orderby', 'letter', 'status', 'name', 'sub', 'blurb', 'title', 'content', 'class',
        'level', 'time_start', 'time_end',
    ];

    private const LIST_FIELDS = [
        'art_id', 'art_name', 'art_sub', 'art_en', 'art_pic', 'art_blurb', 'art_time', 'art_time_add', 'art_hits', 'art_points',
        'art_points_detail', 'art_remarks', 'art_author', 'type_id',
    ];

    private const HOT_FIELDS = [
        'art_id', 'art_name', 'art_sub', 'art_pic', 'art_author', 'art_blurb', 'art_time', 'art_hits', 'art_hits_month', 'art_points',
        'art_remarks', 'type_id',
    ];

    private const LATEST_FIELDS = [
        'art_id', 'art_name', 'art_sub', 'art_pic', 'art_author', 'art_blurb', 'art_remarks', 'art_points', 'art_hits', 'art_time', 'type_id',
    ];

    /** v10 `get_hot` 的 `by` 白名单。 */
    private const HOT_BY = ['hits', 'hits_day', 'hits_week', 'hits_month', 'time'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly LegacyContentInteraction $interaction,
        private readonly LegacySuggest $suggest,
        private readonly LegacyReadPopedom $popedom,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'         => self::emptyIndex(),
            'get_list'      => $this->getList($request),
            'get_detail'    => $this->getDetail($request),
            'get_read_page' => $this->getReadPage($request),
            'digg'          => $this->interaction->digg('art', self::params($request), $request),
            'update_hits'   => $this->interaction->updateHits('art', self::params($request)),
            'update_score'  => $this->interaction->updateScore('art', self::params($request), $request),
            'get_hot'       => $this->getHot($request),
            'get_latest'    => $this->getLatest($request),
            'suggest'       => $this->suggest->handle('art', $request),
            default         => null,
        };
    }

    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('art'));
        $tid   = self::intParam($params, 'type_id', 0);
        if ($tid > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $tid)->whereOr('type_id_1', $tid));
        }

        $hasStart = isset($params['time_start']);
        $hasEnd   = isset($params['time_end']);
        if ($hasStart && $hasEnd) {
            $query->whereBetween('updated_at', [self::datetime(self::intParam($params, 'time_start', 0)), self::datetime(self::intParam($params, 'time_end', 0))]);
        } elseif ($hasEnd) {
            $query->where('updated_at', '<=', self::datetime(self::intParam($params, 'time_end', 0)));
        } elseif ($hasStart) {
            $query->where('updated_at', '>=', self::datetime(self::intParam($params, 'time_start', 0)));
        }

        if (isset($params['letter'])) {
            $query->where('letter', is_scalar($params['letter']) ? (string) $params['letter'] : '');
        }
        if (isset($params['status'])) {
            $query->where('status', self::intParam($params, 'status', 0));
        }
        foreach (['name', 'sub', 'blurb', 'title', 'content'] as $col) {
            if (self::hasText($params, $col)) {
                $query->whereLike($col, '%' . LegacyApiSupport::formatSqlString($params[$col]) . '%');
            }
        }
        if (self::hasText($params, 'class')) {
            LegacyContentFilter::dictLike($query, 'content_class', 'class', 'class_id', 2, LegacyApiSupport::formatSqlString($params['class']));
        }
        if (self::hasText($params, 'tag')) {
            LegacyContentFilter::dictLike($query, 'content_tag', 'tag', 'tag_id', 2, LegacyApiSupport::formatSqlString($params['tag']));
        }
        if (self::hasText($params, 'level')) {
            $query->whereIn('level', self::inList(LegacyApiSupport::formatSqlString($params['level'])));
        }

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            // 未传 orderby 时 v10 `strlen($param['orderby'])` 读未定义下标得
            // null（v10 `common.php` 把 `error_reporting` 压到
            // `E_ERROR|E_PARSE`，notice/warning 不抛），走默认
            // `art_time DESC`；`getListByCond()` 再追加 `art_id DESC`。
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('art', 'art_' . $orderby) ?? 'updated_at') : 'updated_at';
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }

            $rows  = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list  = $this->rows->rows('art', $rows, self::LIST_FIELDS);
            $types = $this->support->typeList();
            foreach ($list as $i => $v) {
                $typeId = (int) $v['type_id'];
                if ($typeId !== 0 && isset($types[$typeId])) {
                    $list[$i]['type']   = $types[$typeId];
                    $pid                = (int) $types[$typeId]['type_pid'];
                    $list[$i]['type_1'] = ($pid > 0 && isset($types[$pid])) ? $types[$pid] : ['type_id' => 0, 'type_en' => ''];
                }
                $list[$i]['art_link'] = $this->detailLink($v);
                if ((string) $v['art_pic'] !== '') {
                    $list[$i]['art_pic'] = LegacyApiSupport::imageUrl($v['art_pic']);
                }
                $list[$i]['art_time']        = date('Y-m-d H:i:s', (int) $v['art_time']);
                $list[$i]['art_read_points'] = $this->popedom->points('art', $v);
            }
            $list = $this->support->appendVipExclusive($list);
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['art_id'], $params)) !== null) {
            return $fail;
        }

        $aid  = self::intParam($params, 'art_id', 0);
        $info = $this->activeInfo($aid);
        if ($info === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('obtain_err'));
        }

        $info['art_pic']       = LegacyApiSupport::imageUrl($info['art_pic']);
        $info['art_pic_thumb'] = LegacyApiSupport::imageUrl($info['art_pic_thumb']);
        $info['art_pic_slide'] = LegacyApiSupport::imageUrl($info['art_pic_slide']);
        $info['art_link']      = $this->detailLink($info);

        $slim = [];
        foreach ($info['art_page_list'] ?? [] as $page => $row) {
            $slim[(int) $page] = ['page' => (int) $page, 'title' => $row['title'], 'note' => $row['note']];
        }
        $info['art_page_list']  = $slim;
        $info['art_page_total'] = count($slim);
        unset($info['art_content']);

        $tid              = (int) $info['type_id'];
        $info['art_prev'] = null;
        $info['art_next'] = null;
        if ($tid > 0 && $aid > 0) {
            $info['art_prev'] = $this->neighbour($tid, $aid, '<', 'desc');
            $info['art_next'] = $this->neighbour($tid, $aid, '>', 'asc');
        }

        $fav                 = $this->support->favState($this->support->currentUserId($request), 2, (int) $info['art_id']);
        $info['is_fav']      = $fav['is_fav'];
        $info['fav_ulog_id'] = $fav['fav_ulog_id'];
        $info['user_has_up'] = LegacyApiSupport::hasDigg($request, 2, (int) $info['art_id']);

        return LegacyApiEnvelope::ok($info, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `get_detail` 的上一篇/下一篇：同分类、`art_status=1`、不看回收站。
     *
     * @return array<string, mixed>|null
     */
    private function neighbour(int $typeId, int $aid, string $op, string $dir): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('art')->where('status', 1))->where('type_id', $typeId)->where('id', $op, $aid)
            ->order('id', $dir)->field('id, name, en, type_id')->find();
        if ($row === null) {
            return null;
        }

        $out             = ['art_id' => (int) $row['id'], 'art_name' => (string) $row['name'], 'art_en' => (string) $row['en']];
        $out['art_link'] = $this->support->contentLink('art', $out['art_id'], $out['art_en'], $typeId);

        return $out;
    }

    /**
     * v10 `get_read_page`：`art_id` 必填（场景只校验 `art_id`，`page` 不校验）；
     * `page` 小于 1 取 1、大于总页数取末页；阅读权限照抄 v10
     * `check_user_popedom($type_id, 3, ..., 'art_read', $info)`（见
     * {@see LegacyReadPopedom}）。
     */
    private function getReadPage(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['art_id'], $params)) !== null) {
            return $fail;
        }

        $artId = self::intParam($params, 'art_id', 0);
        $page  = max(1, self::intParam($params, 'page', 1));

        $info = $this->activeInfo($artId);
        if ($info === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }
        if ((int) $info['art_status'] !== 1) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/data_not_found'));
        }

        $popedom = $this->popedom->check('art', $this->support->currentUserId($request), (int) $info['type_id'], $artId, $this->popedom->points('art', $info), $page);

        $pageList  = $info['art_page_list'] ?? [];
        $pageTotal = count($pageList);
        if ($pageTotal < 1) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/no_content'));
        }
        $page = min($page, $pageTotal);
        $cur  = $pageList[$page] ?? null;
        if ($cur === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/page_not_found'));
        }

        $canRead = $popedom['code'] === 1 ? 1 : 0;
        $html    = ($canRead === 1 && $cur['content'] !== '' && $cur['content'] !== '0') ? LegacyApiSupport::contentImages($cur['content']) : '';

        return LegacyApiEnvelope::ok([
            'can_read'     => $canRead,
            'deny_code'    => $popedom['code'],
            'deny_msg'     => $canRead === 1 ? '' : $popedom['msg'],
            'points_hint'  => $popedom['points'] ?? 0,
            'art_id'       => $artId,
            'art_name'     => (string) $info['art_name'],
            'art_jumpurl'  => (string) $info['art_jumpurl'],
            'page'         => $page,
            'page_total'   => $pageTotal,
            'title'        => $cur['title'],
            'note'         => $cur['note'],
            'content_html' => $html,
            'has_prev'     => $page > 1,
            'has_next'     => $page < $pageTotal,
        ], 'ok');
    }

    /**
     * v10 `Art::infoData(['art_id'=>['eq',$id]], '*', 0)`：过滤回收站、不看
     * `status`；整行之后追加 `infoData()` 的派生键，正文非空时再追加
     * `art_page_list`/`art_page_total`。
     *
     * @return array<string, mixed>|null
     */
    private function activeInfo(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('art')->where('id', $id)->whereNull('recycled_at'))->find();
        if ($row === null) {
            return null;
        }

        $info = $this->support->decorateInfo('art', $this->rows->row('art', $row));
        if ((string) $info['art_content'] !== '' && (string) $info['art_content'] !== '0') {
            $info['art_page_list']  = LegacyApiSupport::artPages((string) $info['art_title'], (string) $info['art_note'], (string) $info['art_content']);
            $info['art_page_total'] = count($info['art_page_list']);
        }

        return $info;
    }

    private function getHot(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 6);
        $start  = self::intParam($params, 'start', 0);
        $typeId = self::intParam($params, 'type_id', 0);
        $by     = self::strParam($params, 'by', 'time');
        if (!in_array($by, self::HOT_BY, true)) {
            $by = 'time';
        }

        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('art')->where('status', 1));
        if ($typeId > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId));
        }
        $column = LegacyContentRows::column('art', 'art_' . $by) ?? 'updated_at';
        $rows   = self::tp5Limited($query->order($column, 'desc')->order('id', 'desc'), $start, $num);

        $list = $this->rows->rows('art', $rows, self::HOT_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['art_pic']       = LegacyApiSupport::imageUrl($v['art_pic']);
            $list[$i]['art_time_text'] = LegacyApiSupport::monthDay((int) $v['art_time']);
            $list[$i]['art_link']      = $this->detailLink($v);
        }

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private function getLatest(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 24);
        $typeId = self::intParam($params, 'type_id', 0);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;

        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('art')->where('status', 1));
        if ($typeId > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId));
        }
        $rows = self::tp5Limited($query->order('updated_at', 'desc')->order('id', 'desc'), $start, $num);

        $list = $this->rows->rows('art', $rows, self::LATEST_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['art_pic']       = LegacyApiSupport::imageUrl($v['art_pic']);
            $list[$i]['art_time_text'] = LegacyApiSupport::monthDay((int) $v['art_time']);
            $list[$i]['art_link']      = $this->detailLink($v);
        }
        $list = $this->support->appendVipExclusive($list);

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private static function datetime(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('art', (int) $v['art_id'], (string) ($v['art_en'] ?? ''), (int) ($v['type_id'] ?? 0));
    }
}
