<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\ai\AiContentGenerateService;
use think\Validate;

/**
 * `POST /admin/ai/content/generate`：`content_type` 三选一、`content_id` ≥ 0、
 * `data` 只认 v10 的六个模板变量（标量，各 ≤ 255 字）。
 */
final class AdminAiContentGenerateValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'content_type' => 'in:video,article,topic',
        'content_id'   => 'strict_uint|between:0,4294967295',
        'content_name' => 'string_if_present:255',
        'data'         => 'require|array|check_data',
    ];

    /** @var array<string, string> */
    protected $message = [
        'content_type.in'                => 'content_type 只能是 video、article、topic',
        'content_id.strict_uint'         => 'content_id 必须是非负整数',
        'content_id.between'             => 'content_id 超出范围',
        'content_name.string_if_present' => 'content_name 必须是不超过 255 字的文本',
        'data.require'                   => 'data 不能为空',
        'data.array'                     => 'data 必须是对象',
        'data.check_data'                => 'data 只能含 title、type、year、area、actor、director，且各为不超过 255 字的文本',
    ];

    /**
     * @param mixed $value
     */
    protected function checkData($value): bool
    {
        if (!is_array($value) || array_diff_key($value, array_flip(AiContentGenerateService::DATA_KEYS)) !== []) {
            return false;
        }
        foreach ($value as $v) {
            if ($v !== null && (!is_scalar($v) || is_bool($v) || mb_strlen((string) $v) > 255)) {
                return false;
            }
        }

        return true;
    }
}
