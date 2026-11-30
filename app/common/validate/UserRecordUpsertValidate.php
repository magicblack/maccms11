<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/user/records` 请求体的形状/范围校验（阶段 6 计划任务包 6B
 * 「收藏与观看历史」）。`type` 取值范围、`mid` 与 `type` 的搭配关系、章节
 * 存在性等业务规则交给 `app\common\service\UserRecordService`（think-validate
 * 表达不了"某个组合是否合法"这类跨字段业务判断，与 `VodPublicListValidate`
 * 既定分工一致）。
 *
 * 独立审核 P2：`sid`/`nid`/`rid`/`position`/`duration` 原先只做
 * `integer|egt:0`（无上界），超出对应列宽（`user_record.sid` tinyint
 * unsigned、`nid` smallint unsigned、`rid`/`position`/`duration` int
 * unsigned）的值会一路走到 INSERT 才被 MySQL 拒绝，抛出未捕获异常变成 500，
 * 而不是 422。改用 `ConcernsStrictIntegers::strictUint()`（同
 * `VodPlayFailValidate.php:23-24` 既有写法）+ `between` 卡住列宽上界，且
 * `strict_uint` 比内置 `integer` 更严格（不接受 `"1.5"`/`"1e3"` 这类
 * `is_numeric()` 为真但不是"看起来就是整数"的值，见该 trait 类注释）。
 */
final class UserRecordUpsertValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'require|integer|gt:0',
        'type'     => 'require|integer',
        'rid'      => 'require|strict_uint|between:1,4294967295',
        'sid'      => 'strict_uint|between:0,255',
        'nid'      => 'strict_uint|between:0,65535',
        'position' => 'strict_uint|between:0,4294967295',
        'duration' => 'strict_uint|between:0,4294967295',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'          => 'mid 必填',
        'mid.integer'          => 'mid 必须是整数',
        'mid.gt'               => 'mid 必须大于 0',
        'type.require'         => 'type 必填',
        'type.integer'         => 'type 必须是整数',
        'rid.require'          => 'rid 必填',
        'rid.strict_uint'      => 'rid 必须是非负整数',
        'rid.between'          => 'rid 超出范围',
        'sid.strict_uint'      => 'sid 必须是非负整数',
        'sid.between'          => 'sid 超出范围',
        'nid.strict_uint'      => 'nid 必须是非负整数',
        'nid.between'          => 'nid 超出范围',
        'position.strict_uint' => 'position 必须是非负整数',
        'position.between'     => 'position 超出范围',
        'duration.strict_uint' => 'duration 必须是非负整数',
        'duration.between'     => 'duration 超出范围',
    ];
}
