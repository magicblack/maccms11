<?php

declare(strict_types=1);

namespace app\common\service\data;

/**
 * 批量数据操作的表/字段白名单（阶段 12「后台管理全集」计划任务包 12E「批量数据操作」，v11 取舍 5：不接受请求里任意的
 * `table.column`，只接受这里显式登记过的组合； 按 v10 口径放宽字段范围）。
 *
 * v10 `DataReplace::doReplace()` 对 `vod`/`art`/`manga` 三张表的**任意字段**做子串替换（批量换播放地址域名、清洗简介
 * 里的广告词等），v11 初版（12E）把它收窄成只放行图片/链接字段，与「业务一律照 v10」不符， 改为：
 *
 * - `vod`/`art`/`manga`：登记全部**文本类**列（`varchar`/`char`/`text`/`mediumtext`）——名称、副标题、别名、简介、
 *   正文、备注、地区/语种/版本等属性、SEO、图片与跳转链接、模板名、密码等。**不登记**数值/日期/JSON 列（`id`、点击量、
 *   积分、状态、各类时间戳、`pic_screenshot` 等）：对它们做字符串替换在 v10 里能执行，但结果要么被 MySQL 隐式转换成
 *   垃圾值，要么破坏 JSON 结构，没有正当用途；也不登记 `letter`（单字符索引列，改它只会让首字母索引失真）与
 *   `check_reason`。
 *   白名单外的文本列仍可由超级管理员替换。
 * - `vod_play_url`/`vod_down_url`：v10 的 `vod_play_url`/`vod_down_url` 是 `vod` 表里的一个大字段，v11 拆成了子表
 *   （每集一行，列 `name`/`url`），所以「批量换播放/下载地址域名」落在这两张表的 `url`（及集名 `name`）上，
 *   `table` 传子表名，同样走 `id` 主键分块替换与原值快照。
 * - `website`/`link`：沿用 12E 的链接/图片字段。
 *
 * 白名单仍是编译期常量，不是运行时「现查表结构」：字段敏感面必须逐个显式登记，新增的列不会自动变成可替换。
 * 与表结构的一致性由测试守住（见 `tests/Feature/Stage253DataReplaceFieldsHttpTest.php` 的结构比对用例）。
 */
final class DataFieldWhitelist
{
    /**
     * `POST /admin/data-replace` 允许的 `table` -> 允许的 `field` 列表。
     *
     * @var array<string, list<string>>
     */
    private const GENERIC = [
        'vod' => [
            'name', 'sub', 'en', 'audit_remark', 'color',
            'pic', 'pic_thumb', 'pic_slide', 'pic_original',
            'blurb', 'seo_title', 'seo_des', 'remarks', 'pubdate', 'serial', 'tv', 'weekday',
            'area', 'lang', 'version', 'state', 'author', 'jump_url',
            'tpl', 'tpl_play', 'tpl_down', 'duration', 'reurl',
            'pwd', 'pwd_url', 'pwd_play', 'pwd_play_url', 'pwd_down', 'pwd_down_url',
            'content',
        ],
        'art' => [
            'name', 'sub', 'en', 'color', 'source_name', 'author',
            'pic', 'pic_thumb', 'pic_slide',
            'blurb', 'seo_title', 'seo_des', 'remarks', 'jump_url', 'tpl',
            'pwd', 'pwd_url', 'title', 'note', 'content',
        ],
        'manga' => [
            'name', 'sub', 'en', 'color', 'source_name', 'author',
            'pic', 'pic_thumb', 'pic_slide',
            'blurb', 'seo_title', 'seo_des', 'remarks', 'jump_url', 'tpl',
            'pwd', 'pwd_url', 'content', 'serial', 'chapter_from', 'copyright_info',
        ],
        'vod_play_url' => ['name', 'url'],
        'vod_down_url' => ['name', 'url'],
        'website'      => ['pic', 'logo', 'jump_url'],
        'link'         => ['url', 'logo'],
    ];

    /**
     * `POST /admin/batch-player` 固定操作的表——播放源的 player/server
     * 标识，与 12A「播放器/播放服务器」模块的 `code` 语义对应
     * （`vod_play_source.flag` -> `player.code`，`.server` -> `play_server.code`）。
     * 不复用 {@see GENERIC} 白名单：这是独立的专用端点，字段范围与匹配
     * 方式（整值相等，不是子串包含）都不同，混进通用白名单反而增加
     * 误用空间。
     */
    public const PLAYER_TABLE = 'vod_play_source';

    /** 下载线路表，批量替换 `target=down|all` 时与 {@see PLAYER_TABLE} 同口径（v10 `BatchPlayer::replaceFrom` 同时替换 play_from 与 down_from）。 */
    public const DOWNLOAD_TABLE = 'vod_down_source';

    /**
     * 批量替换 `target` 取值 → 作用的表（顺序固定：先播放源后下载源）。
     *
     * @return list<string>|null 取值非法返回 null
     */
    public static function playerTargetTables(string $target): ?array
    {
        return match ($target) {
            'all'   => [self::PLAYER_TABLE, self::DOWNLOAD_TABLE],
            'play'  => [self::PLAYER_TABLE],
            'down'  => [self::DOWNLOAD_TABLE],
            default => null,
        };
    }

    /** @var list<string> */
    private const PLAYER_FIELDS = ['flag', 'server'];

    public static function isGenericAllowed(string $table, string $field): bool
    {
        return isset(self::GENERIC[$table]) && in_array($field, self::GENERIC[$table], true);
    }

    /**
     * 通用替换登记的全部表与字段（`GET /admin/data-replace/fields` 的数据源，v10 `DataReplace::getFields`）。
     *
     * @return array<string, list<string>>
     */
    public static function genericTargets(): array
    {
        return self::GENERIC;
    }

    public static function isPlayerFieldAllowed(string $field): bool
    {
        return in_array($field, self::PLAYER_FIELDS, true);
    }
}
