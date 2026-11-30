<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * PB 编译页 `<title>` 读 `maccms.site_title`（见 {@see PageBuilderTwigPageCompiler}），与 default 主题各页 `{% block title %}` 规则对齐。
 */
final class PageBuilderDocumentTitle
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $seos
     *
     * @return array<string, mixed>
     */
    public static function apply(array $data, string $page, string $siteName, array $seos): array
    {
        if (!isset($data['maccms']) || !is_array($data['maccms'])) {
            return $data;
        }
        if (trim((string) ($data['maccms']['site_title'] ?? '')) !== '') {
            return $data;
        }

        $title = self::resolve($page, $data, $siteName, $seos);
        if ($title === '') {
            return $data;
        }

        $data['maccms']['site_title'] = $title;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $seos
     */
    public static function resolve(string $page, array $data, string $siteName, array $seos): string
    {
        $seoAi = $data['seo_ai'] ?? null;
        if (is_array($seoAi) && trim((string) ($seoAi['title'] ?? '')) !== '') {
            return (string) $seoAi['title'];
        }

        if ($page === 'type/index' && isset($data['type']) && is_array($data['type'])) {
            return self::typeListTitle($data['type'], $siteName, $seos);
        }

        [$module, $action] = array_pad(explode('/', $page, 2), 2, '');
        if ($action !== 'detail' || !in_array($module, ['vod', 'manga', 'art'], true)) {
            return '';
        }
        if (!isset($data[$module]) || !is_array($data[$module])) {
            return '';
        }

        $name = trim((string) ($data[$module]['name'] ?? ''));
        if ($name === '') {
            return '';
        }

        $suffix = match ($module) {
            'vod'   => trim((string) ($seos['detail_name'] ?? '')),
            'art'   => trim((string) ($seos['artd_name'] ?? '')),
            default => '',
        };

        return $name . ($suffix !== '' ? '_' . $suffix : '') . ' - ' . $siteName;
    }

    /**
     * @param array<string, mixed> $type
     * @param array<string, mixed> $seos
     */
    private static function typeListTitle(array $type, string $siteName, array $seos): string
    {
        $mid = (int) ($type['mid'] ?? 0);
        if ($mid === 2) {
            $arti = trim((string) ($seos['arti_name'] ?? ''));
            if ($arti !== '') {
                return $arti;
            }
        }

        $typeTitle = trim((string) ($type['seo_title'] ?? ''));
        if ($typeTitle === '') {
            $typeTitle = trim((string) ($type['name'] ?? ''));
        }
        if ($typeTitle === '') {
            return '';
        }

        return $typeTitle . ' - ' . $siteName;
    }
}
