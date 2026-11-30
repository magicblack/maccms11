<?php

declare(strict_types=1);

namespace app\web\controller\concern;

use app\common\service\ConfigService;
use app\common\util\PagedCanonical;

/**
 * 前台补页共用的语言解析与页面基础数据。
 * 使用方需有 `$this->configService`（{@see ConfigService}）与 `$this->request`。
 */
trait ResolvesPageContext
{
    private function resolveLang(string $lang): string
    {
        $enabled = (array) $this->configService->get('lang')['enabled'];
        $default = (string) $this->configService->get('lang')['default'];
        if ($lang !== '' && !in_array($lang, $enabled, true)) {
            abort(404);
        }

        return $lang === '' ? $default : $lang;
    }

    /**
     * @param int $page 分页列表的当前页码；> 1 时 canonical / alternates 指向当前页码
     *
     * @return array<string, mixed>
     */
    private function pageContext(string $activeLang, string $path, int $page = 1): array
    {
        $enabled = (array) $this->configService->get('lang')['enabled'];
        $default = (string) $this->configService->get('lang')['default'];

        $alternates = [];
        foreach ($enabled as $alt) {
            $alternates[] = ['lang' => $alt, 'href' => PagedCanonical::of($alt === $default ? $path : '/' . $alt . $path, $page)];
        }

        return [
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $default,
                'enabled_langs' => $enabled,
            ],
            'lang'     => $activeLang,
            'page'     => ['canonical' => PagedCanonical::of($activeLang === $default ? $path : '/' . $activeLang . $path, $page), 'alternates' => $alternates],
            'trace_id' => (string) $this->request->traceId,
        ];
    }

    /**
     * @param array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int} $result
     *
     * @return array{page: int, per_page: int, total: int, total_pages: int}
     */
    private function paginationOf(array $result): array
    {
        return [
            'page'        => $result['page'],
            'per_page'    => $result['per_page'],
            'total'       => $result['total'],
            'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
        ];
    }
}
