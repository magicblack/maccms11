<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\model\User;
use think\App;

/**
 * 原生主题广告位的显示判断，照 v10 默认模板 `template/default/html/ads/*.html`。
 *
 * - `visible()`：全站广告开关 `ads.btn`（三态）。v10 每个广告片段都包着
 *   `($ads.btn eq 1 || ($ads.btn eq 2 && $user.group_id lt 3))`——`2` 是「VIP 会员隐藏」，会员组 id ≥ 3 的访客不显示。
 *   未登录按游客组 1（v10 `label_user()` 的游客行）。
 * - `slotRows()`：结构化广告位 `ad_slots.<slot>.ad_data` 里当前该显示的行：v10 `ads_banner1/banner_swiper/icon1/bottom/sitejs.html`
 *   顶部那段 `{php}` 的过滤与排序，搬进服务里，模板只管输出。
 *
 * 匿名页面会进页面缓存，缓存键只区分登录与否；匿名访客恒为游客组，判断结果与缓存一致。登录态页面默认不缓存
 * （`page_cache.disable_for_authenticated`），见 `PageCacheGate`。
 */
final class ThemeAdsService
{
    /** 响应式断点：与 auth hero `hero_image_mobile` 一致。 */
    public const PICTURE_MAX_WIDTH = '640px';

    /** v10 各位要求非空的字段（`sitejs` 另外不看到期时间） */
    private const REQUIRED = [
        'banner1'       => ['image|image_mobile', 'url'],
        'banner_swiper' => ['image|image_mobile', 'url'],
        'icon1'         => ['url', 'image|image_mobile'],
        // `code` 可写可图（见 rowHtml）：只上传 PC/移动端图片、不写代码的行同样要能显示。
        'bottom' => ['code|image|image_mobile'],
        'sitejs' => ['code|image|image_mobile'],
    ];

    private const VIP_MIN_GROUP_ID = 3;

    public function __construct(
        private readonly App $app,
        private readonly ThemeDisplayConfigService $themeDisplay,
        private readonly UserAuthService $userAuth,
        private readonly UserAccessService $userAccess,
    ) {
    }

    public function visible(): bool
    {
        $btn = $this->themeDisplay->getPublic()['ads']['btn'] ?? 0;

        return match ($btn) {
            1       => true,
            2       => $this->groupId() < self::VIP_MIN_GROUP_ID,
            default => false,
        };
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function slotRows(string $slot): array
    {
        $required = self::REQUIRED[$slot]                                          ?? null;
        $data     = $this->themeDisplay->getPublic()['ad_slots'][$slot]['ad_data'] ?? [];
        if ($required === null || !is_array($data)) {
            return [];
        }

        $rows = [];
        $now  = time();
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (strtolower(trim((string) ($row['active'] ?? 'off'))) !== 'on') {
                continue;
            }
            $expireAt = trim((string) ($row['date'] ?? ''));
            if ($slot !== 'sitejs' && $expireAt !== '') {
                $expireTs = strtotime($expireAt);
                if ($expireTs !== false && $expireTs < $now) {
                    continue;
                }
            }
            foreach ($required as $field) {
                // `a|b` 表示「二选一」（代码或图片），任一非空即通过。
                if (str_contains($field, '|')) {
                    $any = false;
                    foreach (explode('|', $field) as $alt) {
                        if (!empty($row[$alt])) {
                            $any = true;

                            break;
                        }
                    }
                    if (!$any) {
                        continue 2;
                    }

                    continue;
                }
                if (empty($row[$field])) {
                    continue 2;
                }
            }
            $rows[] = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $row);
        }
        // v10 `sitejs` 不排序；其余按 order 整数升序（usort 在 PHP 8 下稳定，同序保持录入顺序）
        if ($slot !== 'sitejs') {
            usort($rows, static fn (array $a, array $b): int => (int) ($a['order'] ?? 0) <=> (int) ($b['order'] ?? 0));
        }

        return $rows;
    }

    /**
     * 轮播插页：按影片数与广告数把广告均匀插进列表（全部广告都会出现）。
     *
     * 把 N 部影片均分成 M 段（前 `N % M` 段多 1 部），每段后跟 1 条广告。
     * 例：6 片 + 3 广告 → 片片广告 ×3；6 片 + 2 广告 → 片片片广告 ×2；影片为空则空列表。
     * 广告多于影片时，部分段长度为 0（连续广告会出现在末尾附近）。
     *
     * @param list<mixed>                      $items 轮播内容（影片等）
     * @param list<array<string, mixed>>        $ads   已过滤的广告行（如 {@see self::slotRows()}('banner_swiper')）
     *
     * @return list<array{kind: 'item'|'ad', item?: mixed, ad?: array<string, mixed>}>
     */
    public static function interleaveCarousel(array $items, array $ads): array
    {
        $n = count($items);
        if ($n === 0) {
            return [];
        }

        $m = count($ads);
        if ($m === 0) {
            $out = [];
            foreach ($items as $item) {
                $out[] = ['kind' => 'item', 'item' => $item];
            }

            return $out;
        }

        $base  = intdiv($n, $m);
        $extra = $n % $m;
        $out   = [];
        $idx   = 0;
        for ($a = 0; $a < $m; $a++) {
            $size = $base + ($a < $extra ? 1 : 0);
            for ($j = 0; $j < $size; $j++) {
                $out[] = ['kind' => 'item', 'item' => $items[$idx]];
                $idx++;
            }
            $out[] = ['kind' => 'ad', 'ad' => $ads[$a]];
        }

        return $out;
    }

    /**
     * `ads.*` 各位（`all/vod_w/vod_r/art_w/art_r/double`）最终要输出的 HTML：**代码优先、图片兜底**。
     *
     * `content` 非空时原样返回（与 v10 一致，第三方联盟代码不受影响）；为空时才用 `pic`/`pic_mobile` + `link`
     * 拼图片链接。两者都没有时返回空串，调用方据此不渲染容器。
     *
     * @param array<string, mixed>            $group 该位的配置（`content` / `pic` / `pic_mobile` / `link`）
     * @param (callable(string): string)|null $resolveImage 图片地址解析（模板侧传 `img_url`）
     */
    public static function codeOrPicHtml(array $group, ?callable $resolveImage = null): string
    {
        $code = is_scalar($group['content'] ?? null) ? (string) $group['content'] : '';
        if (trim($code) !== '') {
            return $code;
        }

        return self::rowHtml([
            'image'        => $group['pic']        ?? '',
            'image_mobile' => $group['pic_mobile'] ?? '',
            'url'          => $group['link']       ?? '',
        ], $resolveImage);
    }

    /**
     * `codeOrPicHtml()` 的组级入口：`ads` 分组缺该位（老数据只有部分键，或主题包自带不完整配置）时按空位处理，
     * 返回空串让模板不渲染容器，而不是抛错。
     *
     * @param array<string, mixed>            $ads 整个 `theme.ads`
     * @param (callable(string): string)|null $resolveImage
     */
    public static function slotCodeHtml(array $ads, string $slot, ?callable $resolveImage = null): string
    {
        $group = $ads[$slot] ?? null;

        return is_array($group) ? self::codeOrPicHtml($group, $resolveImage) : '';
    }

    /**
     * 对联广告某一侧要输出的 HTML：**代码 > 本侧 PC/移动图对 > 公共 PC/移动图对**。
     *
     * 本侧 `pic_{side}` / `pic_{side}_mobile` 任一非空则用本侧；否则回落公共 `pic` / `pic_mobile`。
     * `content` 非空时两侧输出同一段代码，与 v10 一致。
     *
     * **`$fillContainer`**：对联容器是固定宽高的浮层，图片必须由容器决定尺寸（`width/height:100%`）。
     * 若仍写出内联 `height:auto`，内联样式会盖掉模板 `height:100%`，图片按自身比例撑高并遮住底部导航——
     * 这里传 `true` 让图片不带内联尺寸，交给模板 CSS。
     *
     * @param array<string, mixed>            $group `ads.double`
     * @param 'left'|'right'                  $side
     * @param (callable(string): string)|null $resolveImage 图片地址解析（模板侧传 `img_url`）
     */
    public static function doubleHtml(array $group, string $side, ?callable $resolveImage = null): string
    {
        $code = is_scalar($group['content'] ?? null) ? (string) $group['content'] : '';
        if (trim($code) !== '') {
            return $code;
        }

        $picKey       = 'pic_' . $side;
        $picMobileKey = 'pic_' . $side . '_mobile';
        $linkKey      = 'link_' . $side;
        $sidePc       = is_scalar($group[$picKey] ?? null) ? trim((string) $group[$picKey]) : '';
        $sideMobile   = is_scalar($group[$picMobileKey] ?? null) ? trim((string) $group[$picMobileKey]) : '';
        $hasSide      = $sidePc !== '' || $sideMobile !== '';
        $image        = $hasSide ? $sidePc : (is_scalar($group['pic'] ?? null) ? trim((string) $group['pic']) : '');
        $imageMobile  = $hasSide ? $sideMobile : (is_scalar($group['pic_mobile'] ?? null) ? trim((string) $group['pic_mobile']) : '');
        $link         = self::firstNonEmpty($group[$linkKey] ?? '', $group['link'] ?? '');

        return self::rowHtml([
            'image'        => $image,
            'image_mobile' => $imageMobile,
            'url'          => $link,
        ], $resolveImage, 0, true);
    }

    private static function firstNonEmpty(mixed ...$values): string
    {
        foreach ($values as $value) {
            $text = is_scalar($value) ? trim((string) $value) : '';
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * 结构化广告位每行「图片 + 跳转」拼成的 HTML（见 {@see self::rowHtml()}），键与 {@see self::slotRows()} 的下标一一对应。
     *
     * 这是给只有 `code` 列可写的位（`bottom`/`sitejs`）用的兼容出口：运营在后台既可以直接贴广告代码，也可以
     * 只上传图片并填写跳转地址，两条路写的是同一行、渲染进同一个位置。`bottom` 模板据此在 `code` 为空时输出图片。
     *
     * @return array<int, string>
     */
    public function slotRowHtml(string $slot): array
    {
        return $this->rowHtmlList($this->slotRows($slot));
    }

    /**
     * 与 {@see self::slotRowHtml()} 同实现，但由调用方给图片地址解析器（模板侧传 `img_url` 的实现，
     * 保证上传组件存下的相对路径 `uploads/2026…/x.jpg` 与模板直出图片走同一条前缀规则）。
     *
     * @param array<int, array<string, string>> $rows
     * @param (callable(string): string)|null   $resolveImage
     *
     * @return array<int, string>
     */
    public function rowHtmlList(array $rows, ?callable $resolveImage = null, int $maxWidth = 0): array
    {
        $html = [];
        foreach ($rows as $index => $row) {
            $html[$index] = self::rowHtml($row, $resolveImage, $maxWidth);
        }

        return $html;
    }

    /**
     * 一行广告的图片 HTML；PC/移动端都空时返回空串（调用方据此回落到 `code`）。
     *
     * `image` 为 PC、`image_mobile` 为移动端：只填一端时两端互退；两端解析后 URL 不同则输出
     * `<picture>`（`max-width: 640px`），相同则单 `<img>`。地址统一交给 `$resolveImage`（模板 `img_url`）。
     *
     * @param array<string, mixed>            $row
     * @param (callable(string): string)|null $resolveImage 图片地址解析（模板侧传 `img_url` 的实现）
     * @param int                             $maxWidth   居中限宽（px），0 表示铺满容器（底飘等全宽位传 0）。
     * @param bool                            $fillContainer 由容器决定尺寸：不写内联宽高，交给模板 CSS 的 100% 规则。
     */
    public static function rowHtml(array $row, ?callable $resolveImage = null, int $maxWidth = 0, bool $fillContainer = false): string
    {
        $pcResolved     = self::resolveAllowedSrc($row['image'] ?? '', $resolveImage);
        $mobileResolved = self::resolveAllowedSrc($row['image_mobile'] ?? '', $resolveImage);
        $pcFinal        = $pcResolved     !== '' ? $pcResolved : $mobileResolved;
        $mobileFinal    = $mobileResolved !== '' ? $mobileResolved : $pcResolved;
        if ($pcFinal === '') {
            return '';
        }
        $alt = self::esc((string) ($row['note'] ?? ''));
        // 固定宽高容器（对联）交给模板 CSS：内联 `height:auto` 会盖掉模板的 `height:100%`，图片按自身比例撑高。
        $style = '';
        if (!$fillContainer) {
            $height   = trim((string) ($row['height'] ?? ''));
            $widthCss = $maxWidth > 0 ? sprintf('width:100%%;max-width:%dpx;margin:0 auto;', $maxWidth) : 'width:100%;';
            // `object-fit:cover` 是关键：广告位容器宽高比与图片不一致时按比例裁切，而不是把图拉变形。
            if ($height !== '' && preg_match('/^\d{1,4}(px|%)?$/D', $height) === 1) {
                $style = sprintf(' style="%sheight:%s;object-fit:cover;display:block;"', $widthCss, self::esc($height));
            } else {
                $style = sprintf(' style="%sheight:auto;object-fit:cover;display:block;"', $widthCss);
            }
        }
        $img = sprintf('<img src="%s" alt="%s"%s loading="lazy">', self::esc($pcFinal), $alt, $style);
        if ($mobileFinal !== $pcFinal) {
            $img = sprintf(
                '<picture><source media="(max-width: %s)" srcset="%s">%s</picture>',
                self::PICTURE_MAX_WIDTH,
                self::esc($mobileFinal),
                $img,
            );
        }

        $url = trim((string) ($row['url'] ?? ''));
        if ($url !== '') {
            return sprintf('<a href="%s" target="_blank" rel="nofollow noopener">%s</a>', self::esc($url), $img);
        }

        return $img;
    }

    /**
     * @param (callable(string): string)|null $resolveImage
     */
    private static function resolveAllowedSrc(mixed $value, ?callable $resolveImage): string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '' || !self::isAllowedSrc($raw)) {
            return '';
        }

        return $resolveImage !== null ? $resolveImage($raw) : self::imageSrc($raw);
    }

    /**
     * 图片地址归一化：绝对 `http(s)` 原样保留，其余按站内上传路径处理（与模板 `img_url` 过滤器同口径）。
     * 协议相对地址（`//host/x`）与 `javascript:` 之类一律丢弃。
     */
    private static function imageSrc(mixed $value): string
    {
        $path = is_scalar($value) ? trim((string) $value) : '';
        if ($path === '' || !self::isAllowedSrc($path)) {
            return '';
        }
        if (preg_match('#^https?://\S+$#iD', $path) === 1) {
            return $path;
        }

        return '/' . ltrim($path, '/');
    }

    /** 允许的图片地址形态：`http(s)` 绝对地址，或站内相对路径（不含协议相对 `//` 与任何伪协议）。 */
    private static function isAllowedSrc(string $path): bool
    {
        if (str_starts_with($path, '//')) {
            return false;
        }

        return preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $path) !== 1
            || preg_match('#^https?://#i', $path) === 1;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function groupId(): int
    {
        /** @var \app\Request $request */
        $request = $this->app->request;
        try {
            $user = $this->userAuth->resolvePageUser($request);
        } catch (\Throwable) {
            $user = null;
        }

        return $user instanceof User ? $this->userAccess->primaryGroupId((int) $user->id) : 1;
    }
}
