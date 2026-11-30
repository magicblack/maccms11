<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentVoteService;
use app\common\service\PasswordUnlockService;
use app\common\util\HitsRoller;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `Vod`/`Art` 两个控制器里逐字同构的四个互动动作：`update_hits`/`digg`/
 * `update_score`（两者都有）与 `verify_pwd`（仅 `Vod`）的兼容实现（阶段 19L
 * 「v10 旧入口兼容」计划批次五，设计文档第 16 节）。
 *
 * **写入走 v11 既有管线，不在兼容层同步改表**：
 * - 点击数：`CounterBuffer::incr('<kind>_hits', ...)`（同 `VodCounterService`/
 *   `ArtCounterService` 写入的同一个缓冲，日/周/月滚动在
 *   `ContentHitsFlusher` 里算）。
 * - 顶踩/评分：`ContentVoteService::digg()`/`score()`（默认照 v10 累加，
 *   v10 的 30 秒 Cookie 去重由 Service 里同身份同内容同动作的 30 秒窗口
 *   承担，兼容层不再另写一层去重；成功后仍种那枚 30 秒 Cookie，因为
 *   `get_detail` 的 `user_has_up` 读它）。
 * - 密码：`PasswordUnlockService::verify()`/`isUnlocked()`。
 *
 * **响应里的计数 = 本次读到的落库快照 + 本次实际生效的增量**（v10 是同步
 * `setInc()`/`update()` 后原样回显；v11 计数异步落库）。点击数的增量恒为
 * 1（v10 公式滚动日/周/月）；顶踩/评分的增量取 `ContentVoteService`
 * 返回值（默认累加，每次成功提交 +1 / 评分 +分值；`vote.unique_voter` 开启
 * 时才有改票与幂等的零增量），回显不会编造没有生效的票（验收返工 B4）。
 * 其它请求尚未刷写的增量不含在内，见第 16 节偏离表 D2。
 *
 * **失败分支照抄 v10 `infoData()`**：内容不存在或已进回收站
 * （`recycled_at` 非空，对应 v10 `mergeRecycleWhere()` 的默认 `active`
 * 模式）一律 `{"code":1002,"msg":"获取失败"}`；v10 这四个动作都**不看内容
 * `status`**，v11 Service 也不看（任务包 P1，D1 已改回 v10）。
 */
final class LegacyContentInteraction
{
    /** v10 `lang('index/haved')`。 */
    private const MSG_HAVED = 'index/haved';

    /** v10 `lang('obtain_err')`。 */
    private const MSG_OBTAIN_ERR = 'obtain_err';

    /** v10 `verify_pwd` 的 `type` => v11 `PasswordUnlockService` 的目标维度。 */
    private const PWD_TYPES = [1 => 'view', 4 => 'play', 5 => 'down'];

    public function __construct(
        private readonly LegacyApiSupport $support,
        private readonly CounterBuffer $counterBuffer,
        private readonly ContentVoteService $contentVoteService,
        private readonly PasswordUnlockService $passwordUnlockService,
    ) {
    }

    /**
     * `api.php/<vod|art>/update_hits?id=&type=update`。
     *
     * @param array<string, mixed> $params
     */
    public function updateHits(string $kind, array $params): Response
    {
        $id = (int) (is_scalar($params['id'] ?? null) ? $params['id'] : 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $row = $this->activeRow($kind, $id, ['hits', 'hits_day', 'hits_week', 'hits_month', 'hits_at']);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_OBTAIN_ERR));
        }

        $hits = ['hits' => (int) $row['hits'], 'hits_day' => (int) $row['hits_day'], 'hits_week' => (int) $row['hits_week'], 'hits_month' => (int) $row['hits_month']];

        // ：回显加上缓冲里尚未刷写的增量（同 HitsRoller 类文档），连续请求的回显才会逐次递增。
        $pending = $this->counterBuffer->peek($kind . '_hits', (string) $id, 'hits');
        if (($params['type'] ?? '') === 'update') {
            $this->counterBuffer->incr($kind . '_hits', (string) $id, 'hits');
            $hits = HitsRoller::roll($hits, LegacyContentRows::unixTs($row['hits_at']), time(), $pending);
        } elseif ($pending > 0) {
            $hits = array_map(static fn (int $v): int => $v + $pending, $hits);
        }

        return LegacyApiEnvelope::dataEnvelope(1, 'ok', $hits);
    }

    /**
     * `api.php/<vod|art>/digg?id=&type=up|down`（不带 `type` 只查询）。
     *
     * @param array<string, mixed> $params
     */
    public function digg(string $kind, array $params, Request $request): Response
    {
        $id = (int) (is_scalar($params['id'] ?? null) ? $params['id'] : 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $type = is_scalar($params['type'] ?? null) ? trim((string) $params['type']) : '';

        // 先读落库快照、再投票：回显 = 快照 + 本次实际生效的增量
        // （`ContentVoteService::digg()` 返回值），同步/异步两种缓冲驱动下
        // 都不会把本次增量算两遍（验收返工 B4）。
        $row = $this->activeRow($kind, $id, ['up', 'down']);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_OBTAIN_ERR));
        }

        $delta    = ['up' => 0, 'down' => 0];
        $voted    = false;
        $user     = $this->support->currentUser($request);
        $identity = $this->support->identity($request);
        try {
            if ($type === 'up' || $type === 'down') {
                $delta = $this->contentVoteService->digg($kind, $id, $type, $user, $identity);
                $voted = true;
            } elseif ($type !== '') {
                // v10：`type` 非空就先查 Cookie，命中即 1002；未命中什么都不改。
                $this->contentVoteService->assertWindowOpen('digg', $kind, $id, $identity);
            }
        } catch (ApiException $e) {
            return self::voteFailure($e);
        }

        $response = LegacyApiEnvelope::dataEnvelope(1, 'ok', [
            'up'   => (int) $row['up']   + $delta['up'],
            'down' => (int) $row['down'] + $delta['down'],
        ]);

        // v10 投票成功后种 30 秒 Cookie；去重已由 Service 的窗口承担，这里只保留
        // 这枚 Cookie 本身，因为 `get_detail` 的 `user_has_up` 读的就是它。
        return $voted ? $response->cookie($kind . '-digg-' . $id, 't', 30) : $response;
    }

    /**
     * `api.php/<vod|art>/update_score?id=&score=`（不带 `score` 只查询）。
     * 回显口径同 {@see digg()}：快照 + `ContentVoteService::score()` 返回的
     * 实际增量，平均分按 v10 公式 `number_format(all/num, 1)` 现算。
     * `$queryMsg`：只查询时的 `msg`（`api.php` 版是 `ok`；`index.php/ajax/score` 查询也回「感谢您的参与，评分成功」）。
     *
     * @param array<string, mixed> $params
     */
    public function updateScore(string $kind, array $params, Request $request, string $queryMsg = 'ok'): Response
    {
        $id = (int) (is_scalar($params['id'] ?? null) ? $params['id'] : 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $row = $this->activeRow($kind, $id, ['score', 'score_num', 'score_all']);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_OBTAIN_ERR));
        }

        $score = (int) (is_scalar($params['score'] ?? null) ? $params['score'] : 0);
        if ($score <= 0) {
            return LegacyApiEnvelope::dataEnvelope(1, $queryMsg, [
                'score'     => (string) $row['score'],
                'score_num' => (int) $row['score_num'],
                'score_all' => (int) $row['score_all'],
            ]);
        }

        try {
            $delta = $this->contentVoteService->score($kind, $id, $score, $this->support->currentUser($request), $this->support->identity($request));
        } catch (ApiException $e) {
            return self::voteFailure($e);
        }

        $num = (int) $row['score_num'] + $delta['score_num'];
        $all = (int) $row['score_all'] + $delta['score_all'];

        return LegacyApiEnvelope::dataEnvelope(1, LegacyLang::t('score_ok'), [
            'score'     => $num > 0 ? number_format($all / $num, 1, '.', '') : (string) $row['score'],
            'score_num' => $num,
            'score_all' => $all,
        ])->cookie($kind . '-score-' . $id, 't', 30);
    }

    /**
     * `api.php/vod/verify_pwd?id=&pwd=&type=1|4|5`。
     *
     * v10 用 PHP session 记"已验证"（重复验证 1002）与"5 秒内频繁请求"
     * （1003）；v11 无 session，两者分别对应 `PasswordUnlockService` 按身份
     * 存在 Valkey 的解锁证据与尝试次数窗口（第 16 节偏离表）。
     *
     * @param array<string, mixed> $params
     */
    public function verifyPwd(array $params, Request $request): Response
    {
        $id   = (int) (is_scalar($params['id'] ?? null) ? $params['id'] : 0);
        $type = (int) (is_scalar($params['type'] ?? null) ? $params['type'] : 0);
        $pwd  = is_scalar($params['pwd'] ?? null) ? trim((string) $params['pwd']) : '';

        if ($id < 1 || $pwd === '' || $pwd === '0' || !isset(self::PWD_TYPES[$type])) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $target   = self::PWD_TYPES[$type];
        $identity = $this->support->identity($request);

        if ($this->passwordUnlockService->isUnlocked('vod', $target, $id, $identity)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('index/pwd_repeat'));
        }

        try {
            $this->passwordUnlockService->verify('vod', $target, $id, $pwd, $identity);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests                                   => LegacyApiEnvelope::fail(1003, LegacyLang::t('index/pwd_frequently')),
                ErrorCode::NotFound                                          => LegacyApiEnvelope::fail(1011, LegacyLang::t(self::MSG_OBTAIN_ERR)),
                ErrorCode::PasswordIncorrect, ErrorCode::PasswordNotRequired => LegacyApiEnvelope::fail(1012, LegacyLang::t('pass_err')),
                default                                                      => throw $e,
            };
        }

        return LegacyApiEnvelope::fail(1, 'ok');
    }

    /**
     * v10 `model->infoData(['<kind>_id' => $id], $field)`：不存在或已进
     * 回收站视为查不到，不看 `status`。
     *
     * @param array<int, string> $fields
     *
     * @return array<string, mixed>|null
     */
    private function activeRow(string $kind, int $id, array $fields): ?array
    {
        $query = Db::name($kind)->where('id', $id)->field($fields);
        // 评论没有回收站列（`index.php/ajax/digg` 认 mid=4，），只判存在，同 `ContentVoteService::VISIBILITY_COLUMNS`。
        if ($kind !== 'comment') {
            $query->whereNull('recycled_at');
        }
        /** @var array<string, mixed>|null $row */
        $row = $query->find();

        return $row;
    }

    private static function voteFailure(ApiException $e): Response
    {
        return match ($e->code()) {
            ErrorCode::NotFound         => LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_OBTAIN_ERR)),
            ErrorCode::TooManyRequests  => LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_HAVED)),
            ErrorCode::ValidationFailed => LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err')),
            default                     => throw $e,
        };
    }
}
