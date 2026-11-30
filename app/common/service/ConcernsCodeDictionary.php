<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\v10\V10DictSort;
use app\common\util\FormatCharGuard;
use think\db\exception\DuplicateException;
use think\facade\Config;
use think\facade\Db;

/**
 * 播放器／播放服务器／下载器三张字典表共用的 code 规则、排序、批量、删除引用
 * 检查、options/i18n 白名单校验（阶段 2A「播放器／播放服务器／下载器」计划）。
 *
 * 三张表结构不完全相同（只有 player 有 target/parse_url/is_parse/tip，只有
 * player/downloader 有 show_name，只有 player 的 options 允许 js），因此
 * `create()`/`update()`/`format()` 各自在具体 Service 里实现；本 trait 只收敛
 * 三者完全一致的部分。
 */
trait ConcernsCodeDictionary
{
    private const CODE_PATTERN = '/^[A-Za-z0-9_-]{1,30}$/';

    /** options 内单个字符串字段（description、i18n 子字段）的长度上限。 */
    private const OPTIONS_TEXT_MAX_LENGTH = 255;

    abstract private function table(): string;

    abstract private function referenceTable(): string;

    abstract private function referenceColumn(): string;

    abstract private function duplicateError(): ErrorCode;

    abstract private function inUseError(): ErrorCode;

    /**
     * 除 {@see referenceTable()} 外还要检查引用的 `[表, 列]`（默认没有）。
     *
     * @return list<array{0: string, 1: string}>
     */
    private function extraReferences(): array
    {
        return [];
    }

    abstract private function cacheDomain(): string;

    /**
     * 该字典写操作需要连带失效哪些缓存域，默认只失效自身（`cacheDomain()`）。
     * `PlayerService`/`DownloaderService` 覆写为额外带上 `'vod'`——2D2「前台
     * 接口与计数」计划：前台影片详情缓存 key 不单独把 player/downloader 的
     * 域版本号编进去，改为这两个域一写就顺带 bump `vod` 域（计划文档「二选一」
     * 的第二种做法），详情见 `docs/contracts/openapi.yaml` `GET /api/vods/{id}`
     * 的 description。类方法覆写 trait 同名方法是 PHP trait 组合的既定行为
     * （编译期以类自身方法优先），trait 内部 `$this->cacheDomainsToBump()`
     * 调用因此天然拿到覆写后的结果，不需要额外的传参改造。
     *
     * @return array<int, string>
     */
    private function cacheDomainsToBump(): array
    {
        return [$this->cacheDomain()];
    }

    /**
     * `code` 纯数字自动追加 `_`（与 v10 同口径）——不做格式校验，格式是否
     * 合规交给调用方按场景决定用哪个变体（`normalizeCode()` 422 还是
     * `normalizePathCode()` 404），批量场景（`normalizeCodes()`）甚至完全不
     * 校验格式（独立审核第二轮 6）。
     */
    private function normalizeCodeLenient(string $raw): string
    {
        $code = trim($raw);
        if ($code !== '' && ctype_digit($code)) {
            $code .= '_';
        }

        return $code;
    }

    /**
     * 请求体驱动的 code（`create()`/`import()` 的目标 code、`update()` 请求体
     * 里携带的 `code`）：格式不合规是这次提交本身的问题，422。之后必须匹配
     * `^[A-Za-z0-9_-]{1,30}$`（会进 URL 路径 `/player/{code}.js`）。
     */
    private function normalizeCode(string $raw): string
    {
        $code = $this->normalizeCodeLenient($raw);

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $code;
    }

    /**
     * URL 路径参数驱动的 code（`show()`/`update()`/`export()` 的路径 code）：
     * 独立审核第二轮 6——格式不合规（超长、含 `.` 等）跟"确实没有这一行"是
     * 同一件事，统一按 404 处理，不再是 422。
     */
    private function normalizePathCode(string $raw): string
    {
        $code = $this->normalizeCodeLenient($raw);

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $code;
    }

    /**
     * `update()` 请求体里携带的 `code` 是否与路径 code 表示同一个资源。独立
     * 审核第二轮 5：两边都要按创建时同一规则规范化（纯数字补 `_`）、且不区分
     * 大小写比较——`code` 列排序规则本身不区分大小写，`PUT /players/123
     * {"code":"123"}`（未规范化的原始数字）、`PUT /players/DPLAYER
     * {"code":"dplayer"}`（大小写变体）都表示"没有真的要改 code"，应该放行；
     * 只有规范化、大小写不敏感比较之后确实不同的 code 才是真的想改，422。
     * `$path` 必须已经是 `normalizePathCode()`/`normalizeCode()` 的结果（格式
     * 保证合规）；请求体侧的 `$data['code']` 走严格版 `normalizeCode()`——提交
     * 一个格式不合规的 code 本身就该 422，不该因为"反正对不上"而被路径侧的
     * 404 语义带偏。
     *
     * @param array<string, mixed> $data
     */
    private function assertCodeUnchanged(string $path, array $data): void
    {
        if (!array_key_exists('code', $data)) {
            return;
        }

        $submitted = $this->normalizeCode((string) $data['code']);
        if (mb_strtolower($submitted) !== mb_strtolower($path)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function assertCodeAvailable(string $code, ?string $excludeCode): void
    {
        $query = Db::name($this->table())->where('code', $code);
        if ($excludeCode !== null) {
            $query->where('code', '<>', $excludeCode);
        }

        if ($query->find() !== null) {
            throw new ApiException($this->duplicateError());
        }
    }

    /**
     * 独立审核第一轮 P2-1：`assertCodeAvailable()` 是先查后插，两个请求都查到
     * "不存在"再各自 insert 时，`uk_code` 唯一索引兜底捕获 1062（think-orm 转
     * 成 `DuplicateException`），映射成业务码，而不是让异常冒泡成未捕获的 500
     * （同 `TagService::create()`/`KlassService::create()` 的既定处理方式）。
     *
     * @param array<string, mixed> $attributes
     */
    private function insertRow(array $attributes): void
    {
        try {
            Db::name($this->table())->insert($attributes);
        } catch (DuplicateException) {
            throw new ApiException($this->duplicateError());
        }
    }

    /**
     * 批量删除/批量修改的 `codes`：逐项套用与 `create()` 同一条 code 规范化
     * 规则（纯数字追加 `_`），否则数字 code 建完之后没法用原始数字形式在这两个
     * 端点里再次被引用到（独立审核第一轮 P3-2）；去重按数据库排序规则的大小
     * 写不敏感比较（`mb_strtolower`），不然 `["a","A"]` 这类输入会被当成两个
     * 不同的 code，跟数据库里实际只有一行的事实对不上，导致
     * `deleteByCodes()`/`batchUpdateFields()` 的"是否全部存在"判断出错（同一
     * 轮 P3-2）。
     *
     * 独立审核第二轮 6：这里故意用 `normalizeCodeLenient()`（不校验
     * `^[A-Za-z0-9_-]{1,30}$`），格式不合规的元素规范化后原样留在结果里，不
     * 抛异常——反正数据库里真实存在的 code 一定合规（`create()`/`import()` 强制
     * 校验过），格式不合规的元素在后面的 `whereIn('code', ...)` 查询里天然
     * 查不到任何行，与"这个 code 不存在"是同一个效果：`batchUpdateFields()`
     * 会像对待任何其它不存在的 code 一样悄悄跳过它（宽容语义，不整批 422）；
     * `deleteByCodes()` 会因为"要删的行数对不上 codes 数量"而整批 404
     * （跟"其中一个 code 确实不存在"是同一处理，不需要为格式问题单独分支）。
     *
     * @return array<int, string>
     */
    private function normalizeCodes(mixed $codes): array
    {
        if (!is_array($codes) || !array_is_list($codes) || $codes === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        $seen   = [];
        foreach ($codes as $code) {
            if (!is_string($code) || $code === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $normalized = $this->normalizeCodeLenient($code);
            $key        = mb_strtolower($normalized);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[]   = $normalized;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function findRowOrFail(string $code): array
    {
        $row = Db::name($this->table())->where('code', $code)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    private function listRows(int $page, int $perPage): array
    {
        $query = Db::name($this->table())->order('sort', 'asc')->order('id', 'asc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        /** @var array<int, array<string, mixed>> $items */
        $items = array_map($this->format(...), $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 逐条排序一次提交：不存在或格式不合规的
     * `code` 忽略（同 v10 `isset` 判断、同 {@see self::batchUpdateFields()} 的宽容语义），返回实际更新的行数。
     * 同一 `code` 出现多次以最后一次为准。
     *
     * @param mixed $items `[{code, sort}]`，1-1000 条
     */
    public function updateSorts(mixed $items): int
    {
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 1000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sorts = [];
        foreach ($items as $item) {
            $sort = is_array($item) ? ($item['sort'] ?? null) : null;
            $sort = is_string($sort) && ctype_digit($sort) ? (int) $sort : $sort;
            if (!is_array($item) || array_diff(array_keys($item), ['code', 'sort']) !== []
                                 || !is_string($item['code'] ?? null) || $item['code'] === ''
                                 || !is_int($sort) || $sort < 0 || $sort > 65535) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $sorts[mb_strtolower($this->normalizeCodeLenient($item['code']))] = $sort;
        }

        $updated = 0;
        $now     = date('Y-m-d H:i:s');
        Db::transaction(function () use ($sorts, $now, &$updated): void {
            $rows = Db::name($this->table())->whereIn('code', array_map('strval', array_keys($sorts)))->field('id, code')->lock(true)->select()->toArray();
            foreach ($rows as $row) {
                $sort = $sorts[mb_strtolower((string) $row['code'])] ?? null;
                if ($sort === null) {
                    continue;
                }
                Db::name($this->table())->where('id', (int) $row['id'])->update(['sort' => $sort, 'updated_at' => $now]);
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
     * 批量删除、跳过不能删的：不存在的记 `not_found`，仍被影片线路引用的记
     * `in_use`，其余删除。与 {@see self::deleteByCodes()}（整批拒绝）是两个端点，后者契约不变。
     *
     * @return array{deleted: array<int, string>, skipped: array<int, array{code: string, reason: string}>}
     */
    public function deleteSkipping(mixed $codes): array
    {
        $codes = $this->normalizeCodes($codes);

        $result = Db::transaction(function () use ($codes): array {
            $rows = Db::name($this->table())->whereIn('code', $codes)->lock(true)->column('code');
            /** @var array<string, string> $found 小写 => 库内原样 */
            $found = [];
            foreach ($rows as $code) {
                $found[mb_strtolower((string) $code)] = (string) $code;
            }

            $deleted = [];
            $skipped = [];
            foreach ($codes as $code) {
                $stored = $found[mb_strtolower($code)] ?? null;
                if ($stored === null) {
                    $skipped[] = ['code' => $code, 'reason' => 'not_found'];

                    continue;
                }
                foreach ([[$this->referenceTable(), $this->referenceColumn()], ...$this->extraReferences()] as [$refTable, $refColumn]) {
                    if (Db::name($refTable)->where($refColumn, $stored)->count() > 0) {
                        $skipped[] = ['code' => $stored, 'reason' => 'in_use'];

                        continue 2;
                    }
                }
                $deleted[] = $stored;
            }

            if ($deleted !== []) {
                Db::name($this->table())->whereIn('code', $deleted)->delete();
            }

            return ['deleted' => $deleted, 'skipped' => $skipped];
        });

        if ($result['deleted'] !== []) {
            foreach ($this->cacheDomainsToBump() as $domain) {
                $this->cacheKey->bumpDomain($domain);
            }
        }

        return $result;
    }

    /**
     * v10 base64 导入的 `sort` 由 v10 降序换成 v11 升序。不是 0-65535
     * 的整数（含数字字符串）的原样留给 Validate 判 422——与换算前同一条入参边界，不因为换算把越界值夹成合法值。
     *
     * @param array<string, mixed> $payload `*PayloadConverter::convert()` 的结果
     *
     * @return array<string, mixed>
     */
    private function v10SortToV11(array $payload): array
    {
        $sort = $payload['sort'] ?? null;
        if ((is_int($sort) || (is_string($sort) && preg_match('/^\d{1,5}$/D', $sort) === 1)) && (int) $sort <= 65535 && (int) $sort >= 0) {
            $payload['sort'] = V10DictSort::toV11((int) $sort, V10DictSort::base($this->table()));
        }

        return $payload;
    }

    /**
     * v10 后台导出格式（`Vodplayer.php:146-164`）：`base64_encode(json_encode($条目))`，文件名 `mac_<from>.txt`。
     *
     * @param array<string, mixed> $entry v10 条目形状
     *
     * @return array{content: string, filename: string}
     */
    private function encodeV10Export(array $entry): array
    {
        return [
            'content'  => base64_encode((string) json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'filename' => 'mac_' . $entry['from'] . '.txt',
        ];
    }

    /**
     * v10 条目的 `sort`（字符串，降序方向）。
     *
     * @param array<string, mixed> $row
     */
    private function v10SortOf(array $row): string
    {
        return (string) V10DictSort::toV10((int) $row['sort'], V10DictSort::base($this->table()));
    }

    /**
     * `codes` 中任意一个仍被引用即整批拒绝（与标签字典 `tag_in_use` 同一设计
     * 语言：不做"能删的先删、跳过不能删的"）。
     *
     * @param array<int, mixed> $codes
     */
    private function deleteByCodes(array $codes): void
    {
        $codes = $this->normalizeCodes($codes);

        Db::transaction(function () use ($codes): void {
            $rows = Db::name($this->table())->whereIn('code', $codes)->lock(true)->select()->toArray();

            if (count($rows) !== count($codes)) {
                throw new ApiException(ErrorCode::NotFound);
            }

            foreach ([[$this->referenceTable(), $this->referenceColumn()], ...$this->extraReferences()] as [$refTable, $refColumn]) {
                if (Db::name($refTable)->whereIn($refColumn, $codes)->count() > 0) {
                    throw new ApiException($this->inUseError());
                }
            }

            Db::name($this->table())->whereIn('code', $codes)->delete();
        });

        foreach ($this->cacheDomainsToBump() as $domain) {
            $this->cacheKey->bumpDomain($domain);
        }
    }

    /**
     * 批量修改：只作用于传入的 `codes`，其余不变；`codes` 含不存在的项时只改
     * 存在的项，返回实际改动条数（计划做法明文：不是"整批拒绝"，与
     * `deleteByCodes()`/标签字典删除的"任意一个不存在就整批拒绝"是两种不同
     * 的既定语义，不要混用）。v10 服务器版 `field()` 忽略 ids 改全部是已知
     * bug，v11 不带走（只改传入 codes 里真实存在的那些）。
     *
     * @param array<int, mixed>    $codes
     * @param array<string, mixed> $fields
     */
    private function batchUpdateFields(array $codes, array $fields): int
    {
        $codes = $this->normalizeCodes($codes);

        $existing = Db::name($this->table())->whereIn('code', $codes)->column('code');
        if ($existing === []) {
            return 0;
        }

        $fields['updated_at'] = date('Y-m-d H:i:s');
        Db::name($this->table())->whereIn('code', $existing)->update($fields);

        foreach ($this->cacheDomainsToBump() as $domain) {
            $this->cacheKey->bumpDomain($domain);
        }

        return count($existing);
    }

    /**
     * options 白名单校验（未知键 422）：`$scalarKeys` 是除 `i18n` 外允许的
     * 顶层键（如 `description`、`js`），`$i18nFields` 是 `i18n[lang]` 内允许的
     * 子键到其长度上限的映射（如 `['show_name' => 60, 'tip' => 255]`）——独立
     * 审核第一轮 P2-5：子键限长按对应主字段的列宽走，不能不分字段一律套用
     * `OPTIONS_TEXT_MAX_LENGTH`（255），否则 `show_name`/`name` 这类列宽只有
     * 60 的字段，i18n 译文能塞进比默认语言版本长得多的文本。
     *
     * @param array<int, string> $scalarKeys
     * @param array<string, int> $i18nFields
     *
     * @return array<string, mixed>
     */
    private function normalizeOptions(mixed $raw, array $scalarKeys, array $i18nFields): array
    {
        if ($raw === null) {
            return [];
        }

        // `array_is_list([])` 为真——空 JSON 对象 `{}` 解码后也是 `[]`，不能
        // 当成「列表形状不合法」拒绝，否则「不提交 options」之外的所有
        // 「曾经有 options 但现在清空/合并出空结果」路径都会误 422。
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowedKeys = [...$scalarKeys, 'i18n'];
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $result = [];

        if (in_array('description', $scalarKeys, true) && array_key_exists('description', $raw)) {
            $result['description'] = $this->assertText($raw['description'], self::OPTIONS_TEXT_MAX_LENGTH);
        }

        if (in_array('js', $scalarKeys, true) && array_key_exists('js', $raw)) {
            $result['js'] = $this->assertJs($raw['js']);
        }

        // ：服务器组、下载器的 `tip`，下载器的 `target`/`is_parse`/`parse_url`（与播放器同名列同义）。
        if (in_array('tip', $scalarKeys, true) && array_key_exists('tip', $raw)) {
            $result['tip'] = $this->assertText(is_string($raw['tip']) ? trim($raw['tip']) : $raw['tip'], self::OPTIONS_TEXT_MAX_LENGTH);
        }

        foreach (['target', 'is_parse'] as $flagKey) {
            if (in_array($flagKey, $scalarKeys, true) && array_key_exists($flagKey, $raw)) {
                $result[$flagKey] = $this->assertFlag($raw[$flagKey]);
            }
        }

        if (in_array('parse_url', $scalarKeys, true) && array_key_exists('parse_url', $raw)) {
            if (!is_string($raw['parse_url']) || mb_strlen($raw['parse_url']) > self::OPTIONS_TEXT_MAX_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $this->assertParseUrl($raw['parse_url']);
            $result['parse_url'] = $raw['parse_url'];
        }

        if (array_key_exists('i18n', $raw)) {
            $result['i18n'] = $this->normalizeI18n($raw['i18n'], $i18nFields);
        }

        return $result;
    }

    /**
     * 只存非默认语言译文（v10 `mac_content_lang_default()` 同款语义：默认语言
     * 以条目自身字段为准），当前默认语言的键静默丢弃，不报错——站点默认语言
     * 会随时间变化，同一个 i18n 对象里出现"曾经不是默认、现在是默认"的语言键
     * 是正常场景。`lang` 必须在 `config/lang.php` 九语言内，否则 422。
     *
     * @param array<string, int> $fields 子键到其长度上限的映射
     *
     * @return array<string, array<string, string>>
     */
    private function normalizeI18n(mixed $raw, array $fields): array
    {
        // 同 normalizeOptions()：空 JSON 对象 `{}` 解码后是 `[]`，
        // `array_is_list([])` 为真，不能当非法列表拒绝。
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var array<int, string> $allowLangs */
        $allowLangs = (array) Config::get('lang.allow_lang_list', []);
        $default    = (string) $this->configService->get('lang')['default'];

        $result = [];
        foreach ($raw as $lang => $entry) {
            if (!is_string($lang) || !in_array($lang, $allowLangs, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            foreach (array_keys($entry) as $key) {
                if (!is_string($key) || !array_key_exists($key, $fields)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            if ($lang === $default) {
                continue;
            }

            $clean = [];
            foreach ($fields as $field => $maxLength) {
                if (array_key_exists($field, $entry)) {
                    $clean[$field] = $this->assertText($entry[$field], $maxLength);
                }
            }

            if ($clean !== []) {
                $result[$lang] = $clean;
            }
        }

        return $result;
    }

    /**
     * 0/1 开关（JSON 数字或 v10 导出的字符串 `"0"`/`"1"`），返回 int。
     */
    private function assertFlag(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !in_array((string) $value, ['0', '1'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $value;
    }

    /**
     * 空串｜`https?://` 绝对 URL；拒绝 `//evil`、`/\evil`、结尾换行绕过
     * （与 `ConfigService::URL_OR_EMPTY`/`TypeValidate::URL_OR_EMPTY` 同一条规则）。
     * 播放器 `parse_url` 列与下载器 `options.parse_url`共用。
     */
    private function assertParseUrl(string $value): void
    {
        if (preg_match('/^($|https?:\/\/\S+$)/D', $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 单行文本字段统一断言：长度（`mb_strlen`，字符数不是字节数——跟只对 JS
     * 源码用字节数的 `assertJs()` 是两种不同的度量单位）与 `FormatCharGuard`
     * （控制字符/双向覆盖等格式字符）。`$maxLength` 按调用方传入的具体字段
     * 列宽（独立审核第一轮 P2-5：不能所有字段共用一个常量）——顶层字段
     * （`name`/`show_name`/`tip`）与 options.i18n 子字段都走这一个方法。
     */
    private function assertText(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 顶层字段白名单（未知键 422，独立审核第一轮 P3-4）：`id`/`created_at`
     * 这类只读字段、或本资源没有的字段（如给 play_server 传 `tip`）一律拒绝。
     * 导出→导入往返不受影响——`format()` 的输出本来就只含合法键。
     *
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * 播放器 JS 源码：256KB 上限（字节数，不是字符数——JS 是二进制文本资产，
     * 不适用 `FormatCharGuard` 那套面向单行展示文本的控制字符规则）。
     */
    private function assertJs(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (strlen($value) > 262144) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function encodeOptions(array $options): ?string
    {
        if ($options === []) {
            return null;
        }

        $encoded = json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeOptions(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        $decoded = (array) json_decode((string) $raw, true);

        return $decoded;
    }
}
