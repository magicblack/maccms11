<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\TemplateCacheInvalidationService;
use app\common\util\DomainNormalizer;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 站点批量导入导出（阶段 18W「多站（站群）能力」计划任务包 18W-2「站点
 * 导入导出」，设计见 
 * 第 7、12 节）。
 *
 * **10 段文本格式**（与 v10 `application/admin/controller/Domain.php`
 * `export()`/`import()` 核实一致，字段顺序不可调换）：
 *
 *     site_url$site_name$site_keywords$site_description$template_dir$
 *     html_dir$ads_dir$map_dir$mob_template_dir$site_wapurl
 *
 * 每行一条，`$` 分隔，`\n` 换行；`site_url` 是识别一行对应哪个站点的
 * 唯一依据（`site` 表本身不存域名字符串，见 `SiteService` 类文档）。
 *
 * **`mode` 参数：`replace`（默认）\| `merge`**（设计文档第 12 节第 7
 * 条）：
 *
 * - `replace`（默认，**照做 v10**）：v10 `Domain::import()` 用
 *   `mac_arr2file(extra/domain.php, $domain)` 把解析结果整体写回配置
 *   文件——文件里没有出现过的站点会从 `domain.php` 消失，这是一次
 *   真正的整表覆盖。v11 对应照做：文件里没有出现过 `site_url` 的现有
 *   `site` 行，在同一事务里连同其绑定的 `domain` 行（`bind_type=
 *   site`/`mobile` 且 `bind_id` 指向该站点）一并删除；一行是否因
 *   冲突/校验失败被跳过不影响"文件里出现过"这一判断——只要 `site_url`
 *   命中了某个现有站点，该站点就不删。
 * - `merge`（v11 新增，非 v10 行为）：只做逐行 upsert，不删除任何未
 *   出现的站点，供不想承担"整表覆盖"风险的场景使用。
 *
 * **与 v10 的关键差异（均为已知、有意的偏离，非遗漏，设计文档第 12
 * 节第 7 条已记录）**：
 *
 * 1. v10 对 `site_url` 完全零校验（原始字符串直接当数组 key，无论内容
 *    是什么都会被接受），`site_name` 等字段同样零校验。v11 做不到同等
 *    的"来者不拒"——`site_url` 最终要落进带唯一索引与格式约束的
 *    `domain` 表列，其余字段要与 `SiteService::create()`/`update()`
 *    共用同一套完整性规则——但**处置方式**上仍然向"不因单行数据问题
 *    拖累整批"对齐：`site_url` 非空但无法归一化，或其它字段未通过
 *    `SiteService::validateImportAttributes()`，一律按 `action=conflict`
 *    处理，与"域名已被其它 `bind_type` 占用"走同一条处置路径——跳过该
 *    行、不阻断整批，不会让应用接口整体失败；`replace` 模式下也不影响
 *    该行对应现有站点的"文件里出现过"判定。
 * 2. v10 `site_wapurl` 用 `mac_domain_host()` 归一化，失败时静默降级为
 *    空字符串（不算冲突、不阻断整批）——这一条 v11 原样照抄，`site_wapurl`
 *    格式非法只是"这次不新增/不改动 WAP 域名绑定"，不产生 conflict。
 * 3. v10 没有行数上限，v11 新增单次导入上限 {@see self::MAX_LINES}
 *    （契约已注明为 v11 新增，不是 v10 行为；这是请求级的资源保护，
 *    与上面第 1 条"单行内容如何处置"是两回事，超限时整个请求 422，
 *    不解析、不做任何逐行判定）。
 *
 * **已知限制（`replace` 模式，有意不覆盖，非遗漏）**：删除发生在处理
 * 完全部创建/更新行之后，基于 `plan()` 阶段（写入之前）查到的 `domain`
 * 表快照判定冲突。如果同一份文件试图把"即将被删除站点 A 占用的域名"
 * 在同一次导入里改绑给另一个站点 B，会在预检阶段判定为冲突（那一刻
 * 域名仍然绑在 A 上），不会等 A 被删除后再重新绑定成功——这类"域名
 * 越站转移"需要拆成两次导入，或改走 `/admin/domains` 手工操作。v11
 * 引入 `domain` 表唯一索引后的结构性限制，v10 没有这个问题。
 *
 * **重复站点（同一份文件内多行 `site_url` 完全相同的原始字符串）**：
 * 照抄 v10 的字典覆盖语义——v10 `$domain[$one[0]] = [...]` 用
 * `site_url` 原始字符串当数组 key，后一行覆盖前一行；本类用同样的
 * "按原始 `site_url` 字符串去重、后出现的覆盖先出现的"规则（先归一化
 * 会导致"同一域名的不同写法"也被去重，v10 没有这个行为，保留原始
 * 字符串比较更贴近 v10 实测），被覆盖的行号记入 `duplicate_lines`
 * 供预览展示，不计入冲突。
 *
 * **冲突行**（`site_url` 无法归一化、`site_url`/`site_wapurl` 归一化后
 * 命中的 `domain` 行已被其它 `bind_type` 占用或已绑定到默认站点、与本
 * 行另一个域名字段撞在同一个值上、或其它字段未通过与 `POST
 * /admin/sites` 相同的校验）：应用时整行跳过，不影响其它行、不阻断
 * 整批，`GET`/预览/应用三端都能在响应里看到具体 `conflict_reason`。
 */
final class SiteImportExportService
{
    /**
     * v10 `Domain::import()` 对上传文件的大小限制（字节），本类原样沿用。
     */
    public const MAX_FILE_SIZE = 10_240_000;

    /**
     * v11 新增（v10 无此限制）：单次导入允许的最大有效行数（跳过
     * `isV10EmptyLine()` 判定为空的行之后计数）。数值定得比"日常运营会
     * 用到的规模"宽裕但仍然有限，避免一次请求解析/校验一个无界文件。
     */
    public const MAX_LINES = 5000;

    /** 默认模式：照做 v10 的整表覆盖语义。 */
    public const MODE_REPLACE = 'replace';

    /** v11 新增的可选模式：只做逐行 upsert，不删除任何站点。 */
    public const MODE_MERGE = 'merge';

    public const VALID_MODES = [self::MODE_REPLACE, self::MODE_MERGE];

    public function __construct(
        private readonly SiteService $siteService,
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
    ) {
    }

    /**
     * `GET /admin/sites/export`：导出全部 `site` 行，顺序与
     * `SiteService::list()` 一致（`sort ASC, id ASC`，v10 `domain.php`
     * 没有排序字段可参照，这里取与列表页一致的顺序）。没有绑定 PC/WAP
     * 域名的字段吐空字符串（v10 模型下这种站点不可能存在——`site_url`
     * 本身是数组 key，本类的导出对这类站点做最大努力的保真，重新导入
     * 该行会被当成新建，见类文档第 1 条）。
     */
    public function export(): string
    {
        $rows = Db::name('site')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $lines = '';
        foreach ($rows as $row) {
            $id = (int) $row['id'];

            $columns = [
                $this->firstBoundDomain($id, 'site'),
                (string) $row['name'],
                (string) $row['keywords'],
                (string) $row['description'],
                (string) $row['template_dir'],
                (string) $row['html_dir'],
                (string) $row['ads_dir'],
                (string) $row['map_dir'],
                (string) $row['mob_template_dir'],
                $this->firstBoundDomain($id, 'mobile'),
            ];

            $lines .= implode('$', $columns) . "\n";
        }

        return $lines;
    }

    /**
     * `POST /admin/sites/import/preview`：只解析 + 校验，不写库。
     * `mode=replace` 时同时列出将被删除的站点与连带删除的域名绑定，
     * 不写库，只是把 {@see self::computeDeletions()} 的结果如实展示。
     *
     * @return array<string, mixed>
     */
    public function preview(string $content, string $mode): array
    {
        $this->assertValidMode($mode);

        $plan      = $this->plan($content);
        $deletions = $mode === self::MODE_REPLACE ? $this->computeDeletions($plan['keepSiteIds']) : [];

        return $this->planToPreviewResponse($plan, $mode, $deletions);
    }

    /**
     * `POST /admin/sites/import`：事务内批量写入。冲突行（域名格式非法/
     * 已被占用/字段校验未通过）逐行跳过，不阻断整批，不会让整个请求
     * 失败（设计文档第 12 节第 7 条；本类类文档「与 v10 的关键差异」
     * 第 1 条）。整个请求只在"有效行数超过单次上限"时才整体拒绝，见
     * {@see self::plan()}。
     *
     * `mode=replace`（默认）：处理完全部创建/更新行之后，删除文件里
     * 没有出现过的现有站点及其绑定的 `domain` 行（照做 v10 整表覆盖
     * 语义，见类文档）。`mode=merge`：只做 upsert，不删除任何站点。
     *
     * @return array<string, mixed>
     */
    public function import(string $content, string $mode): array
    {
        $this->assertValidMode($mode);

        $plan = $this->plan($content);

        $affectedSites = [];
        $result        = Db::transaction(function () use ($plan, $mode, &$affectedSites): array {
            $created     = 0;
            $updated     = 0;
            $conflicts   = [];
            $keepSiteIds = $plan['keepSiteIds'];

            foreach ($plan['rows'] as $row) {
                if ($row['action'] === 'conflict') {
                    $conflicts[] = [
                        'line'     => $row['line'],
                        'site_url' => $row['site_url'],
                        'reason'   => $row['conflict_reason'],
                    ];

                    continue;
                }

                if ($row['action'] === 'create') {
                    $siteId = $this->insertSite($row['attributes']);
                    // 本次新建的站点显然不该被同一次 replace 删除。
                    $keepSiteIds[$siteId] = true;
                } else {
                    $siteId          = $row['site_id'];
                    $affectedSites[] = $siteId;
                    Db::name('site')->where('id', $siteId)->update(
                        $row['attributes'] + ['updated_at' => date('Y-m-d H:i:s')]
                    );
                }

                $this->applyDomainBinding($row['pc_domain'], 'site', $siteId, $row['action'] === 'create');
                if ($row['wap_domain'] !== null) {
                    $this->applyDomainBinding($row['wap_domain'], 'mobile', $siteId, $row['wap_bind_new']);
                }

                if ($row['action'] === 'create') {
                    $created++;
                } else {
                    $updated++;
                }
            }

            $deletions = [];
            if ($mode === self::MODE_REPLACE) {
                $deletions = $this->computeDeletions($keepSiteIds);
                foreach ($deletions as $deletion) {
                    Db::name('domain')
                        ->whereIn('bind_type', ['site', 'mobile'])
                        ->where('bind_id', $deletion['site_id'])
                        ->delete();
                    Db::name('site')->where('id', $deletion['site_id'])->delete();
                }
            }

            if ($created > 0 || $updated > 0 || $deletions !== []) {
                $this->domainResolver->invalidate();
                $this->siteResolver->invalidate();
            }

            return [
                'mode'      => $mode,
                'created'   => $created,
                'updated'   => $updated,
                'skipped'   => count($conflicts),
                'conflicts' => $conflicts,
                'deleted'   => count($deletions),
                'deletions' => $deletions,
            ];
        });
        foreach (array_unique($affectedSites) as $siteId) {
            $this->cacheInvalidation->invalidateSite($siteId);
        }
        return $result;
    }

    private function assertValidMode(string $mode): void
    {
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `mode=replace` 专用：文件里没有出现过 `site_url` 的现有站点判定
     * 为待删除（`$keepSiteIds` 是 `plan()` 阶段收集的"文件里出现过、
     * 命中了某个现有站点"的 id 集合，键是 id、值恒为 `true`，用关联
     * 数组去重），同时列出每个待删站点绑定的 `domain` 行，供预览/应用
     * 两端展示（预览只读、应用会真的执行删除，见 {@see self::import()}）。
     *
     * @param array<int, bool> $keepSiteIds
     *
     * @return array<int, array{site_id:int, name:string, domains: array<int, array{domain:string, bind_type:string}>}>
     */
    private function computeDeletions(array $keepSiteIds): array
    {
        $query = Db::name('site');
        if ($keepSiteIds !== []) {
            $query = $query->whereNotIn('id', array_keys($keepSiteIds));
        }

        $candidates = $query->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $deletions = [];
        foreach ($candidates as $site) {
            $siteId = (int) $site['id'];

            $domains = Db::name('domain')
                ->whereIn('bind_type', ['site', 'mobile'])
                ->where('bind_id', $siteId)
                ->order('bind_type', 'asc')
                ->order('sort', 'asc')
                ->order('id', 'asc')
                ->field('domain, bind_type')
                ->select()
                ->toArray();

            $deletions[] = [
                'site_id' => $siteId,
                'name'    => (string) $site['name'],
                'domains' => array_map(
                    static fn (array $d): array => ['domain' => (string) $d['domain'], 'bind_type' => (string) $d['bind_type']],
                    $domains
                ),
            ];
        }

        return $deletions;
    }

    /**
     * @param array{
     *     total_lines: int,
     *     rows: array<int, array<string, mixed>>,
     *     duplicates: array<int, array{line:int, site_url:string}>,
     *     keepSiteIds: array<int, bool>,
     * } $plan
     * @param array<int, array{site_id:int, name:string, domains: array<int, array{domain:string, bind_type:string}>}> $deletions
     *
     * @return array<string, mixed>
     */
    private function planToPreviewResponse(array $plan, string $mode, array $deletions): array
    {
        $rows = array_map(static function (array $row): array {
            return [
                'line'            => $row['line'],
                'site_url'        => $row['site_url'],
                'action'          => $row['action'],
                'site_id'         => $row['site_id'],
                'conflict_reason' => $row['conflict_reason'],
            ];
        }, $plan['rows']);

        return [
            'mode'            => $mode,
            'total_lines'     => $plan['total_lines'],
            'rows'            => $rows,
            'duplicate_lines' => $plan['duplicates'],
            'deletions'       => $deletions,
        ];
    }

    /**
     * 解析 + 逐行判定 action，preview()/import() 共用同一份解析结果，
     * 保证"预览看到的"与"应用时实际发生的"完全一致。除"有效行数超过
     * 单次上限"外不抛异常——单行内容问题一律折进 `action=conflict`，
     * 由调用方跳过，不影响其它行（类文档「与 v10 的关键差异」第 2 条）。
     *
     * @return array{
     *     total_lines: int,
     *     rows: array<int, array<string, mixed>>,
     *     duplicates: array<int, array{line:int, site_url:string}>,
     *     keepSiteIds: array<int, bool>,
     * }
     */
    private function plan(string $content): array
    {
        [$survivors, $duplicates, $totalLines] = $this->dedupeLines($content);

        if ($totalLines > self::MAX_LINES) {
            throw new ApiException(ErrorCode::SiteImportTooManyLines, "lines:{$totalLines},max:" . self::MAX_LINES);
        }

        $rows = [];
        // `mode=replace` 判定"文件里出现过"的依据：只要某行的 site_url
        // 归一化后命中了一个现有站点，那个站点就要保留——即使这一行随后
        // 因为 WAP 冲突/字段校验失败而整体被跳过（类文档「已知限制」）。
        // 键是 site.id、值恒为 true，只借助关联数组去重。
        $keepSiteIds = [];

        foreach ($survivors as $siteUrlRaw => $entry) {
            $line = $entry['line'];
            $cols = $entry['cols'];

            $pcDomain = null;
            if ($siteUrlRaw !== '') {
                $pcDomain = DomainNormalizer::normalize($siteUrlRaw);
                if ($pcDomain === null) {
                    $rows[] = [
                        'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => 'conflict',
                        'site_id'    => null, 'conflict_reason' => 'site_url_invalid',
                        'pc_domain'  => null, 'wap_domain' => null, 'wap_bind_new' => false,
                        'attributes' => [],
                    ];

                    continue;
                }
            }

            // v10 对 site_wapurl 用 mac_domain_host() 归一化，失败时静默
            // 降级为空串（不算冲突、不阻断整批），本类原样照抄，见类文档。
            $wapRaw    = $cols[9] ?? '';
            $wapDomain = $wapRaw === '' ? null : DomainNormalizer::normalize($wapRaw);

            if ($pcDomain !== null && $wapDomain !== null && $pcDomain === $wapDomain) {
                $rows[] = [
                    'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => 'conflict',
                    'site_id'    => null, 'conflict_reason' => 'site_url_wapurl_same_domain',
                    'pc_domain'  => null, 'wap_domain' => null, 'wap_bind_new' => false,
                    'attributes' => [],
                ];

                continue;
            }

            [$action, $siteId, $conflictReason] = $this->resolveSiteAction($pcDomain);

            // 只要 site_url 命中了现有站点就登记保留，与这一行接下来是否
            // 因为其它原因被判定为冲突无关（类文档「已知限制」之外的
            // 主逻辑，mode=replace 靠这份名单判定"文件里出现过"）。
            if ($siteId !== null) {
                $keepSiteIds[$siteId] = true;
            }

            if ($action === 'conflict') {
                $rows[] = [
                    'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => 'conflict',
                    'site_id'    => null, 'conflict_reason' => $conflictReason,
                    'pc_domain'  => null, 'wap_domain' => null, 'wap_bind_new' => false,
                    'attributes' => [],
                ];

                continue;
            }

            [$wapOk, $wapConflictReason, $wapBindNew] = $this->resolveWapAction($wapDomain, $siteId);

            if (!$wapOk) {
                $rows[] = [
                    'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => 'conflict',
                    'site_id'    => null, 'conflict_reason' => $wapConflictReason,
                    'pc_domain'  => null, 'wap_domain' => null, 'wap_bind_new' => false,
                    'attributes' => [],
                ];

                continue;
            }

            $existing = $siteId !== null ? Db::name('site')->where('id', $siteId)->find() : null;

            $data = [
                'name'             => $cols[1] ?? '',
                'keywords'         => $cols[2] ?? '',
                'description'      => $cols[3] ?? '',
                'template_dir'     => $cols[4] ?? '',
                'html_dir'         => $cols[5] ?? '',
                'ads_dir'          => $cols[6] ?? '',
                'map_dir'          => $cols[7] ?? '',
                'mob_template_dir' => $cols[8] ?? '',
            ];

            try {
                $attributes = $this->siteService->validateImportAttributes($data, $existing);
            } catch (ApiException $e) {
                // 除域名外的字段未通过与 POST /admin/sites 相同的校验，
                // 同样折进 conflict（类文档「与 v10 的关键差异」第 2
                // 条），`conflict_reason` 带上具体错误码，跳过该行、
                // 不阻断整批。
                $rows[] = [
                    'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => 'conflict',
                    'site_id'    => null, 'conflict_reason' => $e->code()->value,
                    'pc_domain'  => null, 'wap_domain' => null, 'wap_bind_new' => false,
                    'attributes' => [],
                ];

                continue;
            }

            $rows[] = [
                'line'       => $line, 'site_url' => $siteUrlRaw, 'action' => $action,
                'site_id'    => $siteId, 'conflict_reason' => null,
                'pc_domain'  => $pcDomain, 'wap_domain' => $wapDomain, 'wap_bind_new' => $wapBindNew,
                'attributes' => $attributes,
            ];
        }

        return [
            'total_lines' => $totalLines,
            'rows'        => $rows,
            'duplicates'  => $duplicates,
            'keepSiteIds' => $keepSiteIds,
        ];
    }

    /**
     * 按 v10 `$domain[$one[0]] = [...]` 的字典覆盖语义去重：用
     * `site_url` **原始字符串**（未归一化）当 key，同一份文件内后出现
     * 的行覆盖先出现的行，PHP 关联数组保留"首次出现位置"的遍历顺序，
     * 与 v10 `export()` 按 `domain.php` 数组顺序输出的行为一致。
     *
     * @return array{0: array<string, array{line:int, cols:array<int,string>}>, 1: array<int, array{line:int, site_url:string}>, 2: int}
     */
    private function dedupeLines(string $content): array
    {
        $rawLines   = explode("\n", $content);
        $survivors  = [];
        $duplicates = [];
        $totalLines = 0;

        foreach ($rawLines as $index => $raw) {
            // 复刻 v10 `!empty($v)`（PHP empty() 对字符串 "" 与 "0" 都判真）
            // 的跳过判据：这两种取值在 v10 里从不进入 $domain 数组，本类
            // 同样直接跳过，既不计入 total_lines 也不计入 duplicates。
            if ($raw === '' || $raw === '0') {
                continue;
            }

            $totalLines++;
            $lineNo = $index + 1;

            $trimmed = trim($raw);
            $cols    = explode('$', $trimmed);
            $siteUrl = $cols[0];

            if (array_key_exists($siteUrl, $survivors)) {
                $duplicates[] = ['line' => $survivors[$siteUrl]['line'], 'site_url' => $siteUrl];
            }

            $survivors[$siteUrl] = ['line' => $lineNo, 'cols' => $cols];
        }

        return [$survivors, $duplicates, $totalLines];
    }

    /**
     * 依据归一化后的 PC 域名判定 create/update/conflict（设计文档第 12
     * 节第 7 条）：
     * - 域名为空（该站点在 v10 模型下不可能存在，v11 允许，见类文档）
     *   或域名在 `domain` 表里查不到 → create；
     * - 域名已绑定到某个具体 `site`（`bind_type=site` 且 `bind_id` 非
     *   空）→ update 该站点；
     * - 域名绑定到默认站点（`bind_type=site` 且 `bind_id` 为 `NULL`）
     *   或绑定到 `type`/`topic`/`mobile` → conflict（不知道该更新哪个
     *   具体站点，或域名已经另作他用）。
     *
     * @return array{0: string, 1: int|null, 2: string|null}
     */
    private function resolveSiteAction(?string $pcDomain): array
    {
        if ($pcDomain === null) {
            return ['create', null, null];
        }

        $domainRow = Db::name('domain')->where('domain', $pcDomain)->find();

        if ($domainRow === null) {
            return ['create', null, null];
        }

        if ($domainRow['bind_type'] === 'site' && $domainRow['bind_id'] !== null) {
            return ['update', (int) $domainRow['bind_id'], null];
        }

        return ['conflict', null, 'site_url_domain_occupied'];
    }

    /**
     * @return array{0: bool, 1: string|null, 2: bool}
     */
    private function resolveWapAction(?string $wapDomain, ?int $siteId): array
    {
        if ($wapDomain === null) {
            return [true, null, false];
        }

        $domainRow = Db::name('domain')->where('domain', $wapDomain)->find();

        if ($domainRow === null) {
            return [true, null, true];
        }

        if ($domainRow['bind_type'] === 'mobile' && $siteId !== null && (int) $domainRow['bind_id'] === $siteId) {
            // 已经正确绑定到同一个站点（往返导入的幂等情形），无需重新写入。
            return [true, null, false];
        }

        return [false, 'site_wapurl_domain_occupied', false];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function insertSite(array $attributes): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Db::name('site')->insertGetId($attributes + ['created_at' => $now, 'updated_at' => $now]);
    }

    private function applyDomainBinding(?string $domain, string $bindType, int $siteId, bool $isNew): void
    {
        if ($domain === null || !$isNew) {
            return;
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
    }

    private function firstBoundDomain(int $siteId, string $bindType): string
    {
        $domain = Db::name('domain')
            ->where('bind_type', $bindType)
            ->where('bind_id', $siteId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->value('domain');

        return $domain !== null ? (string) $domain : '';
    }
}
