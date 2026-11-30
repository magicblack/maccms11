<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\GbookText;

/**
 * 消毒页面 content blocks（丢弃未知 component、非法 id）。
 */
final class PageBuilderBlockSanitizer
{
    public function __construct(private readonly PageBuilderKitCatalog $catalog)
    {
    }

    /**
     * @param array<mixed> $blocks 不可信输入，元素未必是数组
     *
     * @return list<array<string, mixed>>
     */
    public function sanitizeBlocks(array $blocks): array
    {
        return $this->sanitizeBlocksWithKnown($blocks, $this->catalog->discoverComponentDirs());
    }

    /**
     * @param array<mixed>          $blocks 不可信输入，元素未必是数组
     * @param array<string, string> $known
     *
     * @return list<array<string, mixed>>
     */
    private function sanitizeBlocksWithKnown(array $blocks, array $known): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $sanitized = $this->sanitizeBlock($block, $known);
            if ($sanitized !== null) {
                $out[] = $sanitized;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed>          $block
     * @param array<string, string> $known
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeBlock(array $block, array $known): ?array
    {
        $comp = (string) ($block['component'] ?? '');
        if ($comp === '' || !isset($known[$comp])) {
            return null;
        }
        $id = (string) ($block['id'] ?? '');
        if ($id === '' || !preg_match('/^[a-z0-9_-]+$/i', $id)) {
            $id = $comp . '_' . substr(sha1($comp . json_encode($block)), 0, 8);
        }
        $schema = $this->catalog->componentPropsSchema($comp);
        $props  = isset($block['props']) && is_array($block['props']) ? $block['props'] : [];
        $label  = mb_substr(GbookText::filterXss((string) ($block['label'] ?? $comp)), 0, 80, 'UTF-8');
        $item   = [
            'id'        => $id,
            'component' => $comp,
            'label'     => $label !== '' ? $label : $comp,
            'enabled'   => !isset($block['enabled']) || (bool) $block['enabled'],
            'props'     => PageBuilderPropsSanitizer::sanitize($schema, $props),
        ];
        if (isset($block['slots']) && is_array($block['slots'])) {
            $slots = [];
            foreach ($block['slots'] as $slotKey => $children) {
                if (!is_array($children)) {
                    continue;
                }
                $clean = $this->sanitizeBlocksWithKnown($children, $known);
                if ($clean !== []) {
                    $slots[(string) $slotKey] = $clean;
                }
            }
            if ($slots !== []) {
                $item['slots'] = $slots;
            }
        }

        return $item;
    }
}
