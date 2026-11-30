<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\db\Query;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Role.php`（挂 `PublicApi` trait，5 个公开
 * 方法）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 * 全部动作游客可访问。
 *
 * **过滤条件照抄 v10**：`get_list`/`get_recommend` 只取 `role_status=1`；
 * `get_detail` **不看 `role_status`**；关联视频（`vod_name`/`vod_info`）
 * 按 id 直查、不看视频状态。v10 角色没有回收站，v11 进了回收站的角色视同
 * 已删除，一律排除（第 16 节偏离表）。
 */
final class LegacyRoleApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Role.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'role_id' => 'require|number|between:1,' . self::MAX,
        'offset'  => 'number|between:0,' . self::MAX,
        'limit'   => 'number|between:1,500',
        'rid'     => 'number|between:1,' . self::MAX,
        'name'    => 'max:50',
        'letter'  => 'max:1',
        'level'   => 'max:50',
        'actor'   => 'max:128',
        'orderby' => 'in:id,time,time_add,hits,hits_day,hits_week,hits_month,score,up,down,level',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'rid', 'name', 'letter', 'level', 'actor', 'orderby'];

    private const LIST_FIELDS = [
        'role_id', 'role_name', 'role_en', 'role_pic', 'role_actor', 'role_remarks', 'role_content', 'role_rid', 'role_letter', 'role_level',
        'role_hits', 'role_hits_day', 'role_hits_week', 'role_hits_month', 'role_score', 'role_time', 'role_time_add',
    ];

    private const LIST_BY = ['id', 'time', 'time_add', 'hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'up', 'down', 'level'];

    private const RECOMMEND_FIELDS = [
        'role_id', 'role_name', 'role_en', 'role_pic', 'role_actor', 'role_remarks', 'role_rid', 'role_hits', 'role_hits_month', 'role_score', 'role_time',
    ];

    private const RECOMMEND_BY = ['hits', 'hits_day', 'hits_week', 'hits_month', 'time', 'score'];

    private const VOD_INFO_FIELDS = [
        'vod_id', 'vod_name', 'vod_sub', 'vod_pic', 'vod_remarks', 'vod_duration', 'vod_score', 'vod_year', 'vod_area', 'vod_class', 'type_id', 'type_id_1',
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly LegacySuggest $suggest,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'         => self::emptyIndex(),
            'get_list'      => $this->getList($request),
            'get_detail'    => $this->getDetail($request),
            'get_recommend' => $this->getRecommend($request),
            'suggest'       => $this->suggest->handle('role', $request),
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

        $query = LegacyContentFilter::table('role')->where('status', 1)->whereNull('recycled_at');
        if (self::hasText($params, 'rid')) {
            $query->where('vod_id', self::intParam($params, 'rid', 0));
        }
        if (self::hasText($params, 'name')) {
            $like = '%' . LegacyApiSupport::formatSqlString($params['name']) . '%';
            $query->where(static fn (Query $q) => $q->whereLike('name', $like)->whereOr('en', 'like', $like));
        }
        if (self::hasText($params, 'letter')) {
            $query->where('letter', strtoupper(substr(LegacyApiSupport::formatSqlString($params['letter']), 0, 1)));
        }
        if (self::hasText($params, 'level')) {
            $query->whereIn('level', self::inList(LegacyApiSupport::formatSqlString($params['level'])));
        }
        if (self::hasText($params, 'actor')) {
            $query->whereLike('actor_name', '%' . LegacyApiSupport::formatSqlString($params['actor']) . '%');
        }

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $by = self::strParam($params, 'orderby');
            $by = in_array($by, self::LIST_BY, true) ? $by : 'time';
            // v10 这里直接 `Db::name('role')->limit($offset, $limit)`（不经
            // `getListByCond()` 的 max(1,...) 夹取），`limit=` 空串时同样
            // 落入 ThinkPHP 5 `LIMIT <offset>` 语义。
            $rows = self::tp5Limited($query->order(LegacyContentRows::column('role', 'role_' . $by) ?? 'updated_at', 'desc')->order('id', 'desc'), $offset, $limit);
            $list = $this->rows->rows('role', $rows, self::LIST_FIELDS);
            foreach ($list as $i => $v) {
                $list[$i]['role_pic']  = LegacyApiSupport::imageUrl($v['role_pic']);
                $list[$i]['role_link'] = $this->detailLink($v);
            }

            $rids   = array_values(array_unique(array_filter(array_map(static fn (array $v): int => (int) $v['role_rid'], $list))));
            $titles = $rids === [] ? [] : Db::name('vod')->whereIn('id', $rids)->column('name', 'id');
            foreach ($list as $i => $v) {
                $rid                  = (int) $v['role_rid'];
                $list[$i]['vod_name'] = ($rid !== 0 && isset($titles[$rid])) ? (string) $titles[$rid] : '';
            }
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['role_id'], $params)) !== null) {
            return $fail;
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('role')->where('id', self::intParam($params, 'role_id', 0))->whereNull('recycled_at')->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/data_not_found'));
        }

        $res              = $this->rows->row('role', $row);
        $res['role_pic']  = LegacyApiSupport::imageUrl($res['role_pic']);
        $res['role_link'] = $this->detailLink($res);

        $res['vod_info'] = null;
        $rid             = (int) $res['role_rid'];
        if ($rid !== 0) {
            /** @var array<string, mixed>|null $vod */
            $vod = Db::name('vod')->where('id', $rid)->find();
            if ($vod !== null) {
                $info             = $this->rows->row('vod', $vod, self::VOD_INFO_FIELDS);
                $info['vod_pic']  = LegacyApiSupport::imageUrl($info['vod_pic']);
                $info['vod_link'] = $this->support->contentLink('vod', (int) $info['vod_id'], (string) $vod['en'], (int) $info['type_id']);
                $res['vod_info']  = $info;
            }
        }

        if ((string) $res['role_content'] !== '' && (string) $res['role_content'] !== '0') {
            $res['role_content'] = LegacyApiSupport::contentImages((string) $res['role_content']);
        }

        return LegacyApiEnvelope::ok($res, LegacyLang::t('obtain_ok'));
    }

    private function getRecommend(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 8);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;
        $by     = self::strParam($params, 'by', 'time');
        $rid    = self::intParam($params, 'rid', 0);
        $level  = self::strParam($params, 'level');
        if (!in_array($by, self::RECOMMEND_BY, true)) {
            $by = 'time';
        }

        $query = LegacyContentFilter::table('role')->where('status', 1)->whereNull('recycled_at');
        if ($rid > 0) {
            $query->where('vod_id', $rid);
        }
        if (!empty($level)) {
            $query->whereIn('level', self::inList($level));
        }
        $column = LegacyContentRows::column('role', 'role_' . $by) ?? 'updated_at';

        $list = $this->rows->rows('role', self::tp5Limited($query->order($column, 'desc')->order('id', 'desc'), $start, $num), self::RECOMMEND_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['role_pic']  = LegacyApiSupport::imageUrl($v['role_pic']);
            $list[$i]['role_link'] = $this->detailLink($v);
        }

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('role', (int) $v['role_id'], (string) ($v['role_en'] ?? ''));
    }
}
