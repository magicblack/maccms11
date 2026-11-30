<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/share` 请求体形状校验（阶段 9 任务包 9C「留言板 + 分享」
 * 计划）。`mid`/`rid` 取值照 `share_log.mid` 列注释（迁移
 * `20260910000011`）：1=vod 2=art 3=topic 8=actor 9=role 11=website
 * 12=manga，同 `CommentCreateValidate` 的 `mid` 白名单。`platform` 收敛
 * 成固定枚举而不是自由文本——分享平台是个有限集合，开放自由文本只会让
 * 后台统计（`GET /admin/share-logs`）里出现难以归类的杂项值，对分析没有
 * 价值反而增加噪音。
 */
final class ShareCreateValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'mid'      => 'require|integer|in:1,2,3,8,9,11,12',
        'rid'      => 'require|integer|gt:0',
        'platform' => 'require|in:weixin,qq,weibo,douyin,qzone,other',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'      => 'mid 不能为空',
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'rid.require'      => 'rid 不能为空',
        'rid.integer'      => 'rid 必须是整数',
        'rid.gt'           => 'rid 必须大于 0',
        'platform.require' => 'platform 不能为空',
        'platform.in'      => 'platform 取值不合法',
    ];
}
