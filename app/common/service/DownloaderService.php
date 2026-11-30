<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\v10\DownloaderPayloadConverter;
use app\common\service\v10\V10ContentLang;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 下载器字典（阶段 2A「播放器／播放服务器／下载器」计划）：`downloader` 表
 * （`uk_code`）。字段介于播放器与播放服务器之间——有独立的 `show_name`
 * （前台显示名）与 `name`（后台内部名）；v10 下载器的 `tip`/`target`/`ps`/`parse`
 * 存在 `options.tip`/`target`/`is_parse`/`parse_url`。
 */
final class DownloaderService
{
    use ConcernsCodeDictionary;

    private const OPTIONS_SCALAR_KEYS = ['description', 'tip', 'target', 'is_parse', 'parse_url'];

    /** 子键到 downloader 表对应主字段列宽的映射（独立审核第一轮 P2-5）。 */
    private const OPTIONS_I18N_FIELDS = ['show_name' => 60, 'description' => 255, 'tip' => 255];

    /** `buildAttributes()` 顶层字段白名单（独立审核第一轮 P3-4，未知键 422）。 */
    private const ALLOWED_DATA_KEYS = ['code', 'name', 'show_name', 'status', 'sort', 'options'];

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
        // 独立审核第一轮 P2-2：`code` 列排序规则不区分大小写，绝不通过
        // UPDATE 改写，否则大小写不同的路径参数会把库里正确的大小写覆盖掉。
        unset($attributes['code']);

        Db::name('downloader')->where('id', (int) $row['id'])->update($attributes);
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
     * @param array<int, mixed>    $codes
     * @param array<string, mixed> $data
     */
    public function batch(array $codes, array $data): int
    {
        // 独立审核第二轮 P3-3：`codes` 之外只允许 status/sort/is_parse 恰好其一（`is_parse` 是  补的
        // v10 下载器列表「解析状态」，存在 `options.is_parse`），出现其它顶层键（包括本资源没有的字段）一律 422。
        $this->assertNoUnknownKeys($data, ['codes', 'status', 'sort', 'is_parse']);

        $present = array_intersect(['status', 'sort', 'is_parse'], array_keys($data));
        if (count($present) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $field = $present[array_key_first($present)];
        if ($field === 'is_parse') {
            return $this->batchIsParse($codes, $this->assertFlag($data['is_parse']));
        }

        return $this->batchUpdateFields($codes, [$field => (int) $data[$field]]);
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
     * 批量改 `options.is_parse`：逐行读改写 options（≤1000 行），同 `batchUpdateFields()` 宽容跳过不存在的 code。
     *
     * @param array<int, mixed> $codes
     */
    private function batchIsParse(array $codes, int $isParse): int
    {
        $codes   = $this->normalizeCodes($codes);
        $updated = 0;
        Db::transaction(function () use ($codes, $isParse, &$updated): void {
            $rows = Db::name('downloader')->whereIn('code', $codes)->field('id, options')->lock(true)->select()->toArray();
            foreach ($rows as $row) {
                $options             = $this->decodeOptions($row['options']);
                $options['is_parse'] = $isParse;
                Db::name('downloader')->where('id', (int) $row['id'])->update(['options' => $this->encodeOptions($options), 'updated_at' => date('Y-m-d H:i:s')]);
                ++$updated;
            }
        });

        if ($updated > 0) {
            foreach ($this->cacheDomainsToBump() as $domain) {
                $this->cacheKey->bumpDomain($domain);
            }
        }

        return $updated;
    }

    /**
     * 导出 v10 后台格式：v10 条目形状（全字符串值），`sort` 换回 v10 降序方向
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
            'target' => (int) ($options['target'] ?? 0) === 1 ? '_blank' : '_self',
            'ps'     => (string) (int) ($options['is_parse'] ?? 0),
            'parse'  => (string) ($options['parse_url'] ?? ''),
            'sort'   => $this->v10SortOf($row),
            'tip'    => (string) ($options['tip'] ?? ''),
            'id'     => (string) $row['code'],
        ] + $contentLang;
    }

    /**
     * 供 Controller 在跑 `DownloaderImportValidate` 之前调用，见
     * `PlayerService::resolveImportPayload()` 的详细说明。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function resolveImportPayload(array $data): array
    {
        if (array_key_exists('v10_base64', $data)) {
            return $this->v10SortToV11(DownloaderPayloadConverter::convert($this->decodeV10Base64($data['v10_base64'] ?? null)));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function import(array $data): array
    {
        // 独立审核第一轮 P2-3：见 `PlayerService::import()` 同一处说明。
        $code         = $this->normalizeCode((string) ($data['code'] ?? ''));
        $data['code'] = $code;

        $existing = Db::name('downloader')->where('code', $code)->find();
        if ($existing === null) {
            return $this->create($data);
        }

        return $this->update($code, $data);
    }

    /**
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

        $name = trim((string) ($data['name'] ?? ''));
        $name = $name === '' ? $code : $this->assertText($name, 60);

        // 独立审核第二轮 P3-7：trim 口径统一——长度与 FormatCharGuard 校验按 trim 后计算。
        $showName = $this->assertText(trim((string) ($data['show_name'] ?? '')), 60);

        $options = $this->normalizeOptions($data['options'] ?? null, self::OPTIONS_SCALAR_KEYS, self::OPTIONS_I18N_FIELDS);

        return [
            'code'       => $code,
            'name'       => $name,
            'show_name'  => $showName,
            'status'     => (int) ($data['status'] ?? 1),
            'sort'       => (int) ($data['sort'] ?? 0),
            'options'    => $this->encodeOptions($options),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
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
            'options'   => [
                'description' => (string) ($options['description'] ?? ''),
                'tip'         => (string) ($options['tip'] ?? ''),
                'target'      => (int) ($options['target'] ?? 0),
                'is_parse'    => (int) ($options['is_parse'] ?? 0),
                'parse_url'   => (string) ($options['parse_url'] ?? ''),
                'i18n'        => $i18n === [] ? (object) [] : $i18n,
            ],
        ];
    }

    private function table(): string
    {
        return 'downloader';
    }

    private function referenceTable(): string
    {
        return 'vod_down_source';
    }

    private function referenceColumn(): string
    {
        return 'flag';
    }

    private function duplicateError(): ErrorCode
    {
        return ErrorCode::DownloaderCodeDuplicate;
    }

    private function inUseError(): ErrorCode
    {
        return ErrorCode::DownloaderInUse;
    }

    private function cacheDomain(): string
    {
        return 'downloader';
    }

    /**
     * 2D2「前台接口与计数」计划：前台影片详情缓存跟着下载器启用状态/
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
