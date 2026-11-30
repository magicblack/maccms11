<?php

declare(strict_types=1);

namespace app\common\service\template\market;

use app\common\service\TemplateListService;

/**
 * 模板目录的格式校验，供 {@see \app\common\service\plugin\market\SignedCatalogFetcher::fetch()} 的 `$validate` 回调使用。
 *
 * 照 v10 `TemplateCloudService::validateCatalogFormat()`（`:360-387`）：`items` 非空数组，每项必填 `id name dir package_url package_hash`（非空），
 * `package_hash` 为 `sha256:<64 位十六进制>`（大小写不敏感，v10 先 `strtolower`）。任何一项不合格整份目录视为格式错误（回落备份）。
 * 比 v10 严的三处（偏离表）：`id` 小写后须符合 v10 `sanitizeId()` 规则（v10 在安装时才检查）；`dir` 须符合
 * `TemplateListService::isValidName()` 且不以 `_` 开头（v10 允许到 64 位）；`package_url` 必须 `https://`（v10 允许 http）。
 */
final class TemplateCatalogItemValidator
{
    /** @param array<string, mixed> $catalog */
    public function validate(array $catalog): bool
    {
        $items = $catalog['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return false;
        }
        foreach ($items as $item) {
            if (!is_array($item) || !self::isValidItem($item)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $item */
    public static function isValidItem(array $item): bool
    {
        foreach (['id', 'name', 'dir', 'package_url', 'package_hash'] as $field) {
            if (!is_string($item[$field] ?? null) || trim($item[$field]) === '') {
                return false;
            }
        }

        $dir = trim((string) $item['dir']);

        return self::normalizeId((string) $item['id']) !== ''
            && TemplateListService::isValidName($dir) && !str_starts_with($dir, '_')
            && str_starts_with(strtolower(trim((string) $item['package_url'])), 'https://')
            && preg_match('/\Asha256:[0-9a-f]{64}\z/', strtolower(trim((string) $item['package_hash']))) === 1;
    }

    /** v10 `sanitizeId()`：小写、去首尾空白后须为 `^[a-z0-9][a-z0-9._-]{0,63}$`，否则空串。 */
    public static function normalizeId(string $id): string
    {
        $id = strtolower(trim($id));

        return preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $id) === 1 ? $id : '';
    }
}
