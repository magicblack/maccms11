<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Actor.php`（挂 `PublicApi` trait，5 个公开
 * 方法）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 * 全部动作游客可访问。
 *
 * **过滤条件照抄 v10**：`get_list`/`get_detail` 按 `actor_status IN (0,1)`
 * （v10 源码注释：采集入库常见 `actor_status=0`，有意一并展示）；
 * `get_recommend` 只取 `actor_status=1`。v10 演员没有回收站，v11 进了回收站
 * 的演员视同已删除，四个动作一律排除（第 16 节偏离表）。
 */
final class LegacyActorApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Actor.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'actor_id'   => 'require|number|between:1,' . self::MAX,
        'offset'     => 'number|between:0,' . self::MAX,
        'limit'      => 'number|between:1,500',
        'id'         => 'number|between:1,' . self::MAX,
        'type_id'    => 'number|between:1,' . self::MAX,
        'sex'        => 'in:男,女',
        'area'       => 'max:255',
        'letter'     => 'max:1',
        'level'      => 'max:1',
        'name'       => 'max:64',
        'blood'      => 'max:10',
        'starsign'   => 'max:255',
        'time_end'   => 'number|between:1,' . self::MAX,
        'time_start' => 'number|between:1,' . self::MAX,
        'orderby'    => 'in:hits,hits_month,hits_week,hits_day,time,level',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'id', 'type_id', 'sex', 'area', 'letter', 'level', 'name', 'blood', 'starsign', 'orderby'];

    private const LIST_FIELDS = [
        'actor_id', 'actor_name', 'actor_en', 'actor_alias', 'actor_sex', 'actor_pic', 'actor_remarks', 'actor_hits', 'actor_hits_month',
        'actor_hits_week', 'actor_hits_day', 'actor_time', 'type_id',
    ];

    private const RECOMMEND_FIELDS = ['actor_id', 'actor_name', 'actor_pic', 'actor_sex', 'actor_area', 'actor_hits', 'actor_hits_month', 'actor_time'];

    private const RECOMMEND_BY = ['hits', 'hits_day', 'hits_week', 'hits_month', 'time'];

    /** v10 `get_list` 的 `LIKE` 过滤：参数名 => v11 列。 */
    private const LIKE_FILTERS = ['area' => 'area', 'letter' => 'letter', 'level' => 'level', 'name' => 'name', 'blood' => 'blood', 'starsign' => 'starsign'];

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
            'suggest'       => $this->suggest->handle('actor', $request),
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

        $query = LegacyContentFilter::table('actor')->whereIn('status', [0, 1])->whereNull('recycled_at');
        $tid   = self::intParam($params, 'type_id', 0);
        if ($tid > 0) {
            $query->where('type_id', $tid);
        }
        if (isset($params['sex'])) {
            $query->where('sex', is_scalar($params['sex']) ? (string) $params['sex'] : '');
        }
        foreach (self::LIKE_FILTERS as $param => $column) {
            if (self::hasText($params, $param)) {
                $query->whereLike($column, '%' . LegacyApiSupport::formatSqlString($params[$param]) . '%');
            }
        }
        self::strictTimeRange($query, $params);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('actor', 'actor_' . $orderby) ?? 'updated_at') : 'updated_at';

            $rows = $query->order($column, 'desc')->order('id', 'desc')->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->rows->rows('actor', $rows, self::LIST_FIELDS);
            foreach ($list as $i => $v) {
                $list[$i]['actor_pic']  = LegacyApiSupport::imageUrl($v['actor_pic']);
                $list[$i]['actor_link'] = $this->detailLink($v);
            }
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['actor_id'], $params)) !== null) {
            return $fail;
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('actor')->where('id', self::intParam($params, 'actor_id', 0))->whereIn('status', [0, 1])->whereNull('recycled_at')->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/data_not_found'));
        }

        $res              = $this->rows->row('actor', $row);
        $res['actor_pic'] = LegacyApiSupport::imageUrl($res['actor_pic']);
        // v10 `mac_actor` 没有 `actor_pic_thumb` 列，`$res['actor_pic_thumb'] ?? ''`
        // 恒得空串，于是详情里总会多出一个空的 `actor_pic_thumb` 键——照抄。
        $res['actor_pic_thumb'] = '';
        $res['actor_link']      = $this->detailLink($res);

        return LegacyApiEnvelope::ok($res, LegacyLang::t('obtain_ok'));
    }

    private function getRecommend(Request $request): Response
    {
        $params = self::params($request);
        $ids    = self::strParam($params, 'ids');
        $num    = self::cappedNum($params, 'num', 8);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;
        $by     = self::strParam($params, 'by', 'time');
        if (!in_array($by, self::RECOMMEND_BY, true)) {
            $by = 'time';
        }

        $query = LegacyContentFilter::table('actor')->where('status', 1)->whereNull('recycled_at');
        if (!empty($ids)) {
            $query->whereIn('id', array_map('intval', explode(',', $ids)));
        }
        $column = LegacyContentRows::column('actor', 'actor_' . $by) ?? 'updated_at';

        $list = $this->rows->rows('actor', self::tp5Limited($query->order($column, 'desc')->order('id', 'desc'), $start, $num), self::RECOMMEND_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['actor_pic']  = LegacyApiSupport::imageUrl($v['actor_pic']);
            $list[$i]['actor_link'] = $this->detailLink($v);
        }

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('actor', (int) $v['actor_id'], (string) ($v['actor_en'] ?? ''), (int) ($v['type_id'] ?? 0));
    }
}
