<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

/**
 * 站外目录数据源。`search()`/`fetchRecent()` 失败（未启用、网络错误、响应不是预期 JSON）
 * 一律返回空数组，不抛异常——与 v10 一致。返回的每一项是 v10 `item_*` 标准化行（见各实现）。
 */
interface ExternalSourceProvider
{
    public function code(): string;

    public function label(): string;

    /**
     * @param array{limit?: int} $options
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $keyword, array $options = []): array;

    /**
     * @param array{limit?: int} $options
     *
     * @return list<array<string, mixed>>
     */
    public function fetchRecent(array $options = []): array;
}
