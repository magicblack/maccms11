<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectSourceClient;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\PlayerService;
use migration\support\DictionaryField;
use SimpleXMLElement;

/**
 * 资源站中心「自动补建播放器」。
 *
 * 流程（照 v10）：请求资源站 `ac=detail&pg=1` -> 取出各条目的播放来源标识 -> 库里还没有的按固定模板补建一个播放器。
 * - JSON 站：每个 `list[].vod_play_from` 按 `$$$` 拆；XML 站：每个 `list/video/dt` 按 `$$$` 拆（v10 读的是 `dt` 节点，照搬）。
 *   每个标识 trim、去空、去重（哈希判重，保持首次出现顺序），最多取 200 个（`MAX_FROMS`，超出截断）。一个标识都没有 -> 422 `resource_hub_no_player_found`。
 * - 标识只允许 `[A-Za-z0-9_-]`，1..30 位，不合规的静默跳过；已存在同 code 的播放器静默跳过。
 * - 补建的播放器：启用、`show_name` = 标识 + 「播放器」、描述「自动添加」、提示「自动配置」、排序 = v10 `sort` 800 经迁移同一换算（{@see autoSort()}，v11 升序）、当前窗口、不解析、
 *   JS 为 v10 的 DPlayer iframe 模板。返回 `{players: 侦测到的全部标识, added: 实际新建数}`。
 *
 * **与 v10 的差异**：(类别 1) v10 把 JS 写进磁盘 `static/player/<from>.js`、配置写 `extra/vodplayer.php`，v11 写 `player` 表（JS 存 `options.js`，
 * 由 `GET /player/{code}.js` 输出），无本地磁盘状态；(类别 1) `player.code` 列宽 30（v10 允许 32）且不区分大小写、纯数字标识会被补 `_`（同迁移口径），
 * 31～32 位标识被当作不合规跳过，大小写不同的同名标识视为已存在；(类别 2) 地址必须已在云端目录/自定义站点/采集里（同 `check()`，
 * v10 管理员可填任意地址，只是被 SSRF 校验限制到外网）；(类别 1) 请求带上该站在 `collect` 里登记的 `appid`/`appkey`/`param`；(类别 2) 单次最多取 200 个不重复标识（v10 无上限，且用 `in_array` 去重是 O(n^2)）。
 * v10 的静默版本（`autoPlayerSilent`，只被 `quickCollect` 调用，且只解析 JSON）所依附的 quickCollect 在 v11 没有对应入口，不单独实现。
 */
final class ResourceHubPlayerService
{
    private const FROM_PATTERN = '/^[A-Za-z0-9_-]{1,30}$/';

    /** v10 补建播放器写死的 `sort`（`ResourceHub.php`），降序语义：越大越靠前。 */
    private const V10_AUTO_SORT = 800;

    /**
     * 补建播放器的 v11 `sort`：`DictionaryField::ascendingSort($max, 800)`（迁移同一换算，v11 升序）。
     * v10 出厂与常规配置 sort 均 ≤ 800，换算基数取 800，结果为 0：与 v10 一样排在最前（写死 800 在 v11 升序下会排到最后）。
     */
    private static function autoSort(): int
    {
        return DictionaryField::ascendingSort(self::V10_AUTO_SORT, self::V10_AUTO_SORT);
    }

    /**
     * 单次最多取的不重复标识数（超出截断）。v10 只读 `ac=detail&pg=1` 一页，真实站点的播放来源常见 5～30 个；
     * 响应体上限 16 MB 可塞下数百万个标识，不设上限会让一个被攻陷的资源站拖垮管理员请求。
     */
    private const MAX_FROMS = 200;

    /** v10 `generatePlayerJs()`：DPlayer iframe 模板。 */
    private const PLAYER_JS = 'MacPlayer.Html = \'<iframe border="0" src="\'+maccms.path+\'/static/player/dplayer.html" width="100%" height="100%" marginWidth="0" frameSpacing="0" marginHeight="0" frameBorder="0" scrolling="no" vspale="0" noResize></iframe>\';
MacPlayer.Show();
';

    public function __construct(
        private readonly ResourceHubService $resourceHubService,
        private readonly CollectSourceClient $sourceClient,
        private readonly PlayerService $playerService,
    ) {
    }

    /**
     * @return array{players: list<string>, added: int}
     *
     * @throws ApiException resource_hub_unknown_url / collect_source_unreachable / resource_hub_no_player_found
     */
    public function autoAdd(string $url, int $requestedType): array
    {
        $context = $this->resourceHubService->resolveKnownUrl($url, $requestedType);

        try {
            $body = $this->sourceClient->fetchDetailBody(['url' => $url] + $context);
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CollectParseException $e) {
            throw new ApiException(ErrorCode::CollectSourceUnreachable, $e->getMessage());
        }
        if ($body === '') {
            throw new ApiException(ErrorCode::CollectSourceUnreachable);
        }

        $froms = $context['type'] === CollectSourceClient::TYPE_XML ? $this->xmlFroms($body) : $this->jsonFroms($body);
        if ($froms === []) {
            throw new ApiException(ErrorCode::ResourceHubNoPlayerFound);
        }

        $added = 0;
        foreach ($froms as $from) {
            if (preg_match(self::FROM_PATTERN, $from) !== 1) {
                continue;
            }
            try {
                $this->playerService->create([
                    'code'      => $from,
                    'name'      => $from,
                    'show_name' => $from . '播放器',
                    'status'    => 1,
                    'sort'      => self::autoSort(),
                    'target'    => 0,
                    'parse_url' => '',
                    'is_parse'  => 0,
                    'tip'       => '自动配置',
                    'options'   => ['description' => '自动添加', 'js' => self::PLAYER_JS],
                ]);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::PlayerCodeDuplicate) {
                    continue;
                }
                throw $e;
            }
            $added++;
        }

        return ['players' => $froms, 'added' => $added];
    }

    /**
     * 静默版（v10 `autoPlayerSilent`，供「加入采集 / 进入资源库」流程调用，#775）：资源站不可达、无来源等一切
     * {@see ApiException} 都吞掉返回 0，不打断调用方；返回实际新建数。
     */
    public function autoAddSilently(string $url, int $requestedType): int
    {
        try {
            return (int) $this->autoAdd($url, $requestedType)['added'];
        } catch (ApiException) {
            return 0;
        }
    }

    /**
     * @return list<string>
     */
    private function jsonFroms(string $body): array
    {
        $json = json_decode($body, true);
        if (!is_array($json) || empty($json['list']) || !is_array($json['list'])) {
            return [];
        }

        $raw = [];
        foreach ($json['list'] as $item) {
            if (is_array($item) && !empty($item['vod_play_from']) && is_string($item['vod_play_from'])) {
                $raw[] = $item['vod_play_from'];
            }
        }

        return $this->collect($raw);
    }

    /**
     * @return list<string>
     */
    private function xmlFroms(string $body): array
    {
        $xml = @simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false || !isset($xml->list->video)) {
            return [];
        }

        $raw = [];
        foreach ($xml->list->video as $video) {
            $dt = (string) $video->dt;
            if (!empty($dt)) {
                $raw[] = $dt;
            }
        }

        return $this->collect($raw);
    }

    /**
     * @param list<string> $values 每项按 `$$$` 拆
     *
     * @return list<string> trim、去空、去重，保持首次出现顺序；最多 `MAX_FROMS` 个
     */
    private function collect(array $values): array
    {
        $out  = [];
        $seen = [];
        foreach ($values as $value) {
            foreach (explode('$$$', $value) as $from) {
                $from = trim($from);
                if ($from === '' || $from === '0' || isset($seen[$from])) {
                    continue;
                }
                $seen[$from] = true;
                $out[]       = $from;
                if (count($out) >= self::MAX_FROMS) {
                    break 2;
                }
            }
        }

        return $out;
    }
}
