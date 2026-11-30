<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/trade/content/unlock` 请求体形状校验（阶段 11「会员变现」
 * 计划任务包 11C）。`mid`/`dimension` 组合是否真实存在定价列由
 * `app\common\service\trade\ContentUnlockService::unlock()` 判断。
 *
 * ：新增可选 `sid`/`nid`（集/页/话坐标，art 的 `sid` 是页码），默认 0；上界与
 * `content_unlock.sid`（tinyint unsigned）/`nid`（smallint unsigned）列宽一致。按集/页/话计价时
 * 坐标是否指向真实存在的集/页/话由 Service 判断，整片/整篇/整部计价时坐标被忽略。
 */
final class TradeUnlockContentValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'       => 'require|string|in:vod,art,manga',
        'dimension' => 'require|string|in:view,play,down',
        'id'        => 'require|integer|egt:1',
        'sid'       => 'integer|between:0,255',
        'nid'       => 'integer|between:0,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'       => 'mid 不能为空',
        'mid.in'            => 'mid 只能是 vod、art 或 manga',
        'dimension.require' => 'dimension 不能为空',
        'dimension.in'      => 'dimension 只能是 view、play 或 down',
        'id.require'        => 'id 不能为空',
        'id.integer'        => 'id 必须是整数',
        'id.egt'            => 'id 不能小于 1',
        'sid.integer'       => 'sid 必须是整数',
        'sid.between'       => 'sid 超出范围',
        'nid.integer'       => 'nid 必须是整数',
        'nid.between'       => 'nid 超出范围',
    ];
}
