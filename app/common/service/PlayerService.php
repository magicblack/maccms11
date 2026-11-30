<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\v10\PlayerPayloadConverter;
use app\common\service\v10\V10ContentLang;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 播放器字典（阶段 2A「播放器／播放服务器／下载器」计划）：`player` 表
 * （`uk_code`），JS 源码存 `options.js`，由 web 应用 `GET /player/{code}.js`
 * 按 code 输出（带缓存头），不落任何本地文件（v10 把它写到本地磁盘的 `static`
 * 播放器目录是本地磁盘状态，v11 不带走）。
 */
final class PlayerService
{
    use ConcernsCodeDictionary;

    private const OPTIONS_SCALAR_KEYS = ['description', 'js'];

    /** 子键到 player 表对应主字段列宽的映射（独立审核第一轮 P2-5）。 */
    private const OPTIONS_I18N_FIELDS = ['show_name' => 60, 'tip' => 255, 'description' => 255];

    /** `buildAttributes()` 顶层字段白名单（独立审核第一轮 P3-4，未知键 422）。 */
    private const ALLOWED_DATA_KEYS = [
        'code', 'name', 'show_name', 'status', 'sort', 'target',
        'parse_url', 'is_parse', 'tip', 'options',
    ];

    /** web 应用 JS 输出的缓存 TTL（秒），真正的失效靠 `bumpDomain('player')`。 */
    private const JS_CACHE_TTL = 300;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        return $this->listRows($page, $perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $code): array
    {
        $code = $this->normalizePathCode($code);

        return $this->format($this->findRowOrFail($code));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $code = $this->normalizeCode((string) ($data['code'] ?? ''));
        $this->assertCodeAvailable($code, null);

        $attributes               = $this->buildAttributes($data, $code);
        $attributes['created_at'] = date('Y-m-d H:i:s');

        $this->insertRow($attributes);
        foreach ($this->cacheDomainsToBump() as $domain) {
            $this->cacheKey->bumpDomain($domain);
        }

        return $this->format($this->findRowOrFail($code));
    }

    /**
     * `code` 是主键语义，不可修改：请求体携带的 `code` 与路径不一致时 422。
     * 只作用于请求体里出现的键，未出现的键保持库里原值不变（`options` 整体
     * 替换：提交了 `options` 就以提交内容为准，不逐键合并）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(string $code, array $data): array
    {
        $code = $this->normalizePathCode($code);
        $row  = $this->findRowOrFail($code);
        $this->assertCodeUnchanged($code, $data);

        $merged     = $this->mergedData($row, $data);
        $attributes = $this->buildAttributes($merged, $code);
        // 独立审核第一轮 P2-2：`code` 是主键语义，绝不通过 UPDATE 改写——
        // `code` 列的排序规则不区分大小写，`PUT /admin/players/DPLAYER` 这类
        // 请求会命中大小写不同的既有行，若把路径里的原始大小写写回 `code`
        // 列，会把库里正确的大小写悄悄改掉。`buildAttributes()` 仍然把 `code`
        // 放进返回值里（create() 需要），这里在写库前单独去掉。
        unset($attributes['code']);

        Db::name('player')->where('id', (int) $row['id'])->update($attributes);
        foreach ($this->cacheDomainsToBump() as $domain) {
            $this->cacheKey->bumpDomain($domain);
        }

        return $this->format($this->findRowOrFail($code));
    }

    /**
     * @param array<int, mixed> $codes
     */
    public function delete(array $codes): void
    {
        $this->deleteByCodes($codes);
    }

    /**
     * 批量修改（三选一：status／sort／parse_url），只作用于传入的 `codes`。
     *
     * @param array<int, mixed>    $codes
     * @param array<string, mixed> $data
     */
    public function batch(array $codes, array $data): int
    {
        $fields = $this->batchFields($data);

        return $this->batchUpdateFields($codes, $fields);
    }

    /**
     * @return array<string, mixed>
     */
    public function export(string $code): array
    {
        $code = $this->normalizePathCode($code);

        return $this->format($this->findRowOrFail($code));
    }

    /**
     * 导出 v10 后台格式：v10 条目形状（全字符串值，`code` 是播放器 JS 源码），`sort` 换回 v10 降序方向
     * （{@see \app\common\service\v10\V10DictSort}），有译文时附 `content_lang`（v10 语言码）。
     *
     * @return array{content: string, filename: string}
     */
    public function exportV10(string $code): array
    {
        $row     = $this->findRowOrFail($this->normalizePathCode($code));
        $options = $this->decodeOptions($row['options']);

        return $this->encodeV10Export($this->v10Entry($row, $options));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function v10Entry(array $row, array $options): array
    {
        $contentLang = V10ContentLang::toContentLang(is_array($options['i18n'] ?? null) ? $options['i18n'] : [], ['show' => 'show_name', 'des' => 'description', 'tip' => 'tip']);
        $contentLang = $contentLang === [] ? [] : ['content_lang' => $contentLang];

        return [
            'status' => (string) (int) $row['status'],
            'from'   => (string) $row['code'],
            'show'   => (string) $row['show_name'],
            'des'    => (string) ($options['description'] ?? ''),
            'target' => (int) $row['target'] === 1 ? '_blank' : '_self',
            'ps'     => (string) (int) $row['is_parse'],
            'parse'  => (string) $row['parse_url'],
            'sort'   => $this->v10SortOf($row),
            'tip'    => (string) $row['tip'],
            'id'     => (string) $row['code'],
            'code'   => (string) ($options['js'] ?? ''),
        ] + $contentLang;
    }

    /**
     * 供 Controller 在跑 `PlayerImportValidate` 之前调用：把
     * `{"v10_base64": "..."}` 换算成与 CRUD 同形状的 JSON（`code` 必填），
     * 原样 JSON（没有 `v10_base64` 键）直接透传。独立审核第一轮 P1-1：
     * `import()` 本身以前完全不经过任何 Validate，非法输入（错误类型、超长、
     * 超范围）会直接冲到 Service 的强转/DB 层，要么被 `(int)`/`(string)`
     * 悄悄改写成错误但"合法"的值，要么在 DB 层触发未捕获异常（500）——现在
     * 统一在这里把 v10 换算好，交给 Controller 用与 `store()`/`update()` 同一套
     * `*WriteValidate`（外加 code 必填）过一遍，换算函数本身不再做任何强转，
     * 原始形状不对的值会在 Validate 层正常判定成 422。
     *
     * 阶段 2E1 计划「做法」第 3 条：换算逻辑本身已抽到
     * `app\common\service\v10\PlayerPayloadConverter`（纯函数），HTTP 导入与
     * 迁移 CLI（`migration\step\PlayerStep`）走同一段代码。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function resolveImportPayload(array $data): array
    {
        if (array_key_exists('v10_base64', $data)) {
            return $this->v10SortToV11(PlayerPayloadConverter::convert($this->decodeV10Base64($data['v10_base64'] ?? null)));
        }

        return $data;
    }

    /**
     * 目标 `code` 已存在时覆盖更新（保留原 id），不存在则新建——对应 v10
     * `$list[$param['from']] = $param` 的无条件覆盖语义。调用方（Controller）
     * 必须已经用 `resolveImportPayload()` 换算过 v10 输入、并跑过
     * `PlayerImportValidate`。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function import(array $data): array
    {
        // 独立审核第一轮 P2-3：`code` 规范化（纯数字追加 `_`）后必须写回
        // `$data['code']`，否则第二次导入同一个纯数字 `from` 时，这里算出的
        // `$code`（已带 `_`）与 `$data['code']`（原始未加 `_`）不一致，
        // `update()` 里的 `assertCodeUnchanged()` 会把这当成"请求体想改
        // code"直接 422，导致同一份 v10 数据没法重复导入（upsert 语义失效）。
        $code         = $this->normalizeCode((string) ($data['code'] ?? ''));
        $data['code'] = $code;

        $existing = Db::name('player')->where('code', $code)->find();
        if ($existing === null) {
            return $this->create($data);
        }

        return $this->update($code, $data);
    }

    /**
     * web 应用 `GET /player/{code}.js` 用：`$rawCode` 格式不合规、播放器不存在、
     * 或已停用一律返回 null（404）。命中时返回 JS 源码与内容 sha256 ETag，
     * 读走缓存（`CacheKey` 域 `player`），写路径（create/update/import/batch）
     * 已 `bumpDomain('player')`，版本号进 key，天然不读到旧内容。
     *
     * @return array{content: string, etag: string}|null
     */
    public function jsFor(string $rawCode): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,30}$/', $rawCode) !== 1) {
            return null;
        }

        $key = $this->cacheKey->make('player', '_', 'js:' . $rawCode);

        /** @var array{content: string, etag: string}|false|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $row = Db::name('player')->where('code', $rawCode)->find();
        if ($row === null || (int) $row['status'] !== 1) {
            $this->cacheKey->put($key, false, self::JS_CACHE_TTL);

            return null;
        }

        $options = $this->decodeOptions($row['options']);
        $content = (string) ($options['js'] ?? '');
        $result  = ['content' => $content, 'etag' => '"' . hash('sha256', $content) . '"'];

        $this->cacheKey->put($key, $result, self::JS_CACHE_TTL);

        return $result;
    }

    /**
     * 以现有行为基底，叠加请求体里出现的键——PUT 只需提交要修改的字段。
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function mergedData(array $row, array $data): array
    {
        $merged = [
            'name'      => $row['name'],
            'show_name' => $row['show_name'],
            'status'    => (int) $row['status'],
            'sort'      => (int) $row['sort'],
            'target'    => (int) $row['target'],
            'parse_url' => $row['parse_url'],
            'is_parse'  => (int) $row['is_parse'],
            'tip'       => $row['tip'],
            'options'   => $this->decodeOptions($row['options']),
        ];

        foreach ($data as $key => $value) {
            if ($key === 'code') {
                continue;
            }
            $merged[$key] = $value;
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, string $code): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_DATA_KEYS);

        // 只有真正提交了非空 name 才过 FormatCharGuard；缺省落到 $code 本身
        // 已经过 CODE_PATTERN 校验（纯 ASCII，不可能含格式字符），不需要再查一遍。
        $name = trim((string) ($data['name'] ?? ''));
        $name = $name === '' ? $code : $this->assertText($name, 60);

        // 独立审核第二轮 P3-7：trim 口径统一——长度与 FormatCharGuard 校验按 trim 后计算。
        $showName = $this->assertText(trim((string) ($data['show_name'] ?? '')), 60);
        $tip      = $this->assertText(trim((string) ($data['tip'] ?? '')), 255);

        $parseUrl = (string) ($data['parse_url'] ?? '');
        $this->assertParseUrl($parseUrl);

        $options = $this->normalizeOptions($data['options'] ?? null, self::OPTIONS_SCALAR_KEYS, self::OPTIONS_I18N_FIELDS);

        return [
            'code'       => $code,
            'name'       => $name,
            'show_name'  => $showName,
            'status'     => (int) ($data['status'] ?? 1),
            'sort'       => (int) ($data['sort'] ?? 0),
            'target'     => (int) ($data['target'] ?? 0),
            'parse_url'  => $parseUrl,
            'is_parse'   => (int) ($data['is_parse'] ?? 0),
            'tip'        => $tip,
            'options'    => $this->encodeOptions($options),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function batchFields(array $data): array
    {
        // 独立审核第二轮 P3-3：`codes` 之外只允许 status/sort/parse_url/is_parse 恰好其一（`is_parse`
        // 是  补的 v10 批量「解析状态」），出现其它顶层键（包括本资源没有的字段）一律 422。
        $this->assertNoUnknownKeys($data, ['codes', 'status', 'sort', 'parse_url', 'is_parse']);

        $present = array_intersect(['status', 'sort', 'parse_url', 'is_parse'], array_keys($data));
        if (count($present) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $field = $present[array_key_first($present)];

        return match ($field) {
            'status'    => ['status' => (int) $data['status']],
            'sort'      => ['sort' => (int) $data['sort']],
            'is_parse'  => ['is_parse' => $this->assertFlag($data['is_parse'])],
            'parse_url' => (function () use ($data): array {
                $value = (string) $data['parse_url'];
                $this->assertParseUrl($value);

                return ['parse_url' => $value];
            })(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeV10Base64(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $payload = json_decode($decoded, true);
        if (!is_array($payload) || array_is_list($payload)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $options = $this->decodeOptions($row['options']);
        $i18n    = $options['i18n'] ?? [];

        return [
            'code'      => (string) $row['code'],
            'name'      => (string) $row['name'],
            'show_name' => (string) $row['show_name'],
            'status'    => (int) $row['status'],
            'sort'      => (int) $row['sort'],
            'target'    => (int) $row['target'],
            'parse_url' => (string) $row['parse_url'],
            'is_parse'  => (int) $row['is_parse'],
            'tip'       => (string) $row['tip'],
            'options'   => [
                'description' => (string) ($options['description'] ?? ''),
                'js'          => (string) ($options['js'] ?? ''),
                'i18n'        => $i18n === [] ? (object) [] : $i18n,
            ],
        ];
    }

    private function table(): string
    {
        return 'player';
    }

    private function referenceTable(): string
    {
        return 'vod_play_source';
    }

    private function referenceColumn(): string
    {
        return 'flag';
    }

    private function duplicateError(): ErrorCode
    {
        return ErrorCode::PlayerCodeDuplicate;
    }

    private function inUseError(): ErrorCode
    {
        return ErrorCode::PlayerInUse;
    }

    private function cacheDomain(): string
    {
        return 'player';
    }

    /**
     * 2D2「前台接口与计数」计划：前台影片详情缓存跟着播放器启用状态/
     * `show_name`/`options.i18n` 变化，写操作顺带 bump `vod` 域（见
     * `ConcernsCodeDictionary::cacheDomainsToBump()` 的文档注释）。
     *
     * @return array<int, string>
     */
    private function cacheDomainsToBump(): array
    {
        return [$this->cacheDomain(), 'vod'];
    }
}
