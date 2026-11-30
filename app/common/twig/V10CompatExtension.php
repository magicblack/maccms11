<?php

declare(strict_types=1);

namespace app\common\twig;

use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\template\v10compat\V10Functions;
use app\common\service\template\v10compat\V10LangPack;
use app\common\service\template\v10compat\V10PageContextMaps;
use app\common\service\template\v10compat\V10TagListService;
use app\common\service\template\v10compat\V10UrlBuilder;
use app\common\service\template\v10convert\V10FunctionMap;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\ExternalImageProxy;
use app\common\util\ImageProtocol;
use app\common\util\InstallDir;
use app\common\util\LegacyUploadUrl;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 * v10 转换模板（`info.ini` 里 `compat = v10`）的运行时函数。
 *
 * 由 {@see \app\common\util\ThemeRenderer} 只对兼容包注册：转换器生成的 `v10_*`（标签语义）、`mac_*`（v10 模板函数，照
 * `application/common.php` 实现）、`php_*`（白名单内的 PHP 内置函数）。函数名单与转换器共用 {@see V10FunctionMap}。
 *
 * 容错照 v10（PHP 7 下模板函数拿到错类型参数只是告警、返回 null）：`php_*` 吞掉 PHP 8 的 TypeError/ValueError 与告警，返回 null，
 * 不让一处模板写法把整页打成 500。
 */
final class V10CompatExtension extends AbstractExtension
{
    /** 输出本身就是安全 HTML 的函数（不再被自动转义一次）。 */
    private const SAFE = ['php_htmlspecialchars', 'php_json_encode', 'mac_url_create', 'mac_em_replace', 'mac_day', 'mac_url_content_img'];

    public function __construct(
        private readonly V10TagListService $lists,
        private readonly V10UrlBuilder $urls,
        private readonly ConfigService $configService,
    ) {
    }

    public function getFunctions(): array
    {
        $functions = [
            new TwigFunction('v10_list', [$this, 'list'], ['needs_context' => true]),
            new TwigFunction('v10_iter', [self::class, 'iter']),
            new TwigFunction('v10_slice', [self::class, 'slice']),
            new TwigFunction('v10_isset', [self::class, 'isset']),
            new TwigFunction('v10_empty', [V10Functions::class, 'isEmpty']),
            new TwigFunction('v10_in', [self::class, 'in']),
            new TwigFunction('v10_between', [self::class, 'between']),
            new TwigFunction('v10_for_range', [self::class, 'forRange']),
            new TwigFunction('v10_to_array', [self::class, 'toArray']),
            new TwigFunction('v10_url', [$this, 'thinkUrl']),
            new TwigFunction('v10_lang', [$this, 'lang'], ['needs_context' => true]),
            new TwigFunction('v10_config', [$this, 'config'], ['needs_context' => true]),
        ];
        foreach (V10FunctionMap::PHP as $name) {
            $functions[] = new TwigFunction('php_' . $name, static fn (mixed ...$args): mixed => self::callPhp($name, array_values($args)), self::options('php_' . $name));
        }
        foreach (V10FunctionMap::MAC as $name) {
            $method      = lcfirst(str_replace('_', '', ucwords(substr($name, 4), '_')));
            $callable    = 'mac' . ucfirst($method);
            $functions[] = new TwigFunction($name, fn (mixed ...$args): mixed => $this->{$callable}(...$args), self::options($name) + (in_array($name, ['mac_friend_date', 'mac_url_img'], true) ? ['needs_context' => true] : []));
        }

        return $functions;
    }

    /**
     * @return array<string, mixed>
     */
    private static function options(string $name): array
    {
        return in_array($name, self::SAFE, true) ? ['is_safe' => ['html']] : [];
    }

    /**
     * `php_<name>()`：白名单内的 PHP 函数；`json_encode` 固定加 HEX 标志，`htmlspecialchars` 缺省 `ENT_QUOTES`。
     *
     * @param list<mixed> $args
     */
    public static function callPhp(string $name, array $args): mixed
    {
        if (!in_array($name, V10FunctionMap::PHP, true)) {
            return null;
        }
        if ($name === 'json_encode') {
            // 偏离表第 3 条（类 2 安全）：固定加 JSON_HEX_*，模板带 JSON_UNESCAPED_SLASHES 时也不会被 `</script>` 截断。
            return json_encode($args[0] ?? null, (int) ($args[1] ?? 0) | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }
        if ($name === 'htmlspecialchars') {
            return htmlspecialchars(V10Functions::str($args[0] ?? ''), isset($args[1]) ? (int) $args[1] : ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
        }
        try {
            $result = @$name(...$args);
        } catch (\TypeError|\ValueError|\ArgumentCountError) {
            return null;
        }

        return $result;
    }

    // ------------------------------------------------------------------ v10_*

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>
     */
    public function list(array $context, string $kind, array $attrs): array
    {
        $param   = is_array($context['param'] ?? null) ? $context['param'] : [];
        $globals = is_array($context['GLOBALS'] ?? null) ? $context['GLOBALS'] : [];
        if ($kind === 'comment') {
            // v10 `Maccms::tagComment()`：详情页赋了 `$comment_mid`/`$comment_rid` 时强制覆盖标签的 mid/rid
            foreach (['mid' => 'comment_mid', 'rid' => 'comment_rid'] as $attr => $var) {
                if (isset($context[$var])) {
                    $attrs[$attr] = $context[$var];
                }
            }
        }

        return $this->lists->list($kind, $attrs, $param, (int) ($globals['type_id'] ?? 0), is_string($context['lang'] ?? null) ? $context['lang'] : null);
    }

    /**
     * @return array<mixed>
     */
    public static function iter(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value instanceof \Traversable) {
            return iterator_to_array($value);
        }

        return [];
    }

    /**
     * @return array<mixed>
     */
    public static function slice(mixed $value, int $offset, ?int $length): array
    {
        return array_slice(self::iter($value), $offset, $length, true);
    }

    public static function isset(mixed ...$values): bool
    {
        foreach ($values as $v) {
            if ($v === null) {
                return false;
            }
        }

        return true;
    }

    public static function in(mixed $value, mixed $list): bool
    {
        $items = is_array($list) ? $list : explode(',', V10Functions::str($list));

        return in_array($value, $items);
    }

    public static function between(mixed $value, mixed $range): bool
    {
        $items = is_array($range) ? array_values($range) : explode(',', V10Functions::str($range));

        return $value >= ($items[0] ?? null) && $value <= ($items[1] ?? null);
    }

    /**
     * `{for}`：`for ($i = start; $i <cmp> end; $i += step)`，最多 10000 次（防止模板写错造成死循环）。
     *
     * @return list<int|float>
     */
    public static function forRange(mixed $start, mixed $end, mixed $step, string $cmp): array
    {
        $i    = is_numeric($start) ? $start + 0 : 0;
        $end  = is_numeric($end) ? $end     + 0 : 0;
        $step = is_numeric($step) ? $step   + 0 : 1;
        $out  = [];
        while (count($out) < 10000) {
            $ok = match ($cmp) {
                'lt'    => $i < $end,
                'elt'   => $i <= $end,
                'gt'    => $i > $end,
                'egt'   => $i >= $end,
                'eq'    => $i == $end,
                'neq'   => $i != $end,
                default => false,
            };
            if (!$ok || $step == 0) {
                break;
            }
            $out[] = $i;
            $i += $step;
        }

        return $out;
    }

    /**
     * @return array<mixed>
     */
    public static function toArray(mixed $value): array
    {
        return is_array($value) ? $value : ($value === null ? [] : [$value]);
    }

    public function thinkUrl(mixed $url, mixed $vars = []): string
    {
        return $this->urls->think(V10Functions::str($url), $vars);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function lang(array $context, mixed $key): string
    {
        return V10LangPack::get(V10Functions::str($key), V10Functions::str($context['lang'] ?? 'zh-Hans'));
    }

    /**
     * ThinkPHP `config('maccms.<scope>.<key>')` / `config('mctheme')`：只从渲染上下文里已经给模板的那份配置取值——
     * `GLOBALS.config`（{@see V10PageContext} 挑出的、v10 模板本来就读得到的几组）与 `tplconfig`（`mctheme`）。
     * 不直接读 ConfigService：那里有支付、邮件、AI 的密钥，第三方模板包不能借这个函数读出来（偏离：v10 模板可读全部配置，类 2 安全）。
     * 找不到给 null，同 v10 读未定义键。
     *
     * @param array<string, mixed> $context
     */
    public function config(array $context, mixed $name): mixed
    {
        $parts = explode('.', V10Functions::str($name));
        if ($parts[0] === 'maccms') {
            array_shift($parts);
        }
        $scope  = (string) array_shift($parts);
        $config = is_array($context['GLOBALS'] ?? null) && is_array($context['GLOBALS']['config'] ?? null) ? $context['GLOBALS']['config'] : [];
        $value  = $scope === 'mctheme' ? ($context['tplconfig'] ?? null) : ($config[$scope] ?? null);
        foreach ($parts as $p) {
            if (!is_array($value) || !array_key_exists($p, $value)) {
                return null;
            }
            $value = $value[$p];
        }

        return is_bool($value) ? (int) $value : $value;
    }

    // ------------------------------------------------------------------ mac_*

    public function macUrl(mixed $model, mixed $param = [], mixed $info = []): string
    {
        return $this->urls->model(V10Functions::str($model), is_array($param) ? $param : [], is_array($info) ? $info : []);
    }

    public function macUrlType(mixed $info, mixed $param = [], mixed $flag = 'type'): string
    {
        return is_array($info) ? $this->urls->type($info, is_array($param) ? $param : [], V10Functions::str($flag)) : '';
    }

    /**
     * `mac_url_img()`。另：v10 主题配置（`mctheme.php`）里的图片常写成 v10 模板目录下的路径（`template/default/images/nav/nav2.png`），
     * 转换后这些文件在当前模板包的 `asset/` 下（`images/` 等目录整体移入），按同一规则换成包内地址；v11 没有 `/template/` 目录。
     *
     * @param array<string, mixed> $context
     */
    public function macUrlImg(array $context, mixed $url): string
    {
        $str = V10Functions::str($url);
        if (preg_match('#\A/?template/[^/]+/(.+)\z#', $str, $m) === 1 && is_string($context['maccms']['path_tpl'] ?? null)) {
            return $context['maccms']['path_tpl'] . (str_starts_with($m[1], 'asset/') ? substr($m[1], 6) : $m[1]);
        }

        return LegacyApiSupport::imageUrl($url);
    }

    public function macUrlContentImg(mixed $content): string
    {
        $upload = $this->configService->get('upload');
        $html   = ExternalImageProxy::applyToContent(ImageProtocol::apply(V10Functions::str($content), ImageProtocol::fromConfig($this->configService)), (string) ($upload['img_key'] ?? ''), (string) ($upload['img_api'] ?? ''));

        // ：正文里 v10 本地上传的 `/upload/…`（v10 由本机目录返回）→ 对象存储公开地址；remote 模式照 v10 不动。
        return (string) ($upload['mode'] ?? 'local') === 'remote' ? $html : LegacyUploadUrl::rewriteContent($html, InstallDir::current());
    }

    public function macUrlPage(mixed $url, mixed $num): string
    {
        return V10Functions::urlPage($url, $num);
    }

    /**
     * `mac_url_create()`（`common.php:3427`）：逗号/斜杠/竖线分隔的名字串 → 搜索链接 HTML。名字做 HTML 转义（v10 不转义，类 2 安全）。
     */
    public function macUrlCreate(mixed $str, mixed $type = 'actor', mixed $flag = 'vod', mixed $ac = 'search', mixed $sp = '&nbsp;'): string
    {
        $str = V10Functions::str($str);
        if ($str === '' || $str === '0') {
            return '未知';
        }
        $str = trim(str_replace([' / ', '/', '|', ',', '，', ',,'], ',', $str), ',');
        $arr = [];
        foreach (explode(',', $str) as $tag) {
            if (preg_match('/[\x{2E80}-\x{9FFF}]+/u', $tag) === 1 && str_contains($tag, ' ')) {
                foreach (explode(' ', $tag) as $part) {
                    $arr[] = $part;
                }
            } else {
                $arr[] = $tag;
            }
        }
        $out = '';
        foreach ($arr as $v) {
            $href = $this->urls->model(V10Functions::str($flag) . '/' . V10Functions::str($ac), [V10Functions::str($type) => $v]);
            $out .= '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '" target="_blank">' . htmlspecialchars($v, ENT_QUOTES) . '</a>' . V10Functions::str($sp);
        }

        return $out;
    }

    public function macUrlSearch(mixed $param = [], mixed $flag = 'vod'): string
    {
        return $this->urls->model(V10Functions::str($flag) . '/search', is_array($param) ? $param : []);
    }

    public function macUrlLabel(mixed $file): string
    {
        $file = str_replace('\\', '/', V10Functions::str($file));
        if (str_contains($file, '.')) {
            $file = explode('.', $file)[0];
        }

        return $this->urls->model('label/' . $file);
    }

    public function macUrlVodDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('vod', $info) : '';
    }

    public function macUrlVodPlay(mixed $info, mixed $param = []): string
    {
        return $this->episodeUrl('play', 'vod_play_list', $info, $param);
    }

    public function macUrlVodDown(mixed $info, mixed $param = []): string
    {
        return $this->episodeUrl('down', 'vod_down_list', $info, $param);
    }

    public function macUrlMangaPlay(mixed $info, mixed $param = []): string
    {
        return $this->episodeUrl('manga_chapter', 'manga_page_list', $info, $param);
    }

    /**
     * `mac_url_vod_play($info, 'first')` 取第一组第一集；否则 sid/nid 小于 1 时取 1。
     */
    private function episodeUrl(string $pageType, string $listKey, mixed $info, mixed $param): string
    {
        if (!is_array($info)) {
            return '';
        }
        if ($param === 'first') {
            $list = is_array($info[$listKey] ?? null) ? $info[$listKey] : [];
            $sid  = (int) array_key_first($list);
            $urls = is_array($list[$sid]['urls'] ?? null) ? $list[$sid]['urls'] : [];
            $nid  = (int) array_key_first($urls);
            if ($sid === 0 || $nid === 0) {
                return '';
            }
            $param = ['sid' => $sid, 'nid' => $nid];
        }
        $param = is_array($param) ? $param : [];

        return $this->urls->episode($pageType, $info, max(1, (int) ($param['sid'] ?? 1)), max(1, (int) ($param['nid'] ?? 1)));
    }

    public function macUrlVodSearch(mixed $param = []): string
    {
        return $this->urls->model('vod/search', is_array($param) ? $param : []);
    }

    public function macUrlVodIndex(mixed $param = []): string
    {
        return $this->indexUrl('vod', $param);
    }

    public function macUrlArtDetail(mixed $info, mixed $param = []): string
    {
        if (!is_array($info)) {
            return '';
        }
        $url  = $this->urls->detail('art', $info);
        $page = (int) (is_array($param) ? ($param['page'] ?? 0) : 0);
        if ($page < 2 || $url === '') {
            return $url;
        }

        // ：v10 `mac_url()` 的 `art/detail` 静态分支（`common.php:3040-3047`）分页为 `path + page_sp + N`；没开静态的走 v11 分页地址
        return $this->urls->staticPage('art/detail', $page, $info) ?? '/art/' . (int) ($info['art_id'] ?? 0) . '/' . $page;
    }

    public function macUrlArtIndex(mixed $param = []): string
    {
        return $this->indexUrl('art', $param);
    }

    public function macUrlMangaDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('manga', $info) : '';
    }

    public function macUrlActorDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('actor', $info) : '';
    }

    public function macUrlActorIndex(mixed $param = []): string
    {
        return $this->indexUrl('actor', $param);
    }

    public function macUrlRoleDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('role', $info) : '';
    }

    public function macUrlRoleIndex(mixed $param = []): string
    {
        return $this->indexUrl('role', $param);
    }

    public function macUrlPlotDetail(mixed $info, mixed $param = []): string
    {
        return is_array($info) ? $this->urls->model('plot/detail', ['page' => is_array($param) ? ($param['page'] ?? '') : ''], $info) : '';
    }

    /** ：v10 `common.php:3526` */
    public function macUrlPlotIndex(mixed $param = []): string
    {
        return $this->indexUrl('plot', $param);
    }

    /** ：v10 `common.php:3534`，`mac_url('vod/plot', $param, $info)` */
    public function macUrlVodPlot(mixed $info, mixed $param = []): string
    {
        return is_array($info) ? $this->urls->model('vod/plot', is_array($param) ? $param : [], $info) : '';
    }

    /** ：v10 `common.php:3538`，`mac_url('vod/role', $param, $info)` */
    public function macUrlVodRole(mixed $info, mixed $param = []): string
    {
        return is_array($info) ? $this->urls->model('vod/role', is_array($param) ? $param : [], $info) : '';
    }

    public function macUrlTopicDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('topic', $info) : '';
    }

    public function macUrlTopicIndex(mixed $param = []): string
    {
        return $this->indexUrl('topic', $param);
    }

    public function macUrlWebsiteDetail(mixed $info): string
    {
        return is_array($info) ? $this->urls->detail('website', $info) : '';
    }

    public function macUrlWebsiteIndex(mixed $param = []): string
    {
        return $this->indexUrl('website', $param);
    }

    private function indexUrl(string $kind, mixed $param): string
    {
        return $this->urls->model($kind . '/index', ['page' => is_array($param) ? ($param['page'] ?? '') : '']);
    }

    public function macFilterHtml(mixed $str): string
    {
        return V10Functions::filterHtml($str);
    }

    public function macFilterXss(mixed $str): string
    {
        return LegacyApiSupport::filterXss($str);
    }

    public function macSubstring(mixed $str, mixed $length = 0, mixed $start = 0): string
    {
        return V10Functions::substring($str, $length, $start);
    }

    public function macDefault(mixed $s, mixed $def = ''): mixed
    {
        return V10Functions::defaultValue($s, $def);
    }

    public function macDay(mixed $t, mixed $f = '', mixed $c = '#FF0000'): string
    {
        return V10Functions::day($t, $f, $c);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function macFriendDate(array $context, mixed $time): string|false
    {
        return V10Functions::friendDate($time, V10Functions::str($context['lang'] ?? 'zh-Hans'));
    }

    public function macEmReplace(mixed $s): string
    {
        return V10Functions::emReplace($s);
    }

    /** `mac_get_mid()`（`common.php:1743`）。 */
    public function macGetMid(mixed $controller): ?int
    {
        return V10PageContextMaps::MID[strtolower(V10Functions::str($controller))] ?? null;
    }

    /** `mac_get_aid()`（`common.php:1808`）。 */
    public function macGetAid(mixed $controller, mixed $action = ''): int
    {
        return V10PageContextMaps::aid(V10Functions::str($controller), V10Functions::str($action));
    }

    /** `mac_format_text()`（`common.php`）：常见分隔符统一成逗号。 */
    public function macFormatText(mixed $str, mixed $allowSpace = false): string
    {
        $finder = ['/', '，', '|', '、', ',,', ',,,'];
        if ($allowSpace === false) {
            $finder[] = ' ';
        }

        return str_replace($finder, ',', V10Functions::str($str));
    }

    /** `mac_get_user_portrait()`：v11 会员头像（未设置给 v10 默认图）。 */
    public function macGetUserPortrait(mixed $userId = null): string
    {
        $id = (int) $userId;
        if ($id < 1) {
            return LegacyUserPortrait::of(null);
        }

        return LegacyUserPortrait::forUserIds([$id])[$id] ?? LegacyUserPortrait::of(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function macPageParam(mixed $total, mixed $size, mixed $current, mixed $url, mixed $half = 5): array
    {
        return V10Functions::pageParam((int) $total, (int) $size, (int) $current, V10Functions::str($url), (int) $half);
    }

    /** `mac_long2ip()`：后两段打码。 */
    public function macLong2ip(mixed $ip): string
    {
        $str = is_numeric($ip) ? (string) long2ip((int) $ip) : V10Functions::str($ip);

        return (string) preg_replace('~(\d+)\.(\d+)\.(\d+)\.(\d+)~', '$1.$2.*.*', $str);
    }

    /**
     * v10 页面变量里本身就是 HTML 的值（`$player_data` 等）包成 Twig 安全串，不被自动转义。
     */
    public static function markup(string $html): Markup
    {
        return new Markup($html, 'UTF-8');
    }
}
