<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

/**
 * v10 页面编号与 v11 页面 → v10 模板文件名的对照表。
 */
final class V10PageContextMaps
{
    /** v10 `mac_get_mid()`（`common.php:1743`）。 */
    public const MID = [
        'vod'   => 1, 'art' => 2, 'topic' => 3, 'comment' => 4, 'gbook' => 5, 'user' => 6, 'label' => 7,
        'actor' => 8, 'role' => 9, 'plot' => 10, 'website' => 11, 'manga' => 12,
    ];

    /** v10 `mac_get_aid()` 第一张表（控制器）。 */
    private const AID_CONTROLLER = ['index' => 1, 'map' => 2, 'rss' => 3, 'gbook' => 4, 'comment' => 5, 'user' => 6, 'label' => 7, 'vod' => 10, 'art' => 20, 'manga' => 120, 'topic' => 30, 'actor' => 80, 'role' => 90, 'plot' => 100, 'website' => 110, 'live' => 130];

    /** v10 `mac_get_aid()` 第二张表（控制器/动作）。 */
    private const AID_ACTION = [
        'vod/type'     => 11, 'vod/show' => 12, 'vod/search' => 13, 'vod/search_hub' => 13, 'vod/detail' => 14, 'vod/play' => 15, 'vod/down' => 16, 'vod/role' => 17, 'vod/plot' => 18,
        'art/type'     => 21, 'art/show' => 22, 'art/search' => 23, 'art/detail' => 24, 'art/read' => 25,
        'manga/type'   => 121, 'manga/show' => 122, 'manga/search' => 123, 'manga/detail' => 124, 'manga/play' => 125,
        'topic/search' => 33, 'topic/detail' => 34,
        'actor/type'   => 81, 'actor/show' => 82, 'actor/search' => 83, 'actor/detail' => 84,
        'role/show'    => 92, 'role/search' => 93, 'role/detail' => 94,
        'plot/search'  => 103, 'plot/detail' => 104,
        'website/type' => 111, 'website/show' => 112, 'website/search' => 113, 'website/detail' => 114,
        'live/show'    => 131, 'live/play' => 132,
    ];

    /** v11 页面名 => v10 模板（控制器/动作，即 v10 包里 `html/` 下的相对路径）；不在表里的同名。 */
    public const TEMPLATE = [
        'ai_chat/index' => 'index/ai_chat',
        'vod/last'      => 'vod/last_vod',
        'live/index'    => 'live/show',
        'live/detail'   => 'live/play',
        'manga/chapter' => 'manga/play',
    ];

    /** 分类模型 => v10 模板目录（`mac_url_type()` 的 `$tab`）。 */
    public const TYPE_DIR = [1 => 'vod', 2 => 'art', 8 => 'actor', 11 => 'website', 12 => 'manga'];

    private function __construct()
    {
    }

    public static function aid(string $controller, string $action = ''): int
    {
        $controller = strtolower($controller);
        $key        = $controller . '/' . strtolower($action);

        return self::AID_ACTION[$key] ?? (self::AID_CONTROLLER[$controller] ?? 0);
    }
}
