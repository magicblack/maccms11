<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 内容质量打分，逐行照 v10 `application/common/util/ContentQualityScorer.php`。纯函数：不读库、不读配置，
 * 内容字段、行为聚合、权重、半衰期、当前时间都由调用方传入（{@see ContentQualityService::rebuildBatch()}）。
 *
 * 四个分项（各 0-100）按权重加权得总分（0-100）：
 * - behavior（行为）：停留 + 跳出率反向 + 转化率 + 浏览量对数缩放；
 * - interact（互动）：评分 + 顶踩比 + 收藏/想看量对数 - 举报扣分（可选）；
 * - complete（完整度）：简介/标签/封面/正文（影片另计主演）是否齐全；
 * - fresh（时效）：`exp(-Δdays/halflife)×100`。
 *
 * 冷启动：行为聚合为 null 或其 `view_pv<=0` 时 `is_cold_start=1`，行为分、互动分置 0，总分只由完整度与时效按二者权重占比重新归一。
 *
 * 入参 `$content` 用 v11 中性键名：`blurb`/`tag`/`pic`/`content`/`actor`（字符串，非空即算齐全；`actor` 只对影片计入）、
 * `score`（0-10）、`up`、`down`、`time_add`（UNIX 秒）、可选 `comment_report`（举报数）。
 * `$agg` 键同 v10 `mac_analytics_content_day` 的汇总：`view_pv`/`view_uv`/`avg_stay_ms`/`bounce_cnt`/`order_cnt`/`collect_add`/`want_add`。
 */
final class ContentQualityScorer
{
    /** behavior：avg_stay_ms 达到该值（5 分钟）即记满分 */
    public const STAY_MS_CAP = 300000;

    /** behavior：转化率（order_cnt/view_uv）达到该比例即记满分 */
    public const CONV_RATE_CAP = 0.05;

    /** behavior：浏览量（view_pv）对数缩放的上限基准 */
    public const VOLUME_PV_CAP = 10000;

    /** interact：收藏+想看量对数缩放的上限基准 */
    public const SOCIAL_CAP = 500;

    /** interact：每条举报扣分，最多扣到该上限 */
    public const REPORT_PENALTY_PER = 2;

    public const REPORT_PENALTY_MAX = 50;

    /** 半衰期 `<=0` 时的兜底天数（v10 `freshness()` 与 `Timming.php:246-248`） */
    public const DEFAULT_HALFLIFE_DAYS = 30.0;

    /** @return array{behavior: float, interact: float, complete: float, fresh: float} */
    public static function defaultWeights(): array
    {
        return ['behavior' => 0.35, 'interact' => 0.30, 'complete' => 0.20, 'fresh' => 0.15];
    }

    /**
     * 完整度：blurb/tag/pic/content 四项都算；影片（`$withActor`）另计 actor。齐全 = 100，按占比递减。
     *
     * @param array<string, mixed> $content
     */
    public static function completeness(array $content, bool $withActor): float
    {
        $fields = ['blurb', 'tag', 'pic', 'content'];
        if ($withActor) {
            $fields[] = 'actor';
        }

        $has = 0;
        foreach ($fields as $field) {
            if (isset($content[$field]) && is_scalar($content[$field]) && trim((string) $content[$field]) !== '') {
                $has++;
            }
        }

        return self::clamp($has / count($fields) * 100);
    }

    /** 时效：`exp(-Δdays/halflife)×100`，Δdays = max(0, (now-timeAdd)/86400)；`halflifeDays<=0` 按 30。 */
    public static function freshness(int|float $timeAdd, int|float|string $halflifeDays, int|float $now): float
    {
        $halflife = (float) $halflifeDays;
        if ($halflife <= 0) {
            $halflife = self::DEFAULT_HALFLIFE_DAYS;
        }

        $deltaDays = max(0.0, ((float) $now - (float) $timeAdd) / 86400);

        return self::clamp(exp(-$deltaDays / $halflife) * 100);
    }

    /**
     * 综合打分（v10 `scoreRow()`）。
     *
     * @param array<string, mixed>      $content
     * @param array<string, mixed>|null $agg
     * @param array<string, mixed>      $weights
     *
     * @return array{score_total: float, score_behavior: float, score_interact: float, score_complete: float, score_fresh: float, is_cold_start: int}
     */
    public static function scoreRow(array $content, ?array $agg, bool $withActor, array $weights, int|float|string $halflifeDays, int|float $now): array
    {
        $complete = self::completeness($content, $withActor);
        $fresh    = self::freshness((float) ($content['time_add'] ?? 0), $halflifeDays, $now);
        $w        = self::normalizeWeights($weights);

        $viewPv = $agg !== null ? (float) ($agg['view_pv'] ?? 0) : 0.0;
        if ($agg === null || $viewPv <= 0) {
            $wSum      = $w['complete'] + $w['fresh'];
            $wComplete = $wSum > 0 ? $w['complete'] / $wSum : 0.5;
            $wFresh    = $wSum > 0 ? $w['fresh']    / $wSum : 0.5;

            return [
                'score_total'    => self::clamp($wComplete * $complete + $wFresh * $fresh),
                'score_behavior' => 0.0,
                'score_interact' => 0.0,
                'score_complete' => $complete,
                'score_fresh'    => $fresh,
                'is_cold_start'  => 1,
            ];
        }

        $behavior = self::behaviorSubScore($agg);
        $interact = self::interactSubScore($content, $agg);

        return [
            'score_total'    => self::clamp($w['behavior'] * $behavior + $w['interact'] * $interact + $w['complete'] * $complete + $w['fresh'] * $fresh),
            'score_behavior' => $behavior,
            'score_interact' => $interact,
            'score_complete' => $complete,
            'score_fresh'    => $fresh,
            'is_cold_start'  => 0,
        ];
    }

    /**
     * 行为（v10 `behaviorSubScore()`）：停留 0.35、跳出率反向 0.25、转化率 0.20、浏览量对数 0.20。
     *
     * @param array<string, mixed> $agg
     */
    private static function behaviorSubScore(array $agg): float
    {
        $viewUv    = (float) ($agg['view_uv'] ?? 0);
        $viewPv    = (float) ($agg['view_pv'] ?? 0);
        $avgStayMs = (float) ($agg['avg_stay_ms'] ?? 0);
        $bounceCnt = (float) ($agg['bounce_cnt'] ?? 0);
        $orderCnt  = (float) ($agg['order_cnt'] ?? 0);

        $stayScore   = self::clamp($avgStayMs / self::STAY_MS_CAP * 100);
        $bounceScore = self::clamp((1 - $bounceCnt / max(1, $viewUv)) * 100);
        $convScore   = self::clamp($orderCnt / max(1, $viewUv) / self::CONV_RATE_CAP * 100);
        $volumeScore = self::clamp(log10($viewPv + 1) / log10(self::VOLUME_PV_CAP + 1) * 100);

        return self::clamp(0.35 * $stayScore + 0.25 * $bounceScore + 0.20 * $convScore + 0.20 * $volumeScore);
    }

    /**
     * 互动（v10 `interactSubScore()`）：评分×10 占 0.40、顶踩比 0.25、收藏+想看对数 0.35；带 `comment_report` 时每条扣 2 分、最多扣 50 分。
     *
     * @param array<string, mixed> $content
     * @param array<string, mixed> $agg
     */
    private static function interactSubScore(array $content, array $agg): float
    {
        $scoreComponent = self::clamp((float) ($content['score'] ?? 0) * 10);

        $up             = (float) ($content['up'] ?? 0);
        $down           = (float) ($content['down'] ?? 0);
        $ratioComponent = self::clamp($up / max(1, $up + $down) * 100);

        $social          = (float) ($agg['collect_add'] ?? 0) + (float) ($agg['want_add'] ?? 0);
        $socialComponent = self::clamp(log10($social + 1) / log10(self::SOCIAL_CAP + 1) * 100);

        $score = 0.40 * $scoreComponent + 0.25 * $ratioComponent + 0.35 * $socialComponent;
        if (isset($content['comment_report'])) {
            $score -= min(self::REPORT_PENALTY_MAX, (float) $content['comment_report'] * self::REPORT_PENALTY_PER);
        }

        return self::clamp($score);
    }

    /**
     * 权重归一（v10 `normalizeWeights()`）：负数当 0，四项之和不为 1 时按比例缩放；和 `<=0` 时退回出厂权重。
     *
     * @param array<string, mixed> $weights
     *
     * @return array{behavior: float, interact: float, complete: float, fresh: float}
     */
    public static function normalizeWeights(array $weights): array
    {
        $w   = [];
        $sum = 0.0;
        foreach (['behavior', 'interact', 'complete', 'fresh'] as $key) {
            $value   = is_numeric($weights[$key] ?? null) ? max(0.0, (float) $weights[$key]) : 0.0;
            $w[$key] = $value;
            $sum += $value;
        }
        if ($sum <= 0) {
            return self::defaultWeights();
        }

        return [
            'behavior' => $w['behavior'] / $sum,
            'interact' => $w['interact'] / $sum,
            'complete' => $w['complete'] / $sum,
            'fresh'    => $w['fresh']    / $sum,
        ];
    }

    private static function clamp(float $value): float
    {
        if (is_nan($value) || $value < 0) {
            return 0.0;
        }

        return min(100.0, $value);
    }
}
