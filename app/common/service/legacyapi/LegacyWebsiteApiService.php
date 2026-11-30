<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Website.php`（挂 `PublicApi` trait，4 个
 * 公开方法）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 * 全部动作游客可访问。
 *
 * - `get_list`：`getCountByCond()`/`getListByCond()`，**不默认按
 *   `website_status` 过滤**（显式传 `status` 才过滤），行是整行（`*`），
 *   不追加任何键。v10 校验场景里**没有 `orderby`**，原值直接拼进
 *   `ORDER BY`；v11 只接受能映射到 v10 `mac_website` 列的取值，其余回落
 *   默认 `website_time DESC`（第 16 节偏离表「安全」）。
 * - `get_detail`：`website_status=1`。
 *
 * v10 网址没有回收站，v11 进了回收站的网址视同已删除，一律排除（第 16 节
 * 偏离表）。
 */
final class LegacyWebsiteApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Website.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'website_id' => 'require|number|between:1,' . self::MAX,
        'offset'     => 'number|between:0,' . self::MAX,
        'limit'      => 'number|between:1,500',
        'type_id'    => 'number|between:1,100',
        'name'       => 'max:20',
        'sub'        => 'max:20',
        'en'         => 'max:20',
        'status'     => 'number|between:1,9',
        'letter'     => 'max:1',
        'area'       => 'max:10',
        'lang'       => 'max:10',
        'level'      => 'number|between:1,9',
        'start_time' => 'number|between:1,' . self::MAX,
        'end_time'   => 'number|between:1,' . self::MAX,
        'tag'        => 'max:20',
    ];

    /** v10 场景原样（含规则里不存在的 `time`，不产生任何校验）。 */
    private const SCENE_LIST = ['offset', 'limit', 'type_id', 'name', 'sub', 'en', 'status', 'letter', 'area', 'lang', 'level', 'time', 'tag'];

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
            'index'      => self::emptyIndex(),
            'get_list'   => $this->getList($request),
            'get_detail' => $this->getDetail($request),
            'suggest'    => $this->suggest->handle('website', $request),
            default      => null,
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

        $query = LegacyContentFilter::table('website')->whereNull('recycled_at');
        foreach (['type_id' => 'type_id', 'status' => 'status', 'level' => 'level'] as $param => $column) {
            if (isset($params[$param])) {
                $query->where($column, self::intParam($params, $param, 0));
            }
        }
        foreach (['name', 'sub', 'en', 'area', 'lang'] as $col) {
            if (self::hasText($params, $col)) {
                $query->whereLike($col, '%' . LegacyApiSupport::formatSqlString($params[$col]) . '%');
            }
        }
        if (isset($params['letter']) && is_scalar($params['letter']) && strlen((string) $params['letter']) === 1) {
            $query->where('letter', (string) $params['letter']);
        }
        if (self::hasText($params, 'tag')) {
            LegacyContentFilter::dictLike($query, 'content_tag', 'tag', 'tag_id', 11, LegacyApiSupport::formatSqlString($params['tag']));
        }
        self::strictTimeRange($query, $params);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('website', 'website_' . $orderby) ?? 'updated_at') : 'updated_at';
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }

            $rows = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->rows->rows('website', $rows, ['*']);
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['website_id'], $params)) !== null) {
            return $fail;
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('website')->where('id', self::intParam($params, 'website_id', 0))->where('status', 1)->whereNull('recycled_at')->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/data_not_found'));
        }

        $res                 = $this->rows->row('website', $row);
        $res['website_pic']  = LegacyApiSupport::imageUrl($res['website_pic']);
        $res['website_logo'] = LegacyApiSupport::imageUrl($res['website_logo']);
        $res['website_link'] = $this->support->contentLink('website', (int) $res['website_id'], (string) $res['website_en'], (int) $res['type_id']);

        $types  = $this->support->typeList();
        $typeId = (int) $res['type_id'];
        if ($typeId !== 0 && isset($types[$typeId])) {
            $res['type']        = $types[$typeId];
            $pid                = (int) $types[$typeId]['type_pid'];
            $res['type_1']      = ($pid !== 0 && isset($types[$pid])) ? $types[$pid] : [];
            $res['type_link']   = $this->support->typeLink($res['type']);
            $res['type_1_link'] = $res['type_1'] !== [] ? $this->support->typeLink($res['type_1']) : '';
        } else {
            $res['type']        = [];
            $res['type_1']      = [];
            $res['type_link']   = '';
            $res['type_1_link'] = '';
        }

        return LegacyApiEnvelope::ok($res, LegacyLang::t('obtain_ok'));
    }
}
