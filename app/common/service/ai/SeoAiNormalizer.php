<?php

declare(strict_types=1);

namespace app\common\service\ai;

final class SeoAiNormalizer
{
    public static function title(mixed $value): string
    {
        return self::cut(trim(strip_tags((string) $value)), 255);
    }

    public static function keywords(mixed $value): string
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[,，、;；|]+/u', strip_tags((string) $value)) ?: [];
        }
        $parts = array_values(array_unique(array_filter(array_map(
            static fn (mixed $part): string => trim((string) $part),
            $parts,
        ), static fn (string $part): bool => $part !== '')));

        return self::cut(implode(',', array_slice($parts, 0, 12)), 500);
    }

    public static function description(mixed $value): string
    {
        $text = strip_tags((string) $value);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return self::cut(trim($text), 500);
    }

    /**
     * @param array<string,mixed> $value
     * @return array{title:string,keywords:string,description:string}
     */
    public static function normalize(array $value): array
    {
        return [
            'title'       => self::title($value['title'] ?? ''),
            'keywords'    => self::keywords($value['keywords'] ?? ''),
            'description' => self::description($value['description'] ?? ''),
        ];
    }

    private static function cut(string $text, int $length): string
    {
        return mb_strlen($text, 'UTF-8') <= $length ? $text : mb_substr($text, 0, $length, 'UTF-8');
    }
}
