<?php

declare(strict_types=1);

namespace plugin\lulutheme\controller;

use app\common\service\ConfigService;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\ThemeRenderer;
use app\Request;
use think\Response;

/**
 * lulutheme 插件控制器基类：渲染 lulu 主题模板 + 复用 VodPublicService。
 * PluginRegistry 用 new 实例化，服务经 app() 现取。
 */
abstract class Base
{
    /**
     * @param array<string, mixed> $data
     */
    protected function render(string $template, array $data = []): Response
    {
        return ThemeRenderer::render(app(), $template, $data, true, $template);
    }

    protected function activeLang(): string
    {
        /** @var ConfigService $cfg */
        $cfg = app(ConfigService::class);

        return (string) ($cfg->get('lang')['default'] ?? 'zh-Hans');
    }

    protected function identity(Request $request): string
    {
        return ClientIdentity::resolve($request, app(UserAuthService::class));
    }

    /**
     * @param array<string, mixed> $query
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
            'total'    => (int) $result['total'],
            'page'     => (int) $result['page'],
            'per_page' => (int) $result['per_page'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function detailVod(Request $request, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        try {
            /** @var VodPublicService $vods */
            $vods = app(VodPublicService::class);

            return $vods->detail($id, $this->activeLang(), $this->identity($request));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 读插件配置键；缺省回落 $default。
     *
     * @param mixed $default
     *
     * @return mixed
     */
    protected function pluginConfig(string $key, mixed $default = null)
    {
        try {
            /** @var ConfigService $cfg */
            $cfg = app(ConfigService::class);
            $bag = $cfg->get('plugin.lulutheme');
            if (!array_key_exists($key, $bag)) {
                return $default;
            }

            return $bag[$key];
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * @return array<int, string> type_id => name
     */
    protected function typeNameMap(): array
    {
        /** @var TypeService $types */
        $types = app(TypeService::class);
        $tree  = $types->publicTree(1, $this->activeLang());
        $map   = [];
        foreach ($tree as $cat) {
            $id = (int) ($cat['id'] ?? 0);
            if ($id > 0) {
                $map[$id] = (string) ($cat['name'] ?? '');
            }
            foreach ($cat['children'] ?? [] as $ch) {
                $cid = (int) ($ch['id'] ?? 0);
                if ($cid > 0) {
                    $map[$cid] = (string) ($ch['name'] ?? '');
                }
            }
        }

        return $map;
    }
}
