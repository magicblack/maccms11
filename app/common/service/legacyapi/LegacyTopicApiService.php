<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Topic.php`（挂 `PublicApi` trait，5 个公开
 * 方法）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 * 全部动作游客可访问；登录态只影响 `get_detail` 的收藏标记。
 *
 * **照抄 v10 的两个特殊形状**：
 * - `get_detail` 查不到时**不是失败**：`{"code":1,"msg":"获取成功","info":null}`；
 *   也不看 `topic_status`。
 * - `get_recommend` 传 `ids` 时按格子顺序返回，无效/未审核的格子是
 *   `topic_empty=1` 的占位行。
 *
 * v10 专题没有回收站，v11 进了回收站的专题视同已删除，一律排除（第 16 节
 * 偏离表）。
 */
final class LegacyTopicApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Topic.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'topic_id'   => 'require|number|between:0,' . self::MAX,
        'offset'     => 'number|between:0,' . self::MAX,
        'limit'      => 'number|between:1,500',
        'time_start' => 'number|between:0,' . self::MAX,
        'time_end'   => 'number|between:0,' . self::MAX,
        'orderby'    => 'in:id,time,time_add,score,hits,hits_day,hits_week,hits_month,up,down,level',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'orderby', 'time_start', 'time_end'];

    private const LIST_FIELDS = [
        'topic_id', 'topic_name', 'topic_en', 'topic_sub', 'topic_pic', 'topic_pic_slide', 'topic_blurb', 'topic_rel_vod', 'topic_content',
        'topic_time', 'topic_hits', 'topic_up', 'topic_down',
    ];

    private const RECOMMEND_FIELDS = [
        'topic_id', 'topic_name', 'topic_en', 'topic_sub', 'topic_pic', 'topic_pic_slide', 'topic_blurb', 'topic_rel_vod', 'topic_time', 'topic_hits',
    ];

    private const REL_VOD_FIELDS = [
        'vod_id', 'vod_name', 'vod_en', 'vod_pic', 'vod_actor', 'vod_director', 'vod_blurb', 'vod_remarks', 'vod_duration', 'vod_score',
        'vod_year', 'vod_area', 'vod_class', 'type_id', 'type_id_1',
    ];

    private const REL_ART_FIELDS = ['art_id', 'type_id', 'art_name', 'art_sub', 'art_en', 'art_pic', 'art_blurb', 'art_remarks', 'art_time'];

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
            'suggest'       => $this->suggest->handle('topic', $request),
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

        $query = LegacyContentFilter::table('topic')->where('status', 1)->whereNull('recycled_at');
        self::strictTimeRange($query, $params);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('topic', 'topic_' . $orderby) ?? 'updated_at') : 'updated_at';
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }

            $rows = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->rows->rows('topic', $rows, self::LIST_FIELDS);
            foreach ($list as $i => $v) {
                $list[$i]['topic_pic']       = LegacyApiSupport::imageUrl($v['topic_pic']);
                $list[$i]['topic_link']      = $this->detailLink($v);
                $rel                         = (string) $v['topic_rel_vod'];
                $list[$i]['topic_rel_count'] = $rel === '' ? 0 : count(array_filter(explode(',', $rel)));
            }
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['topic_id'], $params)) !== null) {
            return $fail;
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('topic')->where('id', self::intParam($params, 'topic_id', 0))->whereNull('recycled_at')->find();
        if ($row === null) {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('obtain_ok'), 'info' => null]);
        }

        $result              = $this->rows->row('topic', $row);
        $result['topic_pic'] = LegacyApiSupport::imageUrl($result['topic_pic']);

        if ((string) $result['topic_rel_vod'] !== '' && (string) $result['topic_rel_vod'] !== '0') {
            $result['topic_rel_vod'] = $this->relRows('vod', (string) $result['topic_rel_vod'], self::REL_VOD_FIELDS);
        }
        if ((string) $result['topic_rel_art'] !== '' && (string) $result['topic_rel_art'] !== '0') {
            $result['topic_rel_art'] = $this->relRows('art', (string) $result['topic_rel_art'], self::REL_ART_FIELDS);
        }

        $tid                   = (int) $result['topic_id'];
        $fav                   = $this->support->favState($this->support->currentUserId($request), 3, $tid);
        $result['is_fav']      = $fav['is_fav'];
        $result['fav_ulog_id'] = $fav['fav_ulog_id'];
        $result['user_has_up'] = LegacyApiSupport::hasDigg($request, 3, $tid);

        return LegacyApiEnvelope::ok($result, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 逐个 id `Db::table('mac_<kind>')->where([<kind>_id => $item])->find()`：
     * 按逗号串原顺序（重复 id 重复出现），查不到的跳过，不看内容状态。
     *
     * @param 'vod'|'art'        $kind
     * @param array<int, string> $fields
     *
     * @return array<int, array<string, mixed>>
     */
    private function relRows(string $kind, string $csv, array $fields): array
    {
        $ids  = array_map('intval', explode(',', $csv));
        $byId = [];
        foreach (Db::name($kind)->whereIn('id', array_values(array_unique($ids)))->select()->toArray() as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $out = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $item                  = $this->rows->row($kind, $byId[$id], $fields);
            $item[$kind . '_pic']  = LegacyApiSupport::imageUrl($item[$kind . '_pic']);
            $item[$kind . '_link'] = $this->support->contentLink($kind, $id, (string) $byId[$id]['en'], (int) $item['type_id']);
            $out[]                 = $item;
        }

        return $out;
    }

    private function getRecommend(Request $request): Response
    {
        $params = self::params($request);
        $num    = max(1, min(20, self::intParam($params, 'num', 5)));
        $idsRaw = self::strParam($params, 'ids');

        if ($idsRaw !== '') {
            $ordered = [];
            foreach (explode(',', $idsRaw) as $p) {
                if (count($ordered) >= $num) {
                    break;
                }
                $ordered[] = max(0, (int) trim($p));
            }
            $ordered = array_pad($ordered, $num, 0);
            $want    = array_values(array_unique(array_filter($ordered, static fn (int $id): bool => $id > 0)));

            $byId = [];
            if ($want !== []) {
                foreach (Db::name('topic')->whereIn('id', $want)->whereNull('recycled_at')->select()->toArray() as $row) {
                    $byId[(int) $row['id']] = $row;
                }
            }

            $list = [];
            foreach ($ordered as $tid) {
                $row = $byId[$tid] ?? null;
                if ($tid <= 0 || $row === null || (int) $row['status'] !== 1) {
                    $list[] = self::placeholder();

                    continue;
                }
                $list[] = $this->recommendRow($row);
            }

            return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
        }

        $start = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;
        $by    = self::strParam($params, 'by', 'time');
        $by    = in_array($by, ['time', 'hits'], true) ? $by : 'time';

        $query = LegacyContentFilter::table('topic')->where('status', 1)->whereNull('recycled_at')
            ->order($by === 'hits' ? 'hits' : 'updated_at', 'desc')->order('id', 'desc');

        $list = array_map(fn (array $row): array => $this->recommendRow($row), self::tp5Limited($query, $start, $num));

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    /**
     * @param array<string, mixed> $row v11 行
     *
     * @return array<string, mixed>
     */
    private function recommendRow(array $row): array
    {
        $v                    = $this->rows->row('topic', $row, self::RECOMMEND_FIELDS);
        $v['topic_pic']       = LegacyApiSupport::imageUrl($v['topic_pic']);
        $v['topic_pic_slide'] = LegacyApiSupport::imageUrl($v['topic_pic_slide']);
        $v['topic_link']      = $this->detailLink($v);
        $v['topic_empty']     = 0;

        return $v;
    }

    /**
     * @return array<string, int|string>
     */
    private static function placeholder(): array
    {
        return [
            'topic_empty'     => 1,
            'topic_id'        => 0,
            'topic_name'      => '',
            'topic_en'        => '',
            'topic_sub'       => '',
            'topic_pic'       => '',
            'topic_pic_slide' => '',
            'topic_blurb'     => '',
            'topic_rel_vod'   => '',
            'topic_time'      => 0,
            'topic_hits'      => 0,
            'topic_link'      => '',
        ];
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('topic', (int) $v['topic_id'], (string) ($v['topic_en'] ?? ''));
    }
}
