<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\ai\AiContentEnhanceService;
use think\Validate;

/**
 * `POST /admin/ai/content/enhance`。
 */
final class AdminAiContentEnhanceValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'draft'        => 'require|string_if_present:' . AiContentEnhanceService::MAX_DRAFT_LENGTH,
        'field'        => 'in:blurb,content',
        'title'        => 'string_if_present:255',
        'content_type' => 'in:video,article,topic',
    ];

    /** @var array<string, string> */
    protected $message = [
        'draft.require'           => 'draft 不能为空',
        'draft.string_if_present' => 'draft 必须是不超过 32000 字的文本',
        'field.in'                => 'field 只能是 blurb、content',
        'title.string_if_present' => 'title 必须是不超过 255 字的文本',
        'content_type.in'         => 'content_type 只能是 video、article、topic',
    ];
}
