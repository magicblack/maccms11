<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\SiteImportExportService;
use app\common\service\TemplateListService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 站群 `application/extra/domain.php` → v11 `site` 表与 `domain` 表。
 *
 * v10 每个条目以 `site_url` 为键，10 个字段（`admin/controller/Domain.php:12-41`），按 `HTTP_HOST` 命中后合并进站点配置
 * （`behavior/Init.php:65-75,188-210,298-340`）。v11 的对应物是 `site` 行加绑定在它上面的 `domain` 行（`bind_type=site/mobile`），
 * 批量写入入口 {@see SiteImportExportService::import()} 的文本格式就是 v10 导出格式。本步骤把条目拼成该格式，按 `replace`
 * （v10 整表覆盖语义）导入。`domain.php` 是空数组时不调用导入（不删 v11 已有站点）。
 *
 * 换算（v11 的站点名必填、模板包必须存在、目录名有白名单）：
 * - `template_dir`/`mob_template_dir`：`no`、空串写空串（跟随全局，同 v10 `Init.php:323-327`）；v11 没有该模板包时写空串并报 warn；
 * - `site_name` 为空时用 `site_url` 作名称并报 warn；
 * - `html_dir`/`ads_dir` 不合目录名规则时写空串并报 warn；
 * - 字段里的 `$` 与换行会打乱导入格式，替换成空格并报 warn。
 *
 * 导入返回的冲突行（域名非法、已被占用等）逐条报 warn，只写 `site_url`。幂等：同一份 `domain.php` 重跑结果相同（`replace` 按
 * `site_url` 更新已有站点）。
 */
final class SiteDomainStep implements Step
{
    public const DOMAIN_FILE = 'application/extra/domain.php';

    /** 导入格式的字段顺序（`SiteImportExportService` 类文档）。 */
    private const FIELDS = ['site_url', 'site_name', 'site_keywords', 'site_description', 'template_dir', 'html_dir', 'ads_dir', 'map_dir', 'mob_template_dir', 'site_wapurl'];

    public function __construct(
        private readonly string $v10Root,
        private readonly SiteImportExportService $importer,
        private readonly TemplateListService $templates,
    ) {
    }

    public function name(): string
    {
        return 'site_domain';
    }

    public function precheck(Report $report): void
    {
        $content = $this->plan($report);
        if ($content !== null) {
            $preview = $this->importer->preview($content, SiteImportExportService::MODE_REPLACE);
            $report->info($this->name(), ReportCode::SITE_DOMAIN_MIGRATED, self::DOMAIN_FILE, 0, '预检：将导入 ' . substr_count($content, "\n") . ' 个站点（precheck 不写库），冲突 ' . count((array) ($preview['conflicts'] ?? [])) . ' 行');
        }
    }

    public function run(Report $report): void
    {
        $content = $this->plan($report);
        if ($content === null) {
            return;
        }

        $result = $this->importer->import($content, SiteImportExportService::MODE_REPLACE);
        foreach ((array) $result['conflicts'] as $conflict) {
            $report->warn($this->name(), ReportCode::SITE_DOMAIN_CONFLICT, self::DOMAIN_FILE, (string) $conflict['site_url'], '该站点未导入：' . (string) $conflict['reason'] . '（域名非法、已被占用或字段不合 v11 规则），请在后台站点管理里处理');
        }
        $report->info($this->name(), ReportCode::SITE_DOMAIN_MIGRATED, self::DOMAIN_FILE, 0, sprintf('站群导入完成：新建 %d、更新 %d、跳过 %d、删除 %d', $result['created'], $result['updated'], $result['skipped'], $result['deleted']));
    }

    private function plan(Report $report): ?string
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }
        $path = $root . '/' . self::DOMAIN_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::SITE_DOMAIN_MIGRATED, self::DOMAIN_FILE, 0, 'v10 站点没有 domain.php，无站群可迁');

            return null;
        }
        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::DOMAIN_FILE, 0, $e->getMessage());

            return null;
        }
        if ($raw === []) {
            $report->info($this->name(), ReportCode::SITE_DOMAIN_MIGRATED, self::DOMAIN_FILE, 0, 'v10 未配置站群');

            return null;
        }

        $lines = '';
        foreach ($raw as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $row = [];
            foreach (self::FIELDS as $field) {
                $row[$field] = is_scalar($entry[$field] ?? null) ? trim((string) $entry[$field]) : '';
            }
            if ($row['site_url'] === '' && is_string($key)) {
                $row['site_url'] = trim($key);
            }
            $lines .= implode('$', $this->normalize($row, $report)) . "\n";
        }

        return $lines === '' ? null : $lines;
    }

    /**
     * @param array<string, string> $row
     *
     * @return list<string>
     */
    private function normalize(array $row, Report $report): array
    {
        $id = $row['site_url'];
        foreach ($row as $field => $value) {
            if (str_contains($value, '$') || preg_match('/[\r\n]/', $value) === 1) {
                $this->adjusted($report, $id, "{$field} 含 \$ 或换行，已替换成空格");
                $row[$field] = trim((string) preg_replace('/[\$\r\n]+/', ' ', $value));
            }
        }
        // v10 写入时用 `mac_domain_host()` 把手机站域名规范成纯主机（`application/common.php:882-895`），手工改过的文件里可能还带协议与斜杠。
        $row['site_wapurl'] = self::domainHost($row['site_wapurl']);
        if ($row['site_name'] === '') {
            $this->adjusted($report, $id, 'v10 站点名为空，v11 必填，用域名作站点名');
            $row['site_name'] = $row['site_url'];
        }
        foreach (['template_dir', 'mob_template_dir'] as $field) {
            $value = $row[$field];
            if ($value === 'no') {
                $row[$field] = '';

                continue;
            }
            try {
                $this->templates->assertValidOrEmpty($value);
            } catch (ApiException) {
                $this->adjusted($report, $id, "v11 没有模板包 {$value}（{$field}），写空串跟随全局模板");
                $row[$field] = '';
            }
        }
        foreach (['html_dir', 'ads_dir'] as $field) {
            if ($row[$field] !== '' && !TemplateListService::isValidName($row[$field])) {
                $this->adjusted($report, $id, "{$field} 不合 v11 目录名规则，写空串");
                $row[$field] = '';
            }
        }

        return array_map(static fn (string $field): string => $row[$field], self::FIELDS);
    }

    /** v10 `mac_domain_host()`：去协议、去路径，只留 `主机[:端口]`；不合法时空串。 */
    private static function domainHost(string $url): string
    {
        $host = strtolower(trim($url));
        $host = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $host);
        $host = ltrim($host, '/');
        $host = substr($host, 0, strcspn($host, '/?#'));

        return preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $host) === 1 ? $host : '';
    }

    private function adjusted(Report $report, string $siteUrl, string $detail): void
    {
        $report->warn($this->name(), ReportCode::SITE_DOMAIN_ADJUSTED, self::DOMAIN_FILE, $siteUrl, $detail);
    }
}
