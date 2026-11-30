<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

final class CatalogItemValidator
{
    /** @param array<string, mixed> $catalog */
    public function validate(array $catalog): bool
    {
        if (!is_array($catalog['items'] ?? null) || $catalog['items'] === []) {
            return false;
        }
        foreach ($catalog['items'] as $item) {
            if (!is_array($item)) {
                return false;
            }
            if (($item['status'] ?? 'approved') === 'delisted') {
                continue;
            }
            if (!is_string($item['id'] ?? null) || preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $item['id']) !== 1
                                                || !is_string($item['slug'] ?? null) || !PluginPackageKeys::isValidSlug($item['slug'])
                                                || !is_string($item['title'] ?? null) || !is_string($item['version'] ?? null)
                                                || !is_string($item['package_url'] ?? null) || !str_starts_with($item['package_url'], 'https://')
                                                || !is_string($item['package_hash'] ?? null) || preg_match('/\Asha256:[0-9a-f]{64}\z/', $item['package_hash']) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $catalog
     * @return array<int, array<string, mixed>>
     */
    public function approvedItems(array $catalog): array
    {
        return array_values(array_filter($catalog['items'] ?? [], static fn (mixed $item): bool => is_array($item) && ($item['status'] ?? 'approved') === 'approved'));
    }
}
