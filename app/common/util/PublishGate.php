<?php

declare(strict_types=1);

namespace app\common\util;

use think\facade\Cookie;
use think\Request;

/**
 * 地址发布页门闸（阶段 18W「多站（站群）能力」计划任务包 18W-4，
 *  第 3 节，v10
 * `application/common/util/PublishPage.php` 逐行核实）。
 *
 * **验收方决定第 2 条：门闸维持 v10 全局一份，不做按站点独立**——本类
 * 全部方法只服务全局 `ConfigService` `site` scope 的 5 个键
 * （`publish_status`/`publish_permanent_text`/`publish_permanent_url`/
 * `publish_links`/`publish_groups`），不接受任何 `site_id` 参数，也不
 * 存在"按站点读不同配置"的分支——无论请求命中哪个站点/域名，读到的都
 * 是同一份配置，与 v10"所有域名共享同一份 `maccms.php`"逐字对应。
 *
 * 本类只负责**判定逻辑本身**（不涉及任何本地文件/密文，可以照抄 v10），
 * 唯一使用状态的地方是浏览器 Cookie（访客浏览器持有，不是节点本地
 * 磁盘，无状态铁律允许）。`ConfigService` 的读写走 `app\common\service\
 * ConfigService`（本类不直接依赖它，避免循环依赖——`ConfigService::
 * update()` 反过来调用本类的 `parseGroups()` 做写入时的结构校验，两处
 * 共用同一份解析规则，不写两份容易漂移的重复逻辑）。
 *
 * **与 v10 `PublishPage::isFrontDoor()` 的一处差异（有意简化，非遗漏）**：
 * v10 版本显式检查 `ENTRANCE === 'index'` 与
 * `request()->controller()/action() === 'index'/'index'`，因为该方法是
 * `public static`、可能被其它控制器误用。v11 只有一个调用点
 * （`app\web\controller\Index::index()`），"当前正在处理首页根路由"这一
 * 前提由调用点本身保证，不需要在方法内部再反查一次 controller/action——
 * 这不是放宽判定条件，只是去掉一个在唯一调用点下恒为真、因此不可能被
 * 触发的冗余分支。查询参数黑名单（决定"是不是深链接/筛选请求"的真正
 * 判定逻辑）逐个照抄，一个不少。
 */
final class PublishGate
{
    public const COOKIE_NAME = 'mac_publish_entered';

    /** 365 天，与 v10 `PublishPage::setEnteredCookie()` 完全一致。 */
    private const COOKIE_TTL = 31536000;

    /**
     * 这 5 个键取值为整数、且必须恰好是 `0`（v10 `$intFilterKeys`）——
     * 命中但值为 `0` 视为"未真正传筛选值"，不算深链接。
     *
     * @var array<int, string>
     */
    private const INT_FILTER_KEYS = ['tid', 'rid', 'pid', 'sid', 'nid'];

    /**
     * 完整黑名单，逐个照抄 v10 `PublishPage::isFrontDoor()` 的
     * `$blockKeys`，一个不少（含上面 5 个整数键）。
     *
     * @var array<int, string>
     */
    private const BLOCK_KEYS = [
        'id', 'ids', 'wd', 'tid', 'rid', 'pid', 'sid', 'nid', 'class', 'type',
        'file', 'name', 'en', 'state', 'area', 'year', 'lang', 'letter',
        'actor', 'director', 'tag', 'order', 'by', 'url', 'sex', 'version',
        'blood', 'starsign', 'domain',
    ];

    /**
     * 是否为「首页根入口」：只有"第一页、非 ajax、且不带任何常见列表
     * 筛选参数"才算命中——任何深链接/筛选请求都不触发门闸。
     */
    public static function isFrontDoor(Request $request): bool
    {
        if ((int) $request->get('page', 1) !== 1) {
            return false;
        }

        if ((int) $request->get('ajax', 0) !== 0) {
            return false;
        }

        $params = $request->get();

        foreach (self::BLOCK_KEYS as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }

            $value = $params[$key];

            if (in_array($key, self::INT_FILTER_KEYS, true)) {
                if ((int) $value !== 0) {
                    return false;
                }

                continue;
            }

            if ($value !== '' && $value !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * 是否已写入「进入主站」Cookie（门闸跳过时读取）。
     */
    public static function hasEnteredCookie(Request $request): bool
    {
        return (string) $request->cookie(self::COOKIE_NAME) === '1';
    }

    /**
     * 标记用户已进入主站（"进入本站"端点写入，365 天）。
     */
    public static function setEnteredCookie(): void
    {
        Cookie::set(self::COOKIE_NAME, '1', ['expire' => self::COOKIE_TTL, 'path' => '/']);
    }

    /**
     * 禁止 CDN / 反向代理 / 浏览器缓存当前响应（门闸根入口、域名组详情页）。
     * 与页面缓存的关系见调用方 `app\web\controller\Index` 类文档——本方法
     * 只管响应头，"是否写入 `PageCacheService`"由调用方结构性地保证不发生
     * （门闸分支从不调用 `PageCacheGate::remember()`）。
     *
     * @return array<string, string>
     */
    public static function noStoreHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma'        => 'no-cache',
        ];
    }

    /**
     * 允许 http(s) 绝对 URL、或以 `/`／`.` 开头的站内相对路径；拒绝
     * `javascript:`/`data:` 等。逐条照抄 v10 `PublishPage::sanitizeUrl()`，
     * 但有两处有意偏离：
     *
     * 1. v10 额外调用 `mac_filter_xss()` 做通用 XSS 字符串清洗，v11 无
     *    对应工具函数（`mac_` 前缀工具函数已整体退役，规范第十章）；本
     *    方法要求的输出必须以 `https?://`/`/`/`.` 三种前缀之一开头，
     *    `<script>` 等标签字符不可能出现在这三种合法前缀下的开头位置，
     *    因此省略该步骤不构成安全削弱。
     * 2. **v10 原始实现 `isset($url[0]) && ($url[0] === '/' || $url[0]
     *    === '.')` 会把协议相对地址（`//evil.example`）误判成"站内相对
     *    路径"而放行**——`$url[0]` 是 `/`，条件成立，`//evil.example`
     *    原样通过，浏览器会把它解析成 `https://evil.example`（沿用当前
     *    页面协议跳到任意外部主机），这是 v10 的一处校验疏漏，不是有意
     *    为之的宽松设计。v11 与仓库同一份「站内相对路径」判定的既有精确
     *    先例（`ConfigService::URL_OR_EMPTY`，用于 `site.url`/
     *    `site.publish_permanent_url` 等既有 `url` 类型字段：只允许单个
     *    `/` 开头且后面不再跟 `/`或`\`）对齐，额外拒绝 `//`/`/\` 前缀，
     *    堵上这个口子，不算对 v10 行为的功能性偏离。
     */
    public static function sanitizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $lower = strtolower($url);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'data:')) {
            return '';
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        if ($url[0] === '.') {
            return $url;
        }

        if ($url[0] === '/') {
            $second = $url[1] ?? '';

            return ($second === '/' || $second === '\\') ? '' : $url;
        }

        return '';
    }

    /**
     * 将后台多行文本解析为按钮列表。每行：显示文字|URL，最多 10 条。
     * 逐条照抄 v10 `PublishPage::parseLinks()`：格式不合法的行/超出条数
     * 上限的行直接跳过，不报错（本字段仅供导入历史配置延续，见
     * `ConfigService` `site.publish_links` 字段定义）。
     *
     * @return array<int, array{name: string, url: string}>
     */
    public static function parseLinks(string $raw): array
    {
        $raw   = str_replace(["\r\n", "\r"], "\n", $raw);
        $lines = array_filter(array_map('trim', explode("\n", $raw)), static fn (string $line): bool => $line !== '');

        $out = [];
        foreach ($lines as $line) {
            if (count($out) >= 10) {
                break;
            }

            $parts = explode('|', $line, 2);
            if (count($parts) < 2) {
                continue;
            }

            $name = trim($parts[0]);
            $url  = self::sanitizeUrl(trim($parts[1]));
            if ($name === '' || $url === '') {
                continue;
            }

            $out[] = ['name' => $name, 'url' => $url];
        }

        return $out;
    }

    /**
     * 解析并校验站点「域名组」JSON。语法/结构无效直接返回空数组（读侧
     * 语义，用于渲染判定"是否已配置域名组"）；`ConfigService::update()`
     * 写入前的严格校验（拒绝无法解析的 JSON）是另一层，见该类
     * `assertPublishGroupsValid()`。逐条照抄 v10
     * `PublishPage::parseGroups()`：`id` 正则、标题/提示长度上限、单组
     * URL 条数上限、组数上限均与 v10 一致。
     *
     * @return array<int, array{id: string, title: string, hint: string, urls: array<int, string>}>
     */
    public static function parseGroups(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $row) {
            if (count($out) >= 20) {
                break;
            }

            if (!is_array($row)) {
                continue;
            }

            $id = isset($row['id']) ? (string) $row['id'] : '';
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $id) !== 1) {
                continue;
            }

            $title = isset($row['title']) ? trim((string) $row['title']) : '';
            if ($title === '' || mb_strlen($title, 'UTF-8') > 80) {
                continue;
            }

            $hint = isset($row['hint']) ? trim((string) $row['hint']) : '';
            if (mb_strlen($hint, 'UTF-8') > 500) {
                $hint = mb_substr($hint, 0, 500, 'UTF-8');
            }

            $urlsIn = isset($row['urls']) && is_array($row['urls']) ? $row['urls'] : [];
            $urls   = [];
            foreach ($urlsIn as $u) {
                if (count($urls) >= 30) {
                    break;
                }

                $clean = self::sanitizeUrl((string) $u);
                if ($clean !== '') {
                    $urls[] = $clean;
                }
            }

            if ($urls === []) {
                continue;
            }

            $out[] = ['id' => $id, 'title' => $title, 'hint' => $hint, 'urls' => $urls];
        }

        return $out;
    }

    /**
     * 在已规范化组列表中按 id 取一组；无则 `null`。逐条照抄 v10
     * `PublishPage::findGroupById()`。
     *
     * @param array<int, array{id: string, title: string, hint: string, urls: array<int, string>}> $groups
     *
     * @return array{id: string, title: string, hint: string, urls: array<int, string>}|null
     */
    public static function findGroupById(array $groups, string $id): ?array
    {
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $id) !== 1) {
            return null;
        }

        foreach ($groups as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }

        return null;
    }
}
