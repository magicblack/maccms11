<?php

declare(strict_types=1);

namespace app\common\service\v10;

/**
 * `*PayloadConverter` 共用的文本处理（阶段 2E1 计划「做法」第 3 条：
 * `convertV10Payload()` 从三个字典 Service 里抽出，HTTP 导入与迁移 CLI 走
 * 同一段代码）。原样保留 `app\common\service\ConcernsCodeDictionary::trimIfString()`
 * 的行为与注释——只在值确实是字符串时才 `trim()`，未知形状的值原样返回，
 * 交给调用方（Validate 层或迁移步骤自己的报告逻辑）判定，不在这里强转/抛异常。
 */
final class V10PayloadText
{
    public static function trimIfString(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
    }
}
