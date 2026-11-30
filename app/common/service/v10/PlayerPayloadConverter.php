<?php

declare(strict_types=1);

namespace app\common\service\v10;

/**
 * v10 `application/extra/vodplayer.php` / 管理端 base64 导出样式换算（阶段 2A
 * 计划「v10 行为与 v11 取舍」表）：v10 的 `code` 键是 JS 源码（不是标识，标识是
 * `from`），换算到 `options.js`，不与 v11 自己的 `code`（标识）混淆。
 *
 * 阶段 2E1 计划「做法」第 3 条：原 `PlayerService::convertV10Payload()` 抽成
 * 这个纯函数，HTTP 导入（`PlayerService::resolveImportPayload()`）与迁移 CLI
 * （`migration\step\PlayerStep`）共用同一段代码，保证同一条 v10 记录换算出的
 * `show_name`/`target`/`is_parse`/`parse_url`/`tip`/`options.description` 完全
 * 一致（`sort` 除外，迁移额外做一步 v10 降序 → v11 升序的换算，不在这里做）。
 *
 * 独立审核第一轮 P1-1：不对任何字段做 `(int)`/`(string)` 强转——v10 数据里
 * `from`/`show` 等字段形状不对时（比如被塞成数组），强转要么悄悄产出一个错误
 * 但"看起来合法"的值（`(int) "abc"` = 0），要么在后面的字符串函数上直接抛未
 * 捕获异常（500）。原始值照样搬过去，交给调用方（HTTP 侧的 `PlayerImportValidate`，
 * 迁移侧的 `migration\step\PlayerStep` 自己的字段校验）判定。
 *
 * P2-4：真实 v10 数据（`extra/vodplayer.php` 的 `flv` 条目）`tip` 字段带尾随
 * TAB，文本字段换算前先 `trim()`（只在确实是字符串时才 trim，见
 * `V10PayloadText::trimIfString()`）。
 *
 * ：`content_lang[lang]{show,des,tip}` → `options.i18n[lang]{show_name,description,tip}`，
 * 语言码换成 v11 码（{@see V10ContentLang}）。
 */
final class PlayerPayloadConverter
{
    /**
     * @param array<string, mixed> $v10
     *
     * @return array<string, mixed>
     */
    public static function convert(array $v10): array
    {
        $rawCode = V10PayloadText::trimIfString($v10['from'] ?? '');

        return [
            'code'      => $rawCode,
            'name'      => $rawCode,
            'show_name' => V10PayloadText::trimIfString($v10['show'] ?? ''),
            'status'    => $v10['status'] ?? 0,
            'sort'      => $v10['sort']   ?? 0,
            'target'    => (($v10['target'] ?? '_self') === '_blank') ? 1 : 0,
            'parse_url' => $v10['parse'] ?? '',
            'is_parse'  => $v10['ps']    ?? 0,
            'tip'       => V10PayloadText::trimIfString($v10['tip'] ?? ''),
            'options'   => [
                'description' => V10PayloadText::trimIfString($v10['des'] ?? ''),
                'js'          => $v10['code'] ?? '',
                'i18n'        => V10ContentLang::toI18n((array) ($v10['content_lang'] ?? []), ['show' => 'show_name', 'des' => 'description', 'tip' => 'tip']),
            ],
        ];
    }
}
