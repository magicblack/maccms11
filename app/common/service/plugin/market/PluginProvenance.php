<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

/**
 * 版本的出处记录 `plugins/{slug}/provenance/{version}.json` 的解析（阶段 19 PLG-2 定义； 起安装、版本切换与版本列表共用）。
 * 缺失、不是合法 JSON 或任何字段不合规一律当作未签名——签名状态只信任服务端写入的合法记录。
 */
final class PluginProvenance
{
    private function __construct()
    {
    }

    /**
     * @return array{signature_verified: bool, source: string, catalog_item_id: string|null}|null 记录不合规返回 null
     */
    public static function parse(string $raw): ?array
    {
        $value = json_decode($raw, true);
        if (!is_array($value) || !is_bool($value['signature_verified'] ?? null)
                              || !in_array($value['source'] ?? null, ['upload', 'catalog'], true)
                              || !array_key_exists('catalog_item_id', $value) || (!is_string($value['catalog_item_id']) && $value['catalog_item_id'] !== null) || (is_string($value['catalog_item_id']) && strlen($value['catalog_item_id']) > 64)
                              || !is_int($value['admin_id'] ?? null) || $value['admin_id'] <= 0
                              || !is_string($value['created_at'] ?? null) || strtotime($value['created_at']) === false) {
            return null;
        }

        return ['signature_verified' => $value['signature_verified'], 'source' => $value['source'], 'catalog_item_id' => $value['catalog_item_id']];
    }
}
