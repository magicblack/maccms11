<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 自动提取标签：把标题和正文前 200 字发给官方分词云服务，取回关键词当标签。
 *
 * **云服务核实**（2026-10-06）：v10 把地址 base64 混淆成 `http://api.dplayerstatic.com`，`GET /keyword/index?name=<标题>&txt=<标题+正文前 200 字>`
 * 实测仍可用，返回 `{"code":1,"data":["流浪地球","地球"]}`。所以照 v10 实现，不改用 AI 替代。该服务是第三方，会收到标题与正文片段，
 * 所以只有两种场景才会调用：站长在保存时显式勾选 `uptag`；站长打开 `collect.tag_vod/tag_art`（v10 出厂关）。
 *
 * 两个入口：
 * - {@see applyUptag()}：影片/文章/演员/网址/漫画保存带 `uptag=true`（v10 表单的「更新标签」勾选）时，用云服务结果**覆盖** `tags`。
 * - {@see fetchForCollect()}：采集/接收入库（仅影片、文章）开关打开时生成标签：影片照 v10 `Collect.php:924` 只在条目没带标签且库里该内容
 *   也没有标签时补；文章照 `:1522-1524` 无条件重新生成、覆盖来源标签。
 *
 * **与 v10 的偏离**（类别 3，v10 明显缺陷）：云服务失败时 v10 把 `false` 当标签写进库（等于清空已有标签）；这里失败一律保持原样、只记 warning。
 * 云服务关键词按 v11 标签口径清洗：去标签、去逗号、去空去重、每个 ≤ 60 字符、最多 50 个。HTTP 经 `SafeHttpClient`（出站限制、超时、体积上限）。
 */
class AutoTagService
{
    public const ENDPOINT = 'http://api.dplayerstatic.com/keyword/index';

    private const MAX_TAGS    = 50;
    private const TAG_MAX_LEN = 60;
    private const SNIPPET_LEN = 200;
    private const MAX_BODY    = 65536;

    /** mid => [内容表, 采集配置后缀]（采集后缀只有影片、文章，v10 只在这两处自动补）。 */
    private const TABLES = [1 => 'vod', 2 => 'art', 8 => 'actor', 11 => 'website', 12 => 'manga'];

    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 云服务关键词；任何失败（网络、非 200、`code != 1`、没有可用关键词）返回 `null`。
     *
     * @return list<string>|null
     */
    public function fetch(string $name, string $content): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $snippet = mb_substr(strip_tags($content), 0, self::SNIPPET_LEN);
        $url     = self::ENDPOINT . '?name=' . rawurlencode($name) . '&txt=' . rawurlencode($name) . rawurlencode($snippet);

        try {
            $body = $this->httpClient->get($url, self::MAX_BODY)->body;
        } catch (Throwable $e) {
            Log::warning('auto_tag.request_failed ' . $e->getMessage());

            return null;
        }

        $json = json_decode($body, true);
        if (!is_array($json) || (int) ($json['code'] ?? 0) !== 1 || !is_array($json['data'] ?? null)) {
            return null;
        }

        $tags = [];
        foreach ($json['data'] as $word) {
            if (!is_scalar($word)) {
                continue;
            }
            $word = mb_substr(trim(str_replace([',', '，'], '', strip_tags((string) $word))), 0, self::TAG_MAX_LEN);
            if ($word !== '' && !in_array($word, $tags, true)) {
                $tags[] = $word;
            }
        }

        return $tags === [] ? null : array_slice($tags, 0, self::MAX_TAGS);
    }

    /**
     * 保存入口：`$data['uptag']` 为 `true`（或 `1`）时用云服务结果覆盖 `tags`，并把 `uptag` 从 `$data` 里去掉（内容服务的未知键校验不认它）。
     * 更新时请求没带 `name`/`content` 的用库里现值。云服务失败保持请求里的 `tags` 不动。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed（`uptag` 不是布尔）
     */
    public function applyUptag(int $mid, ?int $id, array $data): array
    {
        if (!array_key_exists('uptag', $data)) {
            return $data;
        }
        $flag = $data['uptag'];
        unset($data['uptag']);
        if ($flag === false || $flag === 0) {
            return $data;
        }
        if ($flag !== true && $flag !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $table = self::TABLES[$mid] ?? null;
        $row   = $table !== null && $id !== null ? Db::name($table)->where('id', $id)->find() : null;

        $name    = array_key_exists('name', $data) ? (string) $data['name'] : (string) ($row['name'] ?? '');
        $content = array_key_exists('content', $data) ? (string) $data['content'] : (string) ($row['content'] ?? '');
        if ($mid === 2 && is_array($data['pages'] ?? null)) {
            // 文章正文由分页 `pages[].content` 提交（保存时拼回 `art.content`）。
            $content = implode('', array_map(static fn ($page): string => is_array($page) ? (string) ($page['content'] ?? '') : '', $data['pages']));
        }

        $tags = $this->fetch($name, $content);
        if ($tags !== null) {
            $data['tags'] = $tags;
        } elseif ($id !== null && !array_key_exists('tags', $data)) {
            // 云服务失败：更新对未提交的 `tags` 是整体清空语义，要把现有标签带回去，才算「保持不变」。
            $data['tags'] = $this->currentTagNames($mid, $id);
        }

        return $data;
    }

    /** @return list<string> */
    private function currentTagNames(int $mid, int $id): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('content_tag');

        return array_values(array_map('strval', $query->alias('ct')->join('tag t', 'ct.tag_id = t.id')
            ->where('ct.mid', $mid)->where('ct.rid', $id)->order('ct.sort', 'asc')->column('t.name')));
    }

    /**
     * 采集入库入口。影片：v10 `config['tag'] == 1 && empty($v['vod_tag']) && empty($info['vod_tag'])`；文章：v10 `config['tag'] == 1`
     * 即生成，不看已有标签。条目自带标签的影片由调用方先挡掉。
     *
     * @param string   $type     `vod`|`art`，其它类型 v10 不补
     * @param int|null $existing 命中的已有内容 id；`null` 表示新增
     *
     * @return list<string>|null
     */
    public function fetchForCollect(string $type, string $name, string $content, ?int $existing): ?array
    {
        if (!in_array($type, ['vod', 'art'], true) || !(bool) $this->configService->get('collect')['tag_' . $type]) {
            return null;
        }
        if ($type === 'vod' && $existing !== null && Db::name('content_tag')->where('mid', 1)->where('rid', $existing)->count() > 0) {
            return null;
        }

        return $this->fetch($name, $content);
    }
}
