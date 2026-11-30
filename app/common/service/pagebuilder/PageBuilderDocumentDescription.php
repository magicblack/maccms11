<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * PB 编译页 `<meta name="description">` 读 `maccms.meta_description`（见 layout/base.twig），
 * 详情页按内容简介填充；空则模板回落 `maccms.site_description`。
 * 不覆盖 `site_description`，避免页脚 tagline 被详情简介污染。
 */
final class PageBuilderDocumentDescription
{
    private const MAX_LEN = 150;

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function apply(array $data, string $page): array
    {
        if (!isset($data['maccms']) || !is_array($data['maccms'])) {
            return $data;
        }
        if (trim((string) ($data['maccms']['meta_description'] ?? '')) !== '') {
            return $data;
        }

        $desc = self::resolve($page, $data);
        if ($desc === '') {
            return $data;
        }

        $data['maccms']['meta_description'] = $desc;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function resolve(string $page, array $data): string
    {
        $seoAi = $data['seo_ai'] ?? null;
        if (is_array($seoAi) && trim((string) ($seoAi['description'] ?? '')) !== '') {
            return self::clip((string) $seoAi['description']);
        }

        [$module, $action] = array_pad(explode('/', $page, 2), 2, '');
        if ($action !== 'detail' || !in_array($module, ['vod', 'manga', 'art'], true)) {
            return '';
        }
        if (!isset($data[$module]) || !is_array($data[$module])) {
            return '';
        }

        $entity = $data[$module];
        $blurb  = self::plain((string) ($entity['blurb'] ?? ''));
        if ($blurb !== '') {
            return self::clip($blurb);
        }

        if ($module === 'vod') {
            $content = self::plain((string) ($entity['content'] ?? ''));
            if ($content !== '') {
                return self::clip($content);
            }
        }

        return '';
    }

    private static function plain(string $html): string
    {
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    private static function clip(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, self::MAX_LEN);
        }

        return substr($text, 0, self::MAX_LEN);
    }
}
