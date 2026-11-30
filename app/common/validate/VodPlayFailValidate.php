<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/vods/{id}/play-fail` 请求体形状校验（阶段 2D「前台接口与
 * 计数」2D1「接入方 2」）：`sid`/`nid` 严格非负整数（列宽同
 * `vod_play_source.sid`/`vod_play_url.nid`），`event` 只能是 `fail`/`switch`。
 * `sid`/`nid` 是否真的存在于该影片的播放线路（业务规则）在
 * `app\common\service\VodCounterService` 里校验；未知顶层键同样在该 Service
 * 里拒绝（同 `ConcernsCodeDictionary::assertNoUnknownKeys()` 的既定分工）。
 */
final class VodPlayFailValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'sid'   => 'require|strict_uint|between:0,255',
        'nid'   => 'require|strict_uint|between:0,65535',
        'event' => 'require|in:fail,switch',
    ];

    /** @var array<string, string> */
    protected $message = [
        'sid.require'     => 'sid 不能为空',
        'sid.strict_uint' => 'sid 必须是非负整数',
        'sid.between'     => 'sid 超出范围',
        'nid.require'     => 'nid 不能为空',
        'nid.strict_uint' => 'nid 必须是非负整数',
        'nid.between'     => 'nid 超出范围',
        'event.require'   => 'event 不能为空',
        'event.in'        => 'event 只能是 fail 或 switch',
    ];
}
