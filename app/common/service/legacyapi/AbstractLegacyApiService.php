<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\common\util\LegacyTp5Validator;
use app\Request;
use think\db\Query;
use think\Response;

/**
 * 批次五 G1 十一个兼容控制器的共同骨架（阶段 19L「v10 旧入口兼容」计划
 * 批次五）：先过 v10 `PublicApi::check_config()` 总网关，再按动作名分派；
 * 未知动作同批次四 `LegacyUserService` 的既定兜底（`{"code":404,...}`）。
 * 子类只写 `dispatch()` 的动作表与各动作本身。
 */
abstract class AbstractLegacyApiService implements LegacyActionHandler
{
    public function __construct(protected readonly LegacyApiSupport $support)
    {
    }

    public function handle(string $action, Request $request): Response
    {
        $gateResponse = $this->support->gate($request);
        if ($gateResponse !== null) {
            return $gateResponse;
        }

        return $this->dispatch($action, $request) ?? LegacyApiEnvelope::fail(404, LegacyLang::t('legacy/action_not_found'));
    }

    /**
     * 返回 `null` 表示本控制器没有这个动作。
     */
    abstract protected function dispatch(string $action, Request $request): ?Response;

    /**
     * v10 `index()` 空壳：方法体为空，ThinkPHP 5 输出 200 空响应体。
     */
    protected static function emptyIndex(): Response
    {
        return Response::create('', 'html');
    }

    /**
     * v10 `$request->param()`。
     *
     * @return array<string, mixed>
     */
    protected static function params(Request $request): array
    {
        /** @var array<string, mixed> $params */
        $params = (array) $request->param();

        return $params;
    }

    /**
     * v10 `validate($request->controller())->scene(...)->check($param)`
     * 失败时统一的 `{"code":1001,"msg":"参数错误: <getError()>"}`。
     * `$messages` 的值是 {@see LegacyLangPack} 的键（不是键时原样输出），按默认语言翻译后交给校验器。
     *
     * @param array<string, string>   $rules
     * @param array<int, string>|null $scene
     * @param array<string, mixed>    $params
     * @param array<string, string>   $messages
     */
    protected static function validate(array $rules, ?array $scene, array $params, array $messages = [], ?string $prefix = null): ?Response
    {
        $error = LegacyTp5Validator::check($rules, $scene, $params, array_map(static fn (string $key): string => LegacyLang::t($key), $messages));

        return $error === null ? null : LegacyApiEnvelope::fail(1001, ($prefix ?? LegacyLang::t('legacy/param_err_prefix')) . $error);
    }

    /**
     * v10 `isset($param[$k]) ? (int)$param[$k] : $default`。
     *
     * @param array<string, mixed> $params
     */
    protected static function intParam(array $params, string $key, int $default): int
    {
        if (!isset($params[$key])) {
            return $default;
        }

        return is_scalar($params[$key]) ? (int) $params[$key] : 1;
    }

    /**
     * ：公开免登录列表接口的单次返回条数硬上限。
     *
     * 与 `vod/get_latest_by_type` 已有的 60 条同口径；`num` 类接口用它钳制，
     * `limit` 类接口沿用 v10 校验器 `between:1,500` 的拒绝式上限。
     * v10 原样不设上限，这是按规范安全口径收紧的偏离（见
     * `docs/contracts/legacy-entrypoints.md` 偏离表 #1757）。
     */
    protected const MAX_NUM = 60;

    /**
     * `num` 参数：缺省取 `$default`，显式值钳制到 `[1, MAX_NUM]`。
     * `num=0` 也按 1 处理，不再落到 v10 `LIMIT 0,N` 的「取前 N 行」。
     *
     * @param array<string, mixed> $params
     */
    protected static function cappedNum(array $params, string $key, int $default): int
    {
        return max(1, min(self::intParam($params, $key, $default), self::MAX_NUM));
    }

    /**
     * v10 `isset($param[$k]) ? trim($param[$k]) : $default`。
     *
     * @param array<string, mixed> $params
     */
    protected static function strParam(array $params, string $key, string $default = ''): string
    {
        if (!isset($params[$key])) {
            return $default;
        }

        return is_scalar($params[$key]) ? trim((string) $params[$key]) : '';
    }

    /**
     * v10 `isset($param[$k]) && strlen($param[$k]) > 0`。
     *
     * @param array<string, mixed> $params
     */
    protected static function hasText(array $params, string $key): bool
    {
        return isset($params[$key]) && is_scalar($params[$key]) && strlen((string) $params[$key]) > 0;
    }

    /**
     * ThinkPHP 5 `where($field, 'in', $value)` 对字符串值按 `,` 切分的语义。
     *
     * @return array<int, string>
     */
    protected static function inList(string $value): array
    {
        return explode(',', $value);
    }

    /**
     * v10 `Db::table(...)->limit($start, $num)->select()` 的 ThinkPHP 5 语义：
     * `Query::limit()` 拼成 `intval($start) . ($num ? ','.intval($num) : '')`，
     * v10 在 `num=0` 时 SQL 是 `LIMIT <start>`（取前 start 行）；公开接口照抄会变成
     * 「一次拉全表」， 起按空集处理并不再接受未钳制的 num。`num`/`start`
     * 为负时 v10 拼出非法 SQL、抛数据库异常（HTTP 500），这里返回空集
     * （第 16 节偏离表）。
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function tp5Limited(Query $query, int $start, int $num): array
    {
        if ($num < 0 || $start < 0) {
            return [];
        }
        if ($num === 0) {
            // ：v10 的 `LIMIT <start>` 语义会让 `num=0&start=大数` 拉全表，
            // 公开接口不再照抄；按空集处理（v10 `num=0&start=0` 本来也是空集）。
            return [];
        }

        return $query->limit($start, min($num, self::MAX_NUM))->select()->toArray();
    }

    /**
     * v10 `Actor`/`Topic`/`Website` 三个 `get_list` 同构的时间过滤：
     * `time_start`+`time_end` 都给 → `BETWEEN`（闭区间），只给一个 →
     * 严格 `<`/`>`；参数是 Unix 时间戳，对应 v11 `updated_at`。
     *
     * @param array<string, mixed> $params
     */
    protected static function strictTimeRange(Query $query, array $params): void
    {
        $start = isset($params['time_start']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_start', 0)) : null;
        $end   = isset($params['time_end']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_end', 0)) : null;

        if ($start !== null && $end !== null) {
            $query->whereBetween('updated_at', [$start, $end]);
        } elseif ($end !== null) {
            $query->where('updated_at', '<', $end);
        } elseif ($start !== null) {
            $query->where('updated_at', '>', $start);
        }
    }
}
