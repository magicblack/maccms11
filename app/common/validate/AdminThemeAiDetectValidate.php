<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-ai/detect` 请求体形状校验。
 * `mode` 枚举 text|image|url；`image_type` 枚举照 v10 `detect:5385` 的四类；
 * `image_data` 是 base64 字符串，允许带 v10 同款 `data:<mime>;base64,` 前缀
 * （`detect:5388` 会剥掉；前缀由 Service 剥离，严格解码与 8MB 上限也在
 * Service 判，形状层只挡明显非 base64 字符）；`spec` 不设长度上限（v10 静默
 * 截断到 6000，由 Service 做，422 会发生在限流计数之后）；`url` 由 Service 补 https 前缀。空串默认值由
 * 控制器兜底（v10 `mode` 非法回 `text` 的口径在 Service）。
 */
final class AdminThemeAiDetectValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mode'       => 'in:text,image,url',
        'image_type' => 'in:image/png,image/jpeg,image/webp,image/gif',
        'image_data' => 'regex:/^(?:data:[^,]+,)?[A-Za-z0-9+\/=\r\n]+$/',
        'url'        => 'max:2000',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mode'       => 'mode 只能是 text/image/url',
        'image_type' => 'image_type 只支持 png/jpeg/webp/gif',
        'image_data' => 'image_data 不是合法 base64',
        'url.max'    => 'url 最长 2000 字符',
    ];
}
