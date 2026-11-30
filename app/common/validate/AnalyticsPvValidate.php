<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\util\SessionIdGenerator;
use think\Validate;

/**
 * `POST /api/pv` 请求体形状校验（阶段 16「AI 与数据分析」计划任务包
 * 16A）。事件名/属性键这类白名单是 config scope `analytics` 的运行时值
 * （站长可改），不适合写进编译期常量的 Validate 规则，白名单/上限校验
 * 一律留给 `AnalyticsIngestService`（同 `ShareCreateValidate` 只做形状、
 * `ShareService` 做业务规则的既定分工）。本类只保证请求体的类型/长度/
 * `session_id` 格式合法。
 *
 * `session_id` 格式判定收敛到 `SessionIdGenerator::isValid()`
 * （`sessionIdFormat()` 是 think-validate 的自定义规则方法约定：规则名
 * `sessionIdFormat` 经 `Str::camel()` 后精确匹配同名 protected 方法，见
 * `Validate::getValidateType()`），不在本类重复写字面量正则——格式定义
 * 只在 `SessionIdGenerator::PATTERN` 一处维护。
 */
final class AnalyticsPvValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'session_id'  => 'sessionIdFormat',
        'route'       => 'require|string|max:255',
        'content_ref' => 'string|max:100',
        'source'      => 'string|max:100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'session_id.sessionIdFormat' => 'session_id 格式不合法',
        'route.require'              => 'route 不能为空',
        'route.string'               => 'route 必须是字符串',
        'route.max'                  => 'route 长度不能超过 255',
        'content_ref.string'         => 'content_ref 必须是字符串',
        'content_ref.max'            => 'content_ref 长度不能超过 100',
        'source.string'              => 'source 必须是字符串',
        'source.max'                 => 'source 长度不能超过 100',
    ];

    protected function sessionIdFormat(mixed $value): bool
    {
        return is_string($value) && SessionIdGenerator::isValid($value);
    }
}
