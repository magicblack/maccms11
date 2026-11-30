<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\service\ConfigService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\ThemeRenderer;
use app\Request;
use think\Response;

/**
 * 插件控制器基类：渲染主题模板 + 复用前台 VodPublicService 列表（去 mock）。
 *
 * `PluginRegistry::get()` 用 `new $class()` 构造、不走容器自动注入，
 * 所以这里用 `app()` 助手现取服务（与既有插件惯用法一致）。
 */
abstract class Base
{
    /**
     * @param string               $template 主题内模板相对路径，如 `short_drama/index`
     * @param array<string, mixed> $data     页面数据
     */
    protected function render(string $template, array $data = []): Response
    {
        if (!isset($data['k_cfg'])) {
            $data['k_cfg'] = $this->buildKCfg();
        }
        $data += $this->sharedContext();

        return ThemeRenderer::render(app(), $template, $data, true, $template);
    }

    /**
     * 公共外壳变量（`site` / `lang`）。
     *
     * 插件控制器不继承 `web\BaseController`，不会自动带这两个变量；`ThemeRenderer` 也只在
     * `$data['site']` 已存在时覆盖站点名。缺了 `site`，`base.twig` 的 `<title>` 会渲染成
     * 「短剧 - 」（`{{ site.name }}` 为空），`<html lang>` 也跟着空。
     *
     * `lang` 与会员页同口径：插件路由（`/playlists` 等）不在
     * `LangPrefixedLinks::SEGMENTS` 内，没有 `/{lang}/…` 变体，也不进页面缓存；
     * 读切语言写下的 `content_lang` cookie，校验后注入，供 `T.t(key, lang)` 与
     * `<html lang>` / JS 字典对齐。
     *
     * @return array{site: array{name: string, default_lang: string, enabled_langs: array<int, string>}, lang: string}
     */
    private function sharedContext(): array
    {
        try {
            $cfg  = app(ConfigService::class);
            $site = (array) $cfg->get('site');
            $lang = (array) $cfg->get('lang');
        } catch (\Throwable $e) {
            return [
                'site' => ['name' => '', 'default_lang' => '', 'enabled_langs' => []],
                'lang' => '',
            ];
        }

        $defaultLang = (string) ($lang['default'] ?? '');

        return [
            'site' => [
                'name'          => (string) ($site['name'] ?? ''),
                'default_lang'  => $defaultLang,
                'enabled_langs' => (array) ($lang['enabled'] ?? []),
            ],
            'lang' => $this->resolveContentLang($lang, $defaultLang),
        ];
    }

    /**
     * 切语言 cookie → 已启用语言码；缺失 / 非法回落默认（与 MemberPageController::baseEnvelope 一致）。
     *
     * @param array<string, mixed> $langCfg
     */
    private function resolveContentLang(array $langCfg, string $defaultLang): string
    {
        $enabled = array_values(array_filter((array) ($langCfg['enabled'] ?? []), 'is_string'));
        try {
            $cookieLang = request()->cookie('content_lang');
        } catch (\Throwable $e) {
            return $defaultLang;
        }

        return is_string($cookieLang) && in_array($cookieLang, $enabled, true)
            ? $cookieLang
            : $defaultLang;
    }

    /**
     * 主题配置袋：插件字段 + apk/ads 派生。助手未注册时回落空袋，模板用 default。
     *
     * @return array<string, mixed>
     */
    protected function buildKCfg(): array
    {
        try {
            /** @var KanjuThemeConfig $cfg */
            $cfg = app(KanjuThemeConfig::class);

            return $cfg->bag();
        } catch (\Throwable $e) {
            return ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
        }
    }

    protected function redirect(string $to): Response
    {
        return redirect($to, 302);
    }

    public function home(): Response
    {
        return $this->redirect('/');
    }

    protected function activeLang(): string
    {
        /** @var ConfigService $cfg */
        $cfg     = app(ConfigService::class);
        $langCfg = (array) $cfg->get('lang');
        $default = (string) ($langCfg['default'] ?? 'zh-Hans');

        return $this->resolveContentLang($langCfg, $default);
    }

    protected function identity(Request $request): string
    {
        return ClientIdentity::resolve($request, app(UserAuthService::class));
    }

    /**
     * @param array<string, mixed> $query
     * @param bool                 $includeMidnight 只在已过午夜门闸后传 true（见 {@see VodPublicService::list()}）
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    protected function listVods(Request $request, array $query, bool $includeMidnight = false): array
    {
        /** @var VodPublicService $vods */
        $vods   = app(VodPublicService::class);
        $result = $vods->list($query, $this->activeLang(), $this->identity($request), $includeMidnight);

        return [
            'items'    => array_values($result['items']),
            'total'    => $result['total'],
            'page'     => $result['page'],
            'per_page' => $result['per_page'],
        ];
    }

    /**
     * mid=1 顶级分类名 → type_id（status=1）。
     *
     * @return array<string, int>
     */
    protected function vodRootTids(): array
    {
        /** @var TypeService $types */
        $types = app(TypeService::class);
        $tree  = $types->publicTree(1, $this->activeLang());
        $map   = [];
        foreach ($tree as $cat) {
            $map[(string) ($cat['name'] ?? '')] = (int) ($cat['id'] ?? 0);
            foreach ($cat['children'] ?? [] as $ch) {
                $map[(string) ($ch['name'] ?? '')] = (int) ($ch['id'] ?? 0);
            }
        }

        return $map;
    }

    /**
     * 把 list() 条目压成短剧/卡片通用形状（title/ep/heat/pic/id/href）。
     *
     * @param array<string, mixed> $it
     *
     * @return array<string, mixed>
     */
    protected function mapCard(array $it): array
    {
        $id   = (int) ($it['id'] ?? 0);
        $name = (string) ($it['name'] ?? '');
        $pic  = (string) ($it['pic'] ?? '');
        if ($pic === '') {
            $pic = (string) ($it['pic_thumb'] ?? '');
        }
        $remarks = (string) ($it['remarks'] ?? '');
        $year    = (int) ($it['year'] ?? 0);
        $area    = (string) ($it['area'] ?? '');
        $meta    = '';
        if ($year > 0 && $area !== '') {
            $meta = $year . ' · ' . $area;
        } elseif ($year > 0) {
            $meta = (string) $year;
        } elseif ($area !== '') {
            $meta = $area;
        } elseif ($remarks !== '') {
            $meta = $remarks;
        }

        return [
            'id'         => $id,
            'title'      => $name,
            'name'       => $name,
            'ep'         => $remarks !== '' ? $remarks : '正片',
            'heat'       => (int) ($it['hits'] ?? 0),
            'hits'       => (int) ($it['hits'] ?? 0),
            'pic'        => $pic,
            'poster'     => $pic, // JS 兼容：优先当完整 URL 用
            'remarks'    => $remarks,
            'meta'       => $meta,
            'year'       => $year,
            'area'       => $area,
            'type_id'    => (int) ($it['type_id'] ?? 0),
            'updated_at' => (string) ($it['updated_at'] ?? ''),
            'href'       => $id > 0 ? '/play/' . $id . '/1/1.html' : '#',
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    protected function mapCards(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            $out[] = $this->mapCard($it);
        }

        return $out;
    }
}
