<?php

declare(strict_types=1);

namespace app\common\util;

use think\App;
use think\facade\Db;
use think\Request;

/**
 * 前台页面的模板选择。
 *
 * v10 `mac_tpl_fetch($model, $tpl, $def)` = `$model . '/' . (empty($tpl) ? $def : str_replace('.html', '', $tpl))`：
 * - 详情：内容自身 `*_tpl` → 分类 `type_tpl_detail` → `detail`（`All.php:410-411,483-484,562-563,659-660`）；
 *   影片播放/下载：`vod_tpl_play`/`vod_tpl_down` → 分类 `type_tpl_play`/`type_tpl_down` → `play`/`down`（`All.php:662-666`）；
 *   角色、专题没有分类：`role_tpl`/`topic_tpl` → `detail`（`Role.php:56`、`Topic.php:41`）。漫画详情 v10 固定 `manga/detail`，不经过这里。
 * - 分类页 `type`：分类 `type_tpl`；筛选页 `show`（请求带筛选参数）：分类 `type_tpl_list`。模板在**模块目录**（`vod/`、`actor/` …），
 *   见 {@see self::typePage()}。
 *
 * 两处与 v10 不同（偏离，类别 2/3，#278 已定）：
 * - 模板名必须是 `[A-Za-z0-9_-]{1,30}`（去掉 `.html` 后），含路径分隔符等一律当没填。模板名来自后台输入，
 *   不能让它拼出 `../` 之类的模板路径；
 * - 指定的模板在当前主题里不存在时回退默认页，不是 500 / 回退 JSON（v10 会模板缺失报错；主题随时可换，
 *   残留一个旧主题的模板名不应把页面打挂）。
 */
final class TypeTemplate
{
    /** `type` 表上允许当作模板名读取的列。 */
    private const TYPE_FIELDS = ['tpl', 'tpl_list', 'tpl_detail', 'tpl_play', 'tpl_down'];

    /** 内容表 => 允许当作模板名读取的列（v10 `vod_tpl`/`vod_tpl_play`/`vod_tpl_down`、`<模块>_tpl`）。 */
    private const CONTENT_FIELDS = [
        'vod'     => ['tpl', 'tpl_play', 'tpl_down'],
        'art'     => ['tpl'],
        'actor'   => ['tpl'],
        'role'    => ['tpl'],
        'topic'   => ['tpl'],
        'website' => ['tpl'],
    ];

    /** 分类模块 => 模板目录（v10 `type()`/`show()` 所在的控制器）。 */
    private const TYPE_DIR = [1 => 'vod', 2 => 'art', 8 => 'actor', 11 => 'website', 12 => 'manga'];

    /** 分类页筛选参数（v11 分类页查询键）——有任何一个就是 v10 的 `show`（筛选页），否则是 `type`（分类页）。 */
    private const SHOW_KEYS = ['area', 'class', 'year', 'letter', 'vod_lang', 'lang', 'state', 'version', 'order', 'tag', 'level'];

    /**
     * 内容页：内容自身模板 → 分类模板 → 默认（v10 `mac_tpl_fetch(<模块>, <内容字段 ?: 分类字段>, <默认>)`）。
     *
     * @param string      $domain       内容表兼模板目录：`vod`、`art`、`actor`、`role`、`topic`、`website`
     * @param string      $field        内容表列：`tpl`/`tpl_play`/`tpl_down`
     * @param string|null $typeField    分类表列（`tpl_detail`/`tpl_play`/`tpl_down`）；角色、专题没有分类，传 `null`
     * @param string      $default      默认页名（不带目录），如 `detail`
     *
     * @return string 形如 `vod/detail`，直接交给 `ThemeRenderer::render()`
     */
    public static function content(App $app, string $domain, int $id, string $field, int $typeId, ?string $typeField, string $default): string
    {
        $fallback = $domain . '/' . $default;
        $name     = null;
        if ($id > 0 && in_array($field, self::CONTENT_FIELDS[$domain] ?? [], true)) {
            $name = self::name(Db::name($domain)->where('id', $id)->value($field));
        }
        if ($name === null && $typeField !== null) {
            $name = self::typeName($typeId, $typeField);
        }
        if ($name === null) {
            return $fallback;
        }

        $candidate = $domain . '/' . $name;

        return ThemeRenderer::templateExists($app, $candidate) ? $candidate : $fallback;
    }

    /**
     * 分类页 / 筛选页的自定义模板：`$show` 为真读 `tpl_list`，否则读 `tpl`，模板在模块目录（`vod/<名>`）。
     * 没填、不合规或当前主题没有该文件时返回 `null`，调用方用默认页（原生主题 `type/index`；v10 兼容包 `<模块>/type|show`）。
     */
    public static function typePage(App $app, int $typeId, int $mid, bool $show): ?string
    {
        $dir  = self::TYPE_DIR[$mid] ?? null;
        $name = $dir === null ? null : self::typeName($typeId, $show ? 'tpl_list' : 'tpl');
        if ($name === null) {
            return null;
        }

        $candidate = $dir . '/' . $name;

        return ThemeRenderer::templateExists($app, $candidate) ? $candidate : null;
    }

    /** 请求带任一筛选参数（非空字符串）即 v10 的 `show`（筛选页）。 */
    public static function isShowRequest(Request $request): bool
    {
        foreach (self::SHOW_KEYS as $key) {
            $value = $request->get($key);
            if (is_string($value) && $value !== '') {
                return true;
            }
        }

        return false;
    }

    private static function typeName(int $typeId, string $field): ?string
    {
        if ($typeId <= 0 || !in_array($field, self::TYPE_FIELDS, true)) {
            return null;
        }

        return self::name(Db::name('type')->where('id', $typeId)->value($field));
    }

    /** 去掉 `.html` 后的模板名；空串与不合规（含路径字符等）返回 `null`，当没填。 */
    private static function name(mixed $raw): ?string
    {
        $name = str_replace('.html', '', trim(is_string($raw) ? $raw : ''));

        // 空串也不匹配 `{1,30}`，所以不需要单独判空；`\z` 而不是 `$`，后者允许尾部换行（trim 之后本来到不了，双保险）。
        return preg_match('/\A[A-Za-z0-9_-]{1,30}\z/', $name) === 1 ? $name : null;
    }
}
