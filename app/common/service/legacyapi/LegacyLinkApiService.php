<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\db\Query;
use think\Response;

/**
 * v10 `api.php/link/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 16 节新增控制器）：v10 `application/api/controller/
 * Link.php`，`mac_link` 表（`application/install/sql/install.sql`）。
 *
 * 只有 `index`/`get_list` 两个公开动作，逐列映射见
 * {@see LegacyContentRows::COLUMNS}['link']。
 *
 * **偏离表 D34**（v11 无 v10 对应列）：v11 `link` 表比 v10 `mac_link` 多一列
 * `status`（阶段 12C 后台管理新增，管理员启停用，默认 1 兼容既有数据，
 * `database/migrations/20260918001101_add_status_to_link_and_vod_play_fail.php`）。
 * v10 `get_list` 没有这一列、天然不按它过滤；但 v10 校验场景里也没有
 * `status` 这个客户端可控参数——本类因此按 v11 原生 `LinkService::
 * publicList()` 同样的口径，默认只出「已启用」（`status=1`）的行，不对外暴露
 * 成筛选参数（与 D15/D23 的 Website 先例不同：`website_status` 在 v10 里本来
 * 就存在且默认不过滤，是"v10 既有列的默认过滤语义"问题；这里是"v11 独有的新
 * 增列"，没有对应的 v10 既定行为可以照抄，选择与 v11 自身对外只读接口一致）。
 */
final class LegacyLinkApiService extends AbstractLegacyApiService
{
    private const RULES = [
        'offset'     => 'number|between:0,9223372036854775807',
        'limit'      => 'number|between:1,500',
        'id'         => 'number|between:1,9223372036854775807',
        'type'       => 'number|between:1,9223372036854775807',
        'name'       => 'max:100',
        'sort'       => 'number|between:1,9223372036854775807',
        'time_start' => 'number|between:1,9223372036854775807',
        'time_end'   => 'number|between:1,9223372036854775807',
        'orderby'    => 'in:id,time,time_add',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'id', 'type', 'name', 'sort', 'time_start', 'time_end', 'orderby'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'    => self::emptyIndex(),
            'get_list' => $this->getList($request),
            default    => null,
        };
    }

    /**
     * v10 `Link::get_list()` → `model('Link')->getListByCond()`（
     * `application/common/model/Base.php`）：`id`/`type`/`sort` 精确匹配，
     * `name` 模糊，`time_start`/`time_end` 都是闭区间（`between`/`<=`/
     * `>=`，与 Actor/Topic/Website 的严格 `</>` 不同，不能复用
     * `strictTimeRange()`），`orderby` 拼出的排序串不含主键列
     * （`link_id`）时 `getListByCond()` 自动追加 `, link_id DESC` 兜底
     * （同 Website 既定的 id 兜底排序），默认 `link_time DESC`（v11
     * `updated_at`）。`offset`/`limit` 经 `getListByCond()` 用
     * `max(0,...)`/`max(1,...)` 钳制，不是 `tp5Limited()` 那套
     * `Db::table()->limit()` 的负值/零值语义。输出行的 `name`/`logo`/
     * `url` 三列 `htmlspecialchars(ENT_QUOTES, 'UTF-8')` 逐字段照抄。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);

        $query = LegacyContentFilter::table('link')->where('status', 1);

        if (isset($params['id'])) {
            $query->where('id', self::intParam($params, 'id', 0));
        }
        if (isset($params['type'])) {
            $query->where('type', self::intParam($params, 'type', 0));
        }
        if (isset($params['sort'])) {
            $query->where('sort', self::intParam($params, 'sort', 0));
        }
        if (self::hasText($params, 'name')) {
            $query->whereLike('name', '%' . LegacyApiSupport::formatSqlString($params['name']) . '%');
        }
        $this->timeRange($query, $params);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('link', 'link_' . $orderby) ?? 'updated_at') : 'updated_at';
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }
            $rows = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = array_map($this->escape(...), $this->rows->rows('link', $rows, ['*']));
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `link_time` 闭区间过滤：都给 → `between`（闭区间），只给一个 →
     * `<=`/`>=`（均含端点，与 {@see AbstractLegacyApiService::
     * strictTimeRange()} 的严格 `</>` 不同）。
     *
     * @param array<string, mixed> $params
     */
    private function timeRange(Query $query, array $params): void
    {
        $start = isset($params['time_start']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_start', 0)) : null;
        $end   = isset($params['time_end']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_end', 0)) : null;

        if ($start !== null && $end !== null) {
            $query->whereBetween('updated_at', [$start, $end]);
        } elseif ($end !== null) {
            $query->where('updated_at', '<=', $end);
        } elseif ($start !== null) {
            $query->where('updated_at', '>=', $start);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function escape(array $row): array
    {
        $row['link_name'] = htmlspecialchars((string) $row['link_name'], ENT_QUOTES, 'UTF-8');
        $row['link_logo'] = htmlspecialchars((string) $row['link_logo'], ENT_QUOTES, 'UTF-8');
        $row['link_url']  = htmlspecialchars((string) $row['link_url'], ENT_QUOTES, 'UTF-8');

        return $row;
    }
}
