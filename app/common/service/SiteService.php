<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\TemplateCacheInvalidationService;
use app\common\util\DomainNormalizer;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 站点属性表后台 CRUD（阶段 18W「多站（站群）能力」计划任务包 18W-1
 * 「数据模型与基础 CRUD」，设计见
 *  第 1、7 节）：`site`
 * 表，控制器只做入参的编排，字段级校验、默认值、绑定目标存在性校验、
 * 便捷域名绑定全在本类（同 `DomainService`/`LinkService` 既定分工）。
 *
 * **域名归属完全通过 `domain` 表表达，`site` 表不存任何域名字符串**——
 * 一个站点的 PC 主域/别名 = `domain` 表 `bind_type=site AND
 * bind_id=<site.id>` 的行，WAP 域名 = `bind_type=mobile AND
 * bind_id=<site.id>` 的行（设计文档第 1.4 节）。创建/更新接口对外仍接受
 * v10 形状的 `site_url`/`site_wapurl` 两个便捷字段，内部落到 `domain`
 * 表对应的一行；这两个字段为空串表示"这次不新增/不改动域名绑定"，域名
 * 的增删改查也可以完全走既有 `/admin/domains` 端点独立操作。
 *
 * **18W-1 范围**：数据模型 + 基础 CRUD。`template_dir`/
 * `mob_template_dir` 两段校验照抄 `config('template.active')` 的既定
 * 规则；`ads_dir`/`map_dir`/`html_dir` 三个字段只做存储，不接任何运行时
 * 行为（设计文档第 2 节，验收方决定这三处运行时效果留给各自的后续包）。
 * 请求 → 站点识别（`DomainResolver::resolveSite()`）、模板选择接入
 * `ThemeRenderer`、地址发布页门闸、SEO 集成均不在本批范围。
 *
 * **18W-5 追加**：`html_dir` 运行时效果已接入（验收方决定第 4 条），
 * `ads_dir` 由 #46 接上全局/站点解析、广告清单及 Twig；`map_dir` 随
 * RSS #49 生效——三者不是同一批接的，见 {@see assertHtmlDir()} 与
 * `app\common\service\SitePresentationResolver` 类文档。
 *
 * **18W-2 追加**：导入导出（`app\common\service\SiteImportExportService`）
 * 复用本类的 `validateImportAttributes()` 做字段级校验，不重复实现一套
 * 规则；域名冲突判定、批量事务、10 段文本解析/生成全在
 * `SiteImportExportService`，本类不感知文本格式。
 *
 * **18W-3「请求识别与站点模板落地」新增**：`template_dir`/
 * `mob_template_dir` 两段校验改为与 `ConfigService` 的
 * `template.active`/`mobile_active` 共用同一个
 * `TemplateListService::assertValidOrEmpty()`；本类写操作后调用
 * `SiteResolver::invalidate()` 使请求时读取的整表缓存立即失效——
 * `DomainResolver::resolve()` 的 `site_id` 解析、`SitePresentationResolver`
 * 的 PC/WAP 呈现决策、`ThemeRenderer` 的模板选择都会读这份缓存，见
 * 各自类文档。SEO 集成（`SeoMetaService`/`canonicalDomain()` 按 `site_id`
 * 取值）留给 18W-5。
 *
 * 地址发布页门闸维持 v10 行为——全局一份，与站点无关（验收方决定第 2
 * 条），`site` 表不设 `publish_*` 列。
 */
final class SiteService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_KEYS = [
        'name', 'keywords', 'description', 'template_dir', 'mob_template_dir',
        'ads_dir', 'map_dir', 'html_dir', 'status', 'sort',
        'site_url', 'site_wapurl',
    ];

    /** 落到 `site` 表列的键（`site_url`/`site_wapurl` 是便捷字段，不落本表）。 */
    private const COLUMN_KEYS = [
        'name', 'keywords', 'description', 'template_dir', 'mob_template_dir',
        'ads_dir', 'map_dir', 'html_dir', 'status', 'sort',
    ];

    private const NAME_MAX        = 100;
    private const KEYWORDS_MAX    = 200;
    private const DESCRIPTION_MAX = 300;
    /** `ads_dir`/`map_dir`/`html_dir` 只做透传存储，长度上限防止滥用。 */
    private const DIR_FIELD_MAX = 190;

    private const SORT_MAX = 65535;

    public function __construct(
        private readonly DomainResolver $domainResolver,
        private readonly TemplateListService $templateListService,
        private readonly SiteResolver $siteResolver,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('site')->order('sort', 'asc')->order('id', 'asc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(fn (array $row) => $this->format($row, false), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->findOrFail($id, true);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $this->assertKnownKeys($data);

        return Db::transaction(function () use ($data): array {
            $attributes               = $this->buildAttributes($data, null);
            $attributes['created_at'] = date('Y-m-d H:i:s');
            $attributes['updated_at'] = date('Y-m-d H:i:s');

            $id = (int) Db::name('site')->insertGetId($attributes);

            $this->bindConvenienceDomain($data, 'site_url', 'site', $id);
            $this->bindConvenienceDomain($data, 'site_wapurl', 'mobile', $id);

            $this->siteResolver->invalidate();

            return $this->findOrFail($id, false);
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $this->assertKnownKeys($data);

        $result = Db::transaction(function () use ($id, $data): array {
            $existing = Db::name('site')->where('id', $id)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }

            $attributes               = $this->buildAttributes($data, $existing);
            $attributes['updated_at'] = date('Y-m-d H:i:s');

            Db::name('site')->where('id', $id)->update($attributes);

            $this->bindConvenienceDomain($data, 'site_url', 'site', $id);
            $this->bindConvenienceDomain($data, 'site_wapurl', 'mobile', $id);

            $this->siteResolver->invalidate();

            return $this->findOrFail($id, false);
        });
        if (array_key_exists('ads_dir', $data)) {
            $this->cacheInvalidation->invalidateSite($id);
        }
        return $result;
    }

    /**
     * 删除前显式查 `domain` 表是否仍有行绑定本站点（`bind_type=site` 或
     * `mobile` 且 `bind_id=$id`），有则 422 `site_domain_bound`，需要
     * 先解绑/删除对应域名（走 `/admin/domains` 或域名侧接口）才能删除
     * 站点——防止产生悬空引用（`domain.bind_id` 不建外键，这里是唯一的
     * 保护）。
     */
    public function delete(int $id): void
    {
        $this->findOrFail($id, false);

        // ：照 v10 `Domain::del()`，删除站点同时删除绑定它的 PC/手机域名（同一事务）。先按这些域名清页面缓存，
        // 删掉之后就查不到了；域名回落默认站点后不能再命中这个站点留下的缓存页。
        $this->cacheInvalidation->invalidateSite($id);
        Db::transaction(function () use ($id): void {
            Db::name('domain')->whereIn('bind_type', ['site', 'mobile'])->where('bind_id', $id)->delete();
            Db::name('site')->where('id', $id)->delete();
        });
        $this->domainResolver->invalidate();
        $this->siteResolver->invalidate();
    }

    /**
     * @return array<string, mixed>
     */
    public function updateStatus(int $id, mixed $status): array
    {
        $this->findOrFail($id, false);

        $status = $this->assertEnumInt($status, [0, 1]);

        Db::name('site')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->siteResolver->invalidate();

        return $this->findOrFail($id, false);
    }

    /**
     * 供 `SiteImportExportService` 复用：与 `create()`/`update()` 完全
     * 相同的字段级校验规则（`name` 非空、长度上限、禁用字符、
     * `template_dir`/`mob_template_dir` 两段校验等），不落库、不做便捷
     * 域名绑定——导入批量写入不应该绕过与后台表单同一套数据完整性规则
     * （v10 `Domain::import()` 对这些字段零校验，v11 的偏离与理由见
     * `app\common\enum\ErrorCode::SiteImportLineInvalid` 类文档）。校验
     * 失败时抛出与 `create()`/`update()` 相同的 `ApiException`，调用方
     * 据此把该行归入非法行，不单独定义新的返回结构。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<string, mixed>
     */
    public function validateImportAttributes(array $data, ?array $existing): array
    {
        return $this->buildAttributes($data, $existing);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertKnownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * `$existing` 为 `null`（新建）时未提交的键落到硬编码默认值；非
     * `null`（编辑）时未提交的键沿用库里原值（同 `DomainService` 既定
     * 写法）。键存在但显式传 `null` 一律 422（`site_url`/`site_wapurl`
     * 便捷字段不落本表，在 `bindConvenienceDomain()` 里单独处理）。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, ?array $existing): array
    {
        foreach (self::COLUMN_KEYS as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $name = $this->fieldOrDefault($data, $existing, 'name', null);
        if (!is_string($name) || trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $name = $this->assertPlainString($name, self::NAME_MAX);

        $keywords    = $this->assertPlainString($this->fieldOrDefault($data, $existing, 'keywords', ''), self::KEYWORDS_MAX);
        $description = $this->assertPlainString($this->fieldOrDefault($data, $existing, 'description', ''), self::DESCRIPTION_MAX);

        $templateDir    = $this->assertTemplateDir($this->fieldOrDefault($data, $existing, 'template_dir', ''));
        $mobTemplateDir = $this->assertTemplateDir($this->fieldOrDefault($data, $existing, 'mob_template_dir', ''));

        $adsDir  = $this->assertHtmlDir($this->fieldOrDefault($data, $existing, 'ads_dir', ''));
        $mapDir  = $this->assertPlainString($this->fieldOrDefault($data, $existing, 'map_dir', ''), self::DIR_FIELD_MAX);
        $htmlDir = $this->assertHtmlDir($this->fieldOrDefault($data, $existing, 'html_dir', ''));

        $status = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'status', 1), [0, 1]);
        $sort   = $this->assertSort($this->fieldOrDefault($data, $existing, 'sort', 0));

        return [
            'name'             => $name,
            'keywords'         => $keywords,
            'description'      => $description,
            'template_dir'     => $templateDir,
            'mob_template_dir' => $mobTemplateDir,
            'ads_dir'          => $adsDir,
            'map_dir'          => $mapDir,
            'html_dir'         => $htmlDir,
            'status'           => $status,
            'sort'             => $sort,
        ];
    }

    /**
     * 单行文本字段的通用规则：必须是字符串、不超过长度上限、不含控制/
     * 格式字符（同 `ConfigService::isValidString()`/`TagService` 的既定
     * 写法，统一收在 `FormatCharGuard`）。
     */
    private function assertPlainString(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (mb_strlen($value) > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * `template_dir`/`mob_template_dir` 两段校验，与
     * `ConfigService::assertTemplateActiveValid()`（`config.template.
     * active`/`mobile_active`）共用同一个
     * `TemplateListService::assertValidOrEmpty()`（阶段 18W-3，设计文档
     * 第 5 节：四处字段规则必须一致，抽成同一个共享函数，不写四份容易
     * 漂移的重复校验）：格式必须匹配 `TemplateListService::isValidName()`
     * 的白名单，否则 `validation_failed`；格式合法但不在
     * `TemplateListService::list()` 当前清单内时 422 `template_invalid`
     * （复用既有码，不新开）。空串＝未设置，直接放行（跟随全局配置）。
     */
    private function assertTemplateDir(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->templateListService->assertValidOrEmpty($value);

        return $value;
    }

    /**
     * `html_dir`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
     * 集成、预热与推送按站点扇出」）：18W-1 时只做透传存储，用
     * `assertPlainString()` 的宽松字符集校验；18W-5 起该列真正驱动
     * `ThemeRenderer` 的模板子目录选择（`app\common\service\
     * SitePresentationResolver::decide()` 的 `html_dir` 分量），拼进
     * 文件系统路径前必须收紧成与 `template_dir`/`config.template.html_dir`
     * 同一份白名单格式校验（`TemplateListService::isValidName()`，只做
     * 格式，不做"是否已存在"这层存在性校验——子目录允许暂时不存在，见
     * `ConfigService::assertTemplateActiveValid()` 同款注释）。空串＝
     * 未设置，跟随全局 `config.template.html_dir`（同 `template_dir` 的
     * "空串跟随全局"既定语义）。
     */
    private function assertHtmlDir(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($value !== '' && !TemplateListService::isValidName($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * `site_url`/`site_wapurl` 便捷字段：非空串时归一化后插入一行
     * `domain`（`bind_type` 由调用方指定为 `site`/`mobile`，`bind_id`
     * 指向本站点），域名重复（唯一索引冲突）同 `DomainService` 既定写法
     * 返回 `domain_duplicate`；空串表示这次不新增/不改动域名绑定，未提交
     * 该键同样跳过。归一化失败（含非字符串）422。
     *
     * @param array<string, mixed> $data
     */
    private function bindConvenienceDomain(array $data, string $key, string $bindType, int $siteId): void
    {
        if (!array_key_exists($key, $data)) {
            return;
        }

        $value = $data[$key];
        if ($value === '') {
            return;
        }

        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $domain = DomainNormalizer::normalize($value);
        if ($domain === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $now = date('Y-m-d H:i:s');

        try {
            Db::name('domain')->insert([
                'domain'     => $domain,
                'bind_type'  => $bindType,
                'bind_id'    => $siteId,
                'status'     => 1,
                'sort'       => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::DomainDuplicate);
        }

        $this->domainResolver->invalidate();
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function fieldOrDefault(array $data, ?array $existing, string $key, mixed $default): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        return $existing[$key] ?? $default;
    }

    /**
     * @param array<int, int> $allowed
     */
    private function assertEnumInt(mixed $value, array $allowed): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if (!in_array($int, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    private function assertSort(mixed $value): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if ($int > self::SORT_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id, bool $withDomains): array
    {
        $row = Db::name('site')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row, $withDomains);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row, bool $withDomains): array
    {
        $result = [
            'id'               => (int) $row['id'],
            'name'             => (string) $row['name'],
            'keywords'         => (string) $row['keywords'],
            'description'      => (string) $row['description'],
            'template_dir'     => (string) $row['template_dir'],
            'mob_template_dir' => (string) $row['mob_template_dir'],
            'ads_dir'          => (string) $row['ads_dir'],
            'map_dir'          => (string) $row['map_dir'],
            'html_dir'         => (string) $row['html_dir'],
            'status'           => (int) $row['status'],
            'sort'             => (int) $row['sort'],
        ];

        if ($withDomains) {
            $id                    = (int) $row['id'];
            $result['pc_domains']  = $this->boundDomains($id, 'site');
            $result['wap_domains'] = $this->boundDomains($id, 'mobile');
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function boundDomains(int $siteId, string $bindType): array
    {
        return Db::name('domain')
            ->where('bind_type', $bindType)
            ->where('bind_id', $siteId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->column('domain');
    }
}
