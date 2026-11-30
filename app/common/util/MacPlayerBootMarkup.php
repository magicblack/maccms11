<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 前台 MacPlayer 启动脚本（对齐 v10 `playerconfig.js` + `player.js` + PB components.twig 契约）。
 *
 * v11 `VodPublicService` 的 `player_js` 字段是内核随后 document.write 的 `/player/{flag}.js` 路径，
 * 不能当作 PB 模板里 `player_js` 变量的内容直接输出。
 */
final class MacPlayerBootMarkup
{
    /**
     * @param array<string, mixed> $data Play 控制器数据（含 `player_config`、`player_aaaa`）
     */
    public static function forPlayPage(string $playerJs, array $data): string
    {
        if (self::isAdapterOnlyPlayerJs($playerJs)) {
            return self::build($data);
        }

        return trim($playerJs);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function build(array $data): string
    {
        $parts  = [];
        $config = $data['player_config'] ?? null;
        if (is_array($config) && $config !== []) {
            $json    = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $parts[] = '<script type="text/javascript">var MacPlayerConfig=' . (is_string($json) ? $json : '{}') . ';</script>';
        }
        $parts[] = '<script src="/theme/default/js/mac-player-boot.js"></script>';
        $parts[] = '<script src="/static/js/player.js"></script>';

        return implode('', $parts);
    }

    public static function isAdapterOnlyPlayerJs(string $playerJs): bool
    {
        $trimmed = trim($playerJs);
        if ($trimmed === '') {
            return true;
        }
        if (preg_match('#^/player/[A-Za-z0-9_-]+\.js$#', $trimmed) === 1) {
            return true;
        }
        if (preg_match('#<script[^>]+src=["\']/player/[A-Za-z0-9_-]+\.js#i', $trimmed) === 1
            && !str_contains($trimmed, 'mac-player-boot.js')
            && !str_contains($trimmed, '/static/js/player.js')) {
            return true;
        }

        return false;
    }
}
