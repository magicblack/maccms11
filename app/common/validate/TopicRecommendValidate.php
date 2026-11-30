<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/topics/recommend` 查询参数的形状/范围校验（阶段 19「运维支撑
 * 与合规收尾」计划任务包 19M，v10 对照 `Topic::get_recommend()`）。
 *
 * 只做 think-validate 能表达的类型/范围校验；未知顶层键、`ids`/`num`/
 * `start`/`by` 的具体钳制/降级规则在
 * `app\common\service\TopicPublicService::recommend()`（照抄 v10
 * `get_recommend()` 原样行为：`num` 越界钳制到 1-20 而非拒绝，`by` 非法
 * 值静默降级为 `time`（v10 `if (!in_array($by, $allowBy)) { $by =
 * 'time'; }`），两者都不是 422——因此 `by` 故意不在本类用 `in:` 规则
 * 拒绝，与 `GET /api/topics` 的 `order` 字段用 `in:` 主动拒绝非法值是
 * 两个不同端点各自照抄各自 v10 行为的结果，不是不一致）。
 */
final class TopicRecommendValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'ids'   => 'max:2000',
        'num'   => 'integer',
        'start' => 'integer|egt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.max'       => 'ids 长度超过上限',
        'num.integer'   => 'num 必须是整数',
        'start.integer' => 'start 必须是整数',
        'start.egt'     => 'start 不能小于 0',
    ];
}
