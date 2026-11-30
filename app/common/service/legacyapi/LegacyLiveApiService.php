<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\buffer\CounterBuffer;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Live.php`（挂 `PublicApi` trait，4 个公开
 * 方法）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 * 全部动作游客可访问。
 *
 * 三种响应形状逐个照抄：`get_category` 是 `{code,msg,list}`（没有 `info`）；
 * `get_list` 是扁平的 `listData()` 形状 `{code,msg,page,pagecount,limit,total,list}`
 * （`page` 恒为 1，分页靠 `offset`）；`get_detail` 是 `{code,msg,info}`。
 *
 * `get_detail` 的点击数：v10 在查出详情**之后**同步 `setInc` 四个计数列，
 * 响应里是自增前的值；v11 走 `CounterBuffer::incr('live_hits', ...)`（同
 * `LiveCounterService`，任务包 PS D28 起 `LiveHitsFlusher` 照 v10 四列无条件累加、
 * 日/周/月不归零），响应同样是本次读到的落库值。
 */
final class LegacyLiveApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Live.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'live_id' => 'require|number|between:1,' . self::MAX,
        'cate_id' => 'number|between:0,' . self::MAX,
        'offset'  => 'number|between:0,' . self::MAX,
        'limit'   => 'number|between:1,500',
        'orderby' => 'in:sort,hits,hits_day,hits_week,time,id',
        'name'    => 'max:100',
        'level'   => 'number|between:0,9',
    ];

    private const SCENE_LIST = ['cate_id', 'offset', 'limit', 'orderby', 'name', 'level'];

    /** v10 `$orderMap`：取值 => [[v11 列, 方向], ...]。 */
    private const ORDERS = [
        'sort'      => [['sort', 'desc'], ['id', 'asc']],
        'hits'      => [['hits', 'desc']],
        'hits_day'  => [['hits_day', 'desc']],
        'hits_week' => [['hits_week', 'desc']],
        'time'      => [['updated_at', 'desc']],
        'id'        => [['id', 'desc']],
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly CounterBuffer $counterBuffer,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'        => self::emptyIndex(),
            'get_category' => $this->getCategory(),
            'get_list'     => $this->getList($request),
            'get_detail'   => $this->getDetail($request),
            default        => null,
        };
    }

    private function getCategory(): Response
    {
        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('obtain_ok'), 'list' => $this->categories()]);
    }

    /**
     * v10 `Live::categoryList(['cate_status'=>1])`：`cate_sort ASC, cate_id ASC`，
     * `mac_live_category` 原始整行。
     *
     * @return array<int, array<string, mixed>>
     */
    private function categories(): array
    {
        $rows = Db::name('live_category')->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        return $this->rows->rows('live_category', $rows, ['*']);
    }

    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);
        $limit  = $limit !== 0 ? $limit : 20;

        $query  = LegacyContentFilter::table('live')->where('status', 1);
        $cateId = self::intParam($params, 'cate_id', 0);
        if ($cateId > 0) {
            $query->where('cate_id', $cateId);
        }
        if (self::hasText($params, 'name')) {
            $query->whereLike('name', '%' . htmlspecialchars((string) $params['name']) . '%');
        }
        $level = self::intParam($params, 'level', 0);
        if ($level > 0) {
            $query->where('level', '>=', $level);
        }

        foreach (self::ORDERS[self::strParam($params, 'orderby', 'sort')] ?? self::ORDERS['sort'] as [$column, $dir]) {
            $query->order($column, $dir);
        }

        $total = (clone $query)->count();
        $rows  = $query->limit(max(0, $offset), $limit)->select()->toArray();

        $cateNames = [];
        foreach ($this->categories() as $c) {
            $cateNames[(int) $c['cate_id']] = (string) $c['cate_name'];
        }

        $list = [];
        foreach ($this->rows->rows('live', $rows, ['*']) as $item) {
            $item['cate_name']     = $cateNames[(int) $item['cate_id']] ?? '';
            $item['live_url_list'] = self::parseUrlList((string) $item['live_url']);
            unset($item['live_url']);
            $list[] = $item;
        }

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('obtain_ok'),
            'page'      => 1,
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $list,
        ]);
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['live_id'], $params)) !== null) {
            return $fail;
        }

        $liveId = self::intParam($params, 'live_id', 0);

        /** @var array<string, mixed>|null $row */
        $row = Db::name('live')->where('id', $liveId)->where('status', 1)->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $info                  = $this->rows->row('live', $row);
        $info['live_url_list'] = self::parseUrlList((string) $info['live_url']);
        unset($info['live_url']);

        $cateId            = (int) $info['cate_id'];
        $info['cate_name'] = $cateId !== 0 ? (string) (Db::name('live_category')->where('id', $cateId)->value('name') ?? '') : '';

        $this->counterBuffer->incr('live_hits', (string) $liveId, 'hits');

        return LegacyApiEnvelope::ok($info, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `Live::parseUrlList()` 逐行照抄：`#` 分线路、`$` 分清晰度名与地址
     * （只切第一个 `$`），缺名称或名称为空时名称取 `HD`。
     *
     * @return array<int, array{name: string, url: string}>
     */
    public static function parseUrlList(string $str): array
    {
        $list = [];
        if ($str === '' || $str === '0') {
            return $list;
        }

        foreach (explode('#', $str) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $arr    = explode('$', $p, 2);
            $list[] = count($arr) === 1
                ? ['name' => 'HD', 'url' => $arr[0]]
                : ['name' => $arr[0] !== '' ? $arr[0] : 'HD', 'url' => $arr[1]];
        }

        return $list;
    }
}
