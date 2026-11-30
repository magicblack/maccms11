<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\v10\PlayServerPayloadConverter;
use app\common\service\v10\V10ContentLang;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 播放服务器字典（阶段 2A「播放器／播放服务器／下载器」计划）：`play_server`
 * 表（`uk_code`）。与播放器不同，`play_server` 只有一个 `name` 列且注释即
 * 「服务器显示名」——没有独立的"后台内部名 vs 前台显示名"两套字段，`i18n`
 * 因此只翻译 `name` 这一个字段。无 JS、无解析相关字段。
 */
final class PlayServerService
{
    use ConcernsCodeDictionary;

    private const OPTIONS_SCALAR_KEYS = ['description', 'tip'];

    /** 子键到 play_server 表对应主字段列宽的映射（独立审核第一轮 P2-5）。 */
    private const OPTIONS_I18N_FIELDS = ['name' => 60, 'description' => 255, 'tip' => 255];

    /** `buildAttributes()` 顶层字段白名单（独立审核第一轮 P3-4，未知键 422）。 */
    private const ALLOWED_DATA_KEYS = ['code', 'name', 'status', 'sort', 'options'];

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
        $this->cacheKey->bumpDomain('play_server');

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

        Db::name('play_server')->where('id', (int) $row['id'])->update($attributes);
        $this->cacheKey->bumpDomain('play_server');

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
        // 独立审核第二轮 P3-3：`codes` 之外只允许 status/sort 二选一，
        // 出现其它顶层键（包括本资源没有的字段）一律 422。
        $this->assertNoUnknownKeys($data, ['codes', 'status', 'sort']);

        $present = array_intersect(['status', 'sort'], array_keys($data));
        if (count($present) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $field  = $present[array_key_first($present)];
        $fields = [$field => (int) $data[$field]];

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
        $contentLang = V10ContentLang::toContentLang(is_array($options['i18n'] ?? null) ? $options['i18n'] : [], ['show' => 'name', 'des' => 'description', 'tip' => 'tip']);
        $contentLang = $contentLang === [] ? [] : ['content_lang' => $contentLang];

        return [
            'status' => (string) (int) $row['status'],
            'from'   => (string) $row['code'],
            'show'   => (string) $row['name'],
            'des'    => (string) ($options['description'] ?? ''),
            'sort'   => $this->v10SortOf($row),
            'tip'    => (string) ($options['tip'] ?? ''),
            'id'     => (string) $row['code'],
        ] + $contentLang;
    }

    /**
     * 供 Controller 在跑 `PlayServerImportValidate` 之前调用，见
     * `PlayerService::resolveImportPayload()` 的详细说明。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function resolveImportPayload(array $data): array
    {
        if (array_key_exists('v10_base64', $data)) {
            return $this->v10SortToV11(PlayServerPayloadConverter::convert($this->decodeV10Base64($data['v10_base64'] ?? null)));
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

        $existing = Db::name('play_server')->where('code', $code)->find();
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
            'name'    => $row['name'],
            'status'  => (int) $row['status'],
            'sort'    => (int) $row['sort'],
            'options' => $this->decodeOptions($row['options']),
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

        $options = $this->normalizeOptions($data['options'] ?? null, self::OPTIONS_SCALAR_KEYS, self::OPTIONS_I18N_FIELDS);

        return [
            'code'       => $code,
            'name'       => $name,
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
            'code'    => (string) $row['code'],
            'name'    => (string) $row['name'],
            'status'  => (int) $row['status'],
            'sort'    => (int) $row['sort'],
            'options' => [
                'description' => (string) ($options['description'] ?? ''),
                'tip'         => (string) ($options['tip'] ?? ''),
                'i18n'        => $i18n === [] ? (object) [] : $i18n,
            ],
        ];
    }

    private function table(): string
    {
        return 'play_server';
    }

    private function referenceTable(): string
    {
        return 'vod_play_source';
    }

    private function referenceColumn(): string
    {
        return 'server';
    }

    /**
     * 下载线路的 `server` 也引用服务器组：只被下载线路引用时同样不允许删除，避免留下悬空 code。
     *
     * @return list<array{0: string, 1: string}>
     */
    private function extraReferences(): array
    {
        return [['vod_down_source', 'server']];
    }

    private function duplicateError(): ErrorCode
    {
        return ErrorCode::PlayServerCodeDuplicate;
    }

    private function inUseError(): ErrorCode
    {
        return ErrorCode::PlayServerInUse;
    }

    private function cacheDomain(): string
    {
        return 'play_server';
    }
}
