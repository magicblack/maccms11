<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\http\SafeHttpClient;
use app\common\service\http\SafeHttpResponse;
use app\common\service\provide\LegacyProvideFieldMap;
use SimpleXMLElement;

/**
 * 资源站协议客户端（阶段 8「采集与数据交换」计划 8B，v10 事实 1）：经
 * `SafeHttpClient` 拉取 `ac=list|videolist|detail` 的 JSON/XML 响应，标准化成统一
 * 结构，供 `CollectRunService`/`CollectIngestService` 使用。
 *
 * v10 协议要点（v10 事实 1）：JSON 顶层 `page`/`pagecount`/`limit`/`total`
 * + `list` 数组，条目字段按 `mid` 读取 `vod_*`、`art_*`、`manga_*`；XML `<list
 * page pagecount pagesize recordcount>` 属性携带同等分页信息，条目在
 * `<video>` 节点内，播放源在 `<dl><dd flag="...">...</dd></dl>`。
 *
 * 条目字段前缀：vod 资源站是 `vod_*`；art、manga 资源站在 v10 里分别是
 * `art_*`、`manga_*`（`Collect.php` 的 `art_json()`/`manga_json()` 原样透传），所以
 * 按资源站 `mid` 先读自己的前缀、读不到再回退 `vod_*`（8B 起的既有行为）。除 8B 既有的
 * 15 个字段外，还读 v10 `uprule`/`inrule` 需要的 `serial sub class writer version state
 * blurb tv weekday total isend tag plot_name plot_detail down_from down_url douban_id`
 * 以及 art 的 `author`、`from`；源端没有的字段是空串。
 *
 * `collect.param` 是站长填写的附加请求参数，按 v11 取舍 4 经
 * `SafeHttpClient::appendRawParams()` 解析为键值对再编码，不做字符串拼接。
 */
final class CollectSourceClient
{
    public const TYPE_JSON = 1;
    public const TYPE_XML  = 2;

    /**
     * 采集页响应体上限：16 MB。采集页不再与其它出站调用共用 `SafeHttpClient::MAX_PAGE_BYTES`（5 MB，
     * OAuth/短信/CJ 等仍用它）：资源站 detail 页一页 20 条、每条正文数万字符，单页稳定在 5 MB 以上，v10 对采集页没有字节上限。
     * list 与 detail 共用 `fetchPage()`，不分别设上限（同一个资源站两种 `ac` 的页体积同量级）。
     * 取 16 MB 的理由：队列 worker 解码 JSON 的峰值约为响应体的 5–8 倍，16 MB 对应百 MB 量级、仍在常驻 worker 可承受范围；
     * 再大需要分片/流式解析，不在本次范围。超限仍抛 `ResponseTooLargeException`，文案含上限字节数，归类 `too_large` 不变。
     */
    public const MAX_PAGE_BYTES = 16 * 1024 * 1024;

    public function __construct(private readonly SafeHttpClient $httpClient)
    {
    }

    /**
     * @param array<string, mixed> $collect `collect` 表原始行（`url`/`type`/`appid`/`appkey`/`param`）
     * @param array{ac: string, t?: int, h?: int, ids?: array<int, int|string>, wd?: string} $params
     *
     * @return array{page: int, pagecount: int, total: int, list: array<int, array<string, string>>}
     */
    public function fetchPage(array $collect, array $params, int $page): array
    {
        $url      = $this->buildUrl($collect, $params, $page);
        $response = $this->httpClient->get($url, self::MAX_PAGE_BYTES);

        return (int) $collect['type'] === self::TYPE_XML
            // v10 `vod_xml()`：`param` 含 `ct=1`（下载地址模式）时 `<dl>` 是下载源而不是播放源。
            ? $this->parseXmlPage($response->body, str_contains((string) ($collect['param'] ?? ''), 'ct=1'))
            : $this->parseJsonPage($url, $response, (int) ($collect['mid'] ?? 1));
    }

    /**
     * 请求首页 `ac=detail` 并返回原始响应体（不解析）：资源站中心「自动补建播放器」要读的是远端自己的播放来源标识，
     * 而 `fetchPage()` 会把它归一化丢掉原始标签结构，见 `ResourceHubPlayerService`。
     *
     * @param array<string, mixed> $collect `url`/`appid`/`appkey`/`param`
     */
    public function fetchDetailBody(array $collect): string
    {
        return $this->httpClient->get($this->buildUrl($collect, ['ac' => 'detail'], 1), self::MAX_PAGE_BYTES)->body;
    }

    /**
     * 拉取远端分类列表（后台「拉远端分类」端点）：请求首页 `ac=list`，不带
     * `t`/`wd` 等过滤参数，读取响应里的分类清单。资源站未提供分类清单时
     * 返回空数组（调用方据此提示站长手动按远端 `type_id` 数字绑定）。
     *
     * @param array<string, mixed> $collect
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function fetchCategories(array $collect): array
    {
        $url      = $this->buildUrl($collect, ['ac' => 'list'], 1);
        $response = $this->httpClient->get($url, self::MAX_PAGE_BYTES);

        return (int) $collect['type'] === self::TYPE_XML
            ? $this->parseXmlCategories($response->body)
            : $this->parseJsonCategories($url, $response);
    }

    /**
     * 浏览远端条目：拉 `ac=list&pg=&t=&wd=` 一页，
     * 返回分页、远端分类与条目的展示字段，不做入库归一化。`extra` 是 v10 列表模板按模块多出的那一列：
     * vod 播放来源、art 来源、actor 性别、role「演员 / 影片名」、website 地区，manga 没有。
     *
     * @param array<string, mixed>                 $collect
     * @param array{t?: int, wd?: string}          $params
     *
     * @return array{page: int, pagecount: int, total: int, categories: list<array{id: string, name: string}>,
     *     items: list<array{remote_id: string, name: string, remote_type_id: string, remote_type_name: string, extra: string, time: string}>}
     */
    public function fetchBrowsePage(array $collect, array $params, int $page): array
    {
        $url      = $this->buildUrl($collect, ['ac' => 'list'] + $params, $page);
        $response = $this->httpClient->get($url, self::MAX_PAGE_BYTES);

        return (int) $collect['type'] === self::TYPE_XML
            ? $this->parseXmlBrowse($response->body)
            : $this->parseJsonBrowse($url, $response, (int) ($collect['mid'] ?? 1));
    }

    /**
     * @return array{page: int, pagecount: int, total: int, categories: list<array{id: string, name: string}>,
     *     items: list<array{remote_id: string, name: string, remote_type_id: string, remote_type_name: string, extra: string, time: string}>}
     */
    private function parseJsonBrowse(string $url, SafeHttpResponse $response, int $mid): array
    {
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || !isset($decoded['list']) || !is_array($decoded['list'])) {
            throw CollectParseException::jsonResponse($url, $response);
        }
        $prefix = match ($mid) {
            CollectIngestService::MID_ART     => 'art',
            CollectIngestService::MID_MANGA   => 'manga',
            CollectIngestService::MID_ACTOR   => 'actor',
            CollectIngestService::MID_ROLE    => 'role',
            CollectIngestService::MID_WEBSITE => 'website',
            default                           => 'vod',
        };
        $str = static fn (array $item, string $key): string => is_scalar($item[$key] ?? null) ? (string) $item[$key] : '';

        $items = [];
        foreach ($decoded['list'] as $item) {
            if (!is_array($item)) {
                throw new CollectParseException((string) lang('collect.list_item_not_object'));
            }
            $extra = match ($prefix) {
                'vod'     => $str($item, 'vod_play_from'),
                'art'     => $str($item, 'art_from'),
                'actor'   => $str($item, 'actor_sex'),
                'role'    => trim($str($item, 'role_actor') . ' / ' . $str($item, 'vod_name'), ' /'),
                'website' => $str($item, 'website_area'),
                default   => '',
            };
            $items[] = [
                'remote_id'        => $str($item, $prefix . '_id'),
                'name'             => $str($item, $prefix . '_name'),
                'remote_type_id'   => $str($item, 'type_id'),
                'remote_type_name' => $str($item, 'type_name'),
                'extra'            => $extra,
                'time'             => $str($item, $prefix . '_time'),
            ];
        }

        $categories = [];
        foreach (is_array($decoded['class'] ?? null) ? $decoded['class'] : [] as $class) {
            if (is_array($class)) {
                $categories[] = ['id' => $str($class, 'type_id'), 'name' => $str($class, 'type_name')];
            }
        }

        return [
            'page'       => (int) ($decoded['page'] ?? 1),
            'pagecount'  => (int) ($decoded['pagecount'] ?? 1),
            'total'      => (int) ($decoded['total'] ?? count($items)),
            'categories' => $categories,
            'items'      => $items,
        ];
    }

    /**
     * @return array{page: int, pagecount: int, total: int, categories: list<array{id: string, name: string}>,
     *     items: list<array{remote_id: string, name: string, remote_type_id: string, remote_type_name: string, extra: string, time: string}>}
     */
    private function parseXmlBrowse(string $body): array
    {
        $xml  = $this->loadXml($body);
        $list = $xml->list ?? null;
        if ($list === null) {
            throw new CollectParseException((string) lang('collect.xml_no_list'));
        }
        $attrs = $list->attributes();

        $items = [];
        foreach ($list->video as $video) {
            $from = [];
            if (isset($video->dl->dd)) {
                foreach ($video->dl->dd as $dd) {
                    $from[] = (string) ($dd['flag'] ?? '');
                }
            }
            $items[] = [
                'remote_id'        => (string) ($video->id ?? ''),
                'name'             => (string) ($video->name ?? ''),
                'remote_type_id'   => (string) ($video->tid ?? ''),
                'remote_type_name' => (string) ($video->type ?? ''),
                'extra'            => implode(',', array_filter($from, static fn (string $f): bool => $f !== '')),
                'time'             => (string) ($video->last ?? ''),
            ];
        }

        return [
            'page'       => (int) ($attrs['page'] ?? 1),
            'pagecount'  => (int) ($attrs['pagecount'] ?? 1),
            'total'      => (int) ($attrs['recordcount'] ?? count($items)),
            'categories' => $this->parseXmlCategories($body),
            'items'      => $items,
        ];
    }

    /**
     * @param array<string, mixed>                                          $collect
     * @param array{ac: string, t?: int, h?: int, ids?: array<int, int|string>, wd?: string} $params
     */
    private function buildUrl(array $collect, array $params, int $page): string
    {
        $query = ['ac' => $params['ac']];

        if ((string) $collect['appid'] !== '') {
            $query['appid'] = (string) $collect['appid'];
        }
        if ((string) $collect['appkey'] !== '') {
            $query['appkey'] = (string) $collect['appkey'];
        }
        if (isset($params['t'])) {
            $query['t'] = (string) $params['t'];
        }
        if (isset($params['h'])) {
            $query['h'] = (string) $params['h'];
        }
        if (isset($params['ids']) && $params['ids'] !== []) {
            $query['ids'] = implode(',', $params['ids']);
        }
        if (isset($params['wd']) && $params['wd'] !== '') {
            $query['wd'] = (string) $params['wd'];
        }
        $query['pg'] = (string) $page;

        $url = (string) $collect['url'] . (str_contains((string) $collect['url'], '?') ? '&' : '?') . http_build_query($query);

        return SafeHttpClient::appendRawParams($url, (string) $collect['param']);
    }

    /**
     * @return array{page: int, pagecount: int, total: int, list: array<int, array<string, string>>}
     */
    private function parseJsonPage(string $url, SafeHttpResponse $response, int $mid): array
    {
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || !isset($decoded['list']) || !is_array($decoded['list'])) {
            throw CollectParseException::jsonResponse($url, $response);
        }

        $list = [];
        foreach ($decoded['list'] as $item) {
            if (!is_array($item)) {
                throw new CollectParseException((string) lang('collect.list_item_not_object'));
            }
            $list[] = isset(LegacyProvideFieldMap::FIELDS[$mid])
                ? $this->normalizeExtendedItem($item, $mid)
                : $this->normalizeJsonItem($item, $mid);
        }

        return [
            'page'      => (int) ($decoded['page'] ?? 1),
            'pagecount' => (int) ($decoded['pagecount'] ?? 1),
            'total'     => (int) ($decoded['total'] ?? count($list)),
            'list'      => $list,
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, string>
     */
    private function normalizeExtendedItem(array $item, int $mid): array
    {
        $prefix = match ($mid) {
            8       => 'actor',
            9       => 'role',
            11      => 'website',
            default => throw new CollectParseException((string) lang('collect.unsupported_ext_type')),
        };
        $result = [
            'remote_id'        => (string) ($item[$prefix . '_id'] ?? ''),
            'remote_type_id'   => (string) ($item['type_id'] ?? ''),
            'remote_type_name' => (string) ($item['type_name'] ?? ''),
        ];
        foreach (LegacyProvideFieldMap::FIELDS[$mid] as $legacyField => $serviceField) {
            $result[$serviceField] = (string) ($item[$legacyField] ?? '');
        }
        if ($mid === 9) {
            foreach (['vod_name', 'douban_id', 'vod_director'] as $field) {
                $result[$field] = (string) ($item[$field] ?? '');
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, string>
     */
    private function normalizeJsonItem(array $item, int $mid): array
    {
        $prefix = match ($mid) {
            CollectIngestService::MID_ART   => 'art_',
            CollectIngestService::MID_MANGA => 'manga_',
            default                         => 'vod_',
        };
        $get = static function (string $field) use ($item, $prefix): string {
            $value = $item[$prefix . $field] ?? $item['vod_' . $field] ?? '';

            return is_scalar($value) ? (string) $value : '';
        };

        return [
            'remote_id'        => $get('id'),
            'remote_type_id'   => (string) ($item['type_id'] ?? ''),
            'remote_type_name' => (string) ($item['type_name'] ?? ''),
            'name'             => $get('name'),
            'en'               => $get('en'),
            'pic'              => $get('pic'),
            'year'             => $get('year'),
            'area'             => $get('area'),
            'lang'             => $get('lang'),
            'remarks'          => $get('remarks'),
            'actor'            => $get('actor'),
            'director'         => $get('director'),
            'content'          => $get('content'),
            'play_from'        => $get('play_from'),
            'play_url'         => $get('play_url'),
            'serial'           => $get('serial'),
            'sub'              => $get('sub'),
            'class'            => $get('class'),
            'writer'           => $get('writer'),
            'version'          => $get('version'),
            'state'            => $get('state'),
            'blurb'            => $get('blurb'),
            'tv'               => $get('tv'),
            'weekday'          => $get('weekday'),
            'total'            => $get('total'),
            'isend'            => $get('isend'),
            'tag'              => $get('tag'),
            'plot_name'        => $get('plot_name'),
            'plot_detail'      => $get('plot_detail'),
            'down_from'        => $get('down_from'),
            'down_url'         => $get('down_url'),
            'douban_id'        => $get('douban_id'),
            'author'           => $get('author'),
            'from'             => $get('from'),
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    private function parseJsonCategories(string $url, SafeHttpResponse $response): array
    {
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            throw CollectParseException::jsonResponse($url, $response);
        }

        $classes = $decoded['class'] ?? [];
        if (!is_array($classes)) {
            return [];
        }

        $result = [];
        foreach ($classes as $class) {
            if (!is_array($class)) {
                continue;
            }
            $result[] = [
                'id'   => (string) ($class['type_id'] ?? ''),
                'name' => (string) ($class['type_name'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * @return array{page: int, pagecount: int, total: int, list: array<int, array<string, string>>}
     */
    private function parseXmlPage(string $body, bool $downloadMode): array
    {
        $xml = $this->loadXml($body);

        $list = $xml->list ?? null;
        if ($list === null) {
            throw new CollectParseException((string) lang('collect.xml_no_list'));
        }

        $attrs = $list->attributes();

        $items = [];
        foreach ($list->video as $video) {
            $items[] = $this->normalizeXmlItem($video, $downloadMode);
        }

        return [
            'page'      => (int) ($attrs['page'] ?? 1),
            'pagecount' => (int) ($attrs['pagecount'] ?? 1),
            'total'     => (int) ($attrs['recordcount'] ?? count($items)),
            'list'      => $items,
        ];
    }

    /**
     * v10 `vod_xml()`（`Collect.php:189-340`）的字段映射：`subname`→副标题、`state`→连载数
     * （`vod_serial`）、`isend` 在 `state` 为空时是 1、总集数恒 0。
     *
     * @return array<string, string>
     */
    private function normalizeXmlItem(SimpleXMLElement $video, bool $downloadMode): array
    {
        $from = [];
        $url  = [];
        if (isset($video->dl->dd)) {
            foreach ($video->dl->dd as $dd) {
                $from[] = (string) ($dd['flag'] ?? '');
                $url[]  = (string) $dd;
            }
        }
        $state = (string) ($video->state ?? '');

        return [
            'remote_id'        => (string) ($video->id ?? ''),
            'remote_type_id'   => (string) ($video->tid ?? ''),
            'remote_type_name' => (string) ($video->type ?? ''),
            'name'             => (string) ($video->name ?? ''),
            'en'               => (string) ($video->en ?? ''),
            'pic'              => (string) ($video->pic ?? ''),
            'year'             => (string) ($video->year ?? ''),
            'area'             => (string) ($video->area ?? ''),
            'lang'             => (string) ($video->lang ?? ''),
            'remarks'          => (string) ($video->note ?? ''),
            'actor'            => (string) ($video->actor ?? ''),
            'director'         => (string) ($video->director ?? ''),
            'content'          => (string) ($video->des ?? ''),
            'play_from'        => $downloadMode ? '' : implode(',', $from),
            'play_url'         => $downloadMode ? '' : implode('$$$', $url),
            'serial'           => $state,
            'sub'              => (string) ($video->subname ?? ''),
            'class'            => '',
            'writer'           => '',
            'version'          => '',
            'state'            => '',
            'blurb'            => '',
            'tv'               => '',
            'weekday'          => '',
            'total'            => '0',
            'isend'            => $state !== '' ? '0' : '1',
            'tag'              => '',
            'plot_name'        => '',
            'plot_detail'      => '',
            'down_from'        => $downloadMode ? implode(',', $from) : '',
            'down_url'         => $downloadMode ? implode('$$$', $url) : '',
            'douban_id'        => '',
            'author'           => '',
            'from'             => '',
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function parseXmlCategories(string $body): array
    {
        $xml = $this->loadXml($body);

        if (!isset($xml->class->ty)) {
            return [];
        }

        // v10 格式 `<ty id="1">电影</ty>`（`model/Collect.php` 读 `attributes()->id` 与文本， 修正）；兼容子节点 `<id>`/`<name>` 的写法。
        $result = [];
        foreach ($xml->class->ty as $ty) {
            $id   = (string) ($ty['id'] ?? '');
            $name = trim((string) $ty);
            if ($id === '' && isset($ty->id)) {
                $id   = (string) $ty->id;
                $name = (string) ($ty->name ?? '');
            }
            $result[] = ['id' => $id, 'name' => $name];
        }

        return $result;
    }

    private function loadXml(string $body): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            throw new CollectParseException((string) lang('collect.invalid_xml'));
        }

        return $xml;
    }
}
