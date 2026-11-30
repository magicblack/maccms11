<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 评分请求体形状（阶段 6C「顶踩与评分」计划）：
 * `POST /api/vods/{id}/score`、`POST /api/arts/{id}/score`、
 * `POST /api/mangas/{id}/score` 共用。`score` 严格正整数：任务包 PS D6 起照 v10
 * 接受任意正整数（v10 `api\Vod::update_score()`:761、`Ajax::score()`:495-511
 * 只判 `score > 0`，后端不校验上限；1-10 只是 v10 前台星级组件的取值）。上限
 * 16777215 是 `score_all` 列（`mediumint unsigned`）的物理上限，超出 v10 会在
 * 写库时报错，这里提前 422。可选配置 `vote.unique_voter` 打开时仍限 1-10
 * （`user_record.points` 只有 `smallint`，见 `ContentVoteService::score()`）。
 * 是否与上一次评分相同（幂等）在 `app\common\service\ContentVoteService` 判断，
 * 未知顶层键在 Controller 层拒绝。
 */
final class ScoreRequestValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'score' => 'require|strict_uint|between:1,16777215',
    ];

    /** @var array<string, string> */
    protected $message = [
        'score.require'     => 'score 不能为空',
        'score.strict_uint' => 'score 必须是整数',
        'score.between'     => 'score 必须是 1-16777215 之间的正整数',
    ];
}
