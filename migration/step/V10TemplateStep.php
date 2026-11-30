<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\V10DefaultTemplateManifest;
use migration\support\V10SiteRoot;
use Throwable;

/**
 * ：检测站长改过的 v10 自带 `default` 模板（只读，不写目标库）。
 *
 * `site_config` 只在 `template_dir` 在 v11 里不存在时报 warn；`default` 在 v11 也存在，改过的 `template/default/` 会被直接放过，
 * 迁移后 v11 用自带主题，站长的改动静默丢失。本步骤读 v10 `application/extra/maccms.php` 的 `site.template_dir` 与
 * `site.mob_template_dir`（`mob_status=0` 时手机模板不用，不看），目录名是 `default` 的，与内置的 v10 出厂清单
 * （{@see V10DefaultTemplateManifest}，maccms10 `e6fc164d`）逐个比对内容哈希：有改动或新增的文件时报一条 warn
 * `v10_template_modified`，detail 列出前 {@see self::LIST_LIMIT} 个路径与总数。出厂文件被删掉不算（v11 主题本就有对应页面）。
 * 其它目录名的模板由 `site_config` 报（v11 里没有同名主题）。配置文件读不到或不安全时由 `site_config` 报，这里不重复。
 */
final class V10TemplateStep implements Step
{
    private const CONFIG_FILE = 'application/extra/maccms.php';

    /** 内置清单对应的 v10 模板目录名。 */
    private const MANIFEST_DIR = 'default';

    private const LIST_LIMIT = 20;

    /** 单个文件超过这个大小不读内容，直接算作改动（v10 出厂模板里最大的文件远小于它）。 */
    private const MAX_FILE_BYTES = 8 * 1024 * 1024;

    /** 遍历文件数上限，防止目录里被放进海量文件时拖住预检。 */
    private const MAX_FILES = 20000;

    public function __construct(private readonly string $v10Root)
    {
    }

    public function name(): string
    {
        return 'legacy_template';
    }

    public function precheck(Report $report): void
    {
        $this->report($report);
    }

    public function run(Report $report): void
    {
        $this->report($report);
    }

    private function report(Report $report): void
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return;
        }

        try {
            $config = PhpArrayFileReader::read($root . '/' . self::CONFIG_FILE);
        } catch (Throwable) {
            return;
        }
        $site = is_array($config['site'] ?? null) ? $config['site'] : [];

        $dirs = [self::str($site, 'template_dir', self::MANIFEST_DIR)];
        if ((int) self::str($site, 'mob_status', '0') !== 0) {
            $dirs[] = self::str($site, 'mob_template_dir', self::MANIFEST_DIR);
        }

        foreach (array_unique($dirs) as $dir) {
            if ($dir === self::MANIFEST_DIR) {
                $this->compare($report, $root . '/template/' . $dir, 'template/' . $dir);
            }
        }
    }

    private function compare(Report $report, string $path, string $label): void
    {
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            return;
        }

        $modified = [];
        $added    = [];
        $count    = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            if (++$count > self::MAX_FILES) {
                break;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($real) + 1));
            $expected = V10DefaultTemplateManifest::FILES[$relative] ?? null;
            if ($expected === null) {
                $added[] = $relative;
            } elseif (!hash_equals($expected, self::contentHash($file))) {
                $modified[] = $relative;
            }
        }

        if ($modified === [] && $added === []) {
            return;
        }
        sort($modified);
        sort($added);

        $listed = array_slice(array_merge(
            array_map(static fn (string $p): string => '改 ' . $p, $modified),
            array_map(static fn (string $p): string => '增 ' . $p, $added),
        ), 0, self::LIST_LIMIT);
        $total  = count($modified) + count($added);
        $detail = sprintf(
            '与 v10 出厂 %s 模板（%s）比对：改动 %d 个、新增 %d 个文件：%s%s。迁移后 v11 用自带主题，这些改动不会带过去；'
            . '按升级指南第 8 节用 template:convert-v10 转换后在后台启用，或在 v11 主题里手工重做',
            self::MANIFEST_DIR,
            V10DefaultTemplateManifest::SOURCE_COMMIT,
            count($modified),
            count($added),
            implode('，', $listed),
            $total > self::LIST_LIMIT ? '……（共 ' . $total . ' 个）' : '',
        );
        if ($count > self::MAX_FILES) {
            $detail .= '（目录文件超过 ' . self::MAX_FILES . ' 个，只比对了前 ' . self::MAX_FILES . ' 个）';
        }
        $report->warn($this->name(), ReportCode::V10_TEMPLATE_MODIFIED, $label, 0, $detail);
    }

    /** 内容的 sha256，CRLF 先换成 LF（与清单生成口径一致）；读不了或超过上限返回空串（一定不等于清单值）。 */
    private static function contentHash(\SplFileInfo $file): string
    {
        if ($file->getSize() > self::MAX_FILE_BYTES) {
            return '';
        }
        $content = @file_get_contents($file->getPathname());

        return $content === false ? '' : hash('sha256', str_replace("\r\n", "\n", $content));
    }

    /** @param array<array-key, mixed> $site */
    private static function str(array $site, string $key, string $default): string
    {
        $value = $site[$key] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : $default;
    }
}
