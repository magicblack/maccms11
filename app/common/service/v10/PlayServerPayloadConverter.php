<?php

declare(strict_types=1);

namespace app\common\service\v10;

/**
 * v10 `application/extra/vodserver.php` / 管理端 base64 导出样式换算：
 * `from`→`code`、`show`→`name`（server 只有一个显示名字段）、
 * `des`→`options.description`、`tip`→`options.tip`，`content_lang[lang]{show,des,tip}`
 * → `options.i18n[lang]{name,description,tip}`（{@see V10ContentLang}）。阶段 2E1 计划「做法」第 3 条：原 `PlayServerService::convertV10Payload()`
 * 抽成这个纯函数，HTTP 导入与迁移 CLI（`migration\step\PlayServerStep`）共用。
 */
final class PlayServerPayloadConverter
{
    /**
     * @param array<string, mixed> $v10
     *
     * @return array<string, mixed>
     */
    public static function convert(array $v10): array
    {
        // 独立审核第一轮 P1-1/P2-4：不再强转，只在确实是字符串时 trim()，
        // 详见 `PlayerPayloadConverter::convert()` 同一处说明。
        $rawCode = V10PayloadText::trimIfString($v10['from'] ?? '');

        return [
            'code'    => $rawCode,
            'name'    => array_key_exists('show', $v10) ? V10PayloadText::trimIfString($v10['show']) : $rawCode,
            'status'  => $v10['status'] ?? 0,
            'sort'    => $v10['sort']   ?? 0,
            'options' => [
                'description' => V10PayloadText::trimIfString($v10['des'] ?? ''),
                'tip'         => V10PayloadText::trimIfString($v10['tip'] ?? ''),
                'i18n'        => V10ContentLang::toI18n((array) ($v10['content_lang'] ?? []), ['show' => 'name', 'des' => 'description', 'tip' => 'tip']),
            ],
        ];
    }
}
