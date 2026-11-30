<?php

declare(strict_types=1);

namespace app\common\service\content;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\FormatCharGuard;
use app\common\util\HtmlSanitizer;
use think\facade\Config;
use think\facade\Db;

/**
 * 内容译文表（`vod_i18n`/`art_i18n`/`manga_i18n`/`actor_i18n`/`role_i18n` 等）
 * 的通用读写：可译字段集合按表参数化（`$fields`），默认沿用 vod/art/manga
 * 三者原有的固定五字段 `name`/`sub`/`blurb`/`remarks`/`content`，调用点不用
 * 改一行；`actor_i18n`（`name`/`alias`/`blurb`/`content`）、`role_i18n`
 * （`name`/`remarks`/`content`）等列集合不同的表显式传入各自的白名单
 * （阶段 4A「演员与角色后台」计划任务 4A-0）。
 *
 * 抽取自 `VodService::normalizeI18n()`/`formatI18n()`/`writeI18n()`（阶段 3A
 * 「文章核心」计划做法第 0 节）；vod/art/manga 的行为逐字保持不变。
 *
 * `content` 字段的存储上限按表参数化（`$contentMaxBytes`）：`vod_i18n`/
 * `art_i18n`/`manga_i18n.content` 是 `MEDIUMTEXT`（16777215 字节，默认值沿用
 * 原有硬编码），而 `actor_i18n`/`role_i18n.content` 建表时未显式声明
 * `limit`，think-migration 对 `text` 类型的默认列宽是普通 `TEXT`（65535
 * 字节，见 think-migration `MysqlAdapter::TEXT_REGULAR`）——沿用旧上限会
 * 放行超过实际列宽的内容，插入时才在数据库层报错（未捕获异常，500），
 * 不是干净的 422。
 */
final class ContentI18nRepository
{
    /** @var array<int, string> */
    private const DEFAULT_FIELDS = ['name', 'sub', 'blurb', 'remarks', 'content'];

    /**
     * 非 `content` 可译字段的列宽，供各表按需从 `$fields` 挑选。
     *
     * 阶段 4B「专题与网址导航后台」计划新增 `seo_key`/`seo_des`/`seo_title`
     * （`topic_i18n` 专用，三列建表时均为 `varchar(255)`）。`website_i18n.name`
     * 实际列宽只有 60（不是这里默认的 255）——见 `normalize()` 新增的
     * `$maxLengthOverrides` 参数，由 `WebsiteService` 按表实际列宽覆盖。
     */
    private const FIELD_MAX_LENGTHS = [
        'name'      => 255,
        'sub'       => 255,
        'blurb'     => 255,
        'remarks'   => 100,
        'alias'     => 255,
        'seo_key'   => 255,
        'seo_des'   => 255,
        'seo_title' => 255,
        // ：v10 补充字段（迁移 `20261010110001` 的新列，一律 varchar(255)）
        'tag'        => 255,
        'class'      => 255,
        'area'       => 255,
        'language'   => 255,
        'version'    => 255,
        'state'      => 255,
        'birth_area' => 255,
        'starsign'   => 255,
        'school'     => 255,
        'works'      => 255,
        // ：专题类型（`topic_i18n.type`，迁移 `20261010130001`）
        'type' => 255,
        // ：任务描述（`task_i18n.description`，迁移 `20261001000301`）
        'description' => 255,
    ];

    private const DEFAULT_CONTENT_MAX_BYTES = 16777215;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<int, string>  $fields 该表的可译字段白名单，须都在
     *                                     `FIELD_MAX_LENGTHS` 里有登记（`content`
     *                                     除外，它走 `HtmlSanitizer::purify()` +
     *                                     `$contentMaxBytes`，不在这张表里）
     * @param array<string, int>  $maxLengthOverrides 阶段 4B 新增：个别表的
     *                                     某个可译字段列宽与 `FIELD_MAX_LENGTHS`
     *                                     的通用值不同时（如 `website_i18n.name`
     *                                     是 60，不是通用的 255），按字段名覆盖。
     *
     * @return array<string, array<string, string>|null> 语言值为 `null` 表示
     *                                                   显式删除该语言译文
     *                                                   
     */
    public function normalize(mixed $raw, array $fields = self::DEFAULT_FIELDS, int $contentMaxBytes = self::DEFAULT_CONTENT_MAX_BYTES, array $maxLengthOverrides = []): array
    {
        if ($raw === []) {
            return [];
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var array<int, string> $allowLangs */
        $allowLangs = (array) Config::get('lang.allow_lang_list', []);
        $default    = (string) $this->configService->get('lang')['default'];

        $result = [];
        foreach ($raw as $lang => $entry) {
            if (!is_string($lang) || !in_array($lang, $allowLangs, true) || $lang === $default) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            // ：语言值为 `null` 是「删除该语言译文」的显式写法——
            // 未出现在 `i18n` 里的语言一律保留（v10 语义）。v10 对提交的
            // `content_lang.<lang> = null` 是直接跳过不写，这里补一个显式
            // 删除入口，不改变 v10 的写入结果。
            if ($entry === null) {
                $result[$lang] = null;

                continue;
            }
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, $fields, true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            $fieldValues = [];
            foreach ($fields as $field) {
                if ($field === 'content') {
                    $contentRaw = self::presentOrDefault($entry, 'content', '');
                    if (!is_string($contentRaw) || strlen($contentRaw) > $contentMaxBytes) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                    $fieldValues['content'] = HtmlSanitizer::purify($contentRaw);

                    continue;
                }

                $maxLength           = $maxLengthOverrides[$field] ?? self::FIELD_MAX_LENGTHS[$field];
                $fieldValues[$field] = self::guardedString(self::presentOrDefault($entry, $field, ''), $maxLength);
            }

            $result[$lang] = $fieldValues;
        }

        return $result;
    }

    /**
     * 只写/更新 `$i18n` 里出现的语言，**未出现的语言一律保留**（v10 语义，
     * 见 `application/common/model/ContentLang::saveFields()`：v10 只对本次
     * 提交的语言 upsert，没有删除分支）。请求不带 `i18n` 键时调用方传空数组，
     * 本方法一个语言都不碰。
     *
     * 语言值为 `null` 是显式删除通道：删除该语言译文行，其余
     * 语言不受影响。
     *
     * @param array<string, array<string, string>|null> $i18n
     * @param array<int, string>                         $fields 与 `normalize()` 同一份白名单
     */
    public function write(string $table, string $fkColumn, int $id, array $i18n, string $now, array $fields = self::DEFAULT_FIELDS): void
    {
        foreach ($i18n as $lang => $fieldValues) {
            if ($fieldValues === null) {
                Db::name($table)->where($fkColumn, $id)->where('lang', $lang)->delete();

                continue;
            }

            $insert = [$fkColumn => $id, 'lang' => $lang];
            foreach ($fields as $field) {
                $insert[$field] = $fieldValues[$field];
            }
            $insert['status']     = 1;
            $insert['source']     = 'manual';
            $insert['updated_at'] = $now;

            /** @var \think\db\Query $query */
            $query = Db::name($table);
            $query->duplicate([...$fields, 'status', 'source', 'updated_at'])->insert($insert);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string>                $fields 与 `normalize()` 同一份白名单
     *
     * @return array<string, array<string, string>>
     */
    public function format(array $rows, array $fields = self::DEFAULT_FIELDS): array
    {
        $result = [];
        foreach ($rows as $row) {
            $entry = [];
            foreach ($fields as $field) {
                $entry[$field] = (string) $row[$field];
            }
            $result[(string) $row['lang']] = $entry;
        }

        return $result;
    }

    /**
     * 键存在且值为 `null` 时视为非法（422），不当作"未提供"处理；键不存在时
     * 返回 `$default`。
     *
     * @param array<string, mixed> $entry
     */
    private static function presentOrDefault(array $entry, string $key, mixed $default): mixed
    {
        if (!array_key_exists($key, $entry)) {
            return $default;
        }
        if ($entry[$key] === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $entry[$key];
    }

    private static function guardedString(mixed $value, int $maxLength): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $value = trim($value);
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }
}
