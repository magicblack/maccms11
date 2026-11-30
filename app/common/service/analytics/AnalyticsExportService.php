<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\BulkTableIo;
use think\facade\Lang;
use Throwable;

/**
 * 运营统计报表导出（/#735，v10 `admin/controller/Analytics.php` 的 `export()`/`buildExcelRows()`/`exportPdf()`/
 * `simplePdfFromLines()`/`detectPdfFontSpec()`）。数据全部来自 {@see AnalyticsReportService::build()}，范围上限与维度白名单沿用它的 422。
 *
 * - xlsx：一个工作表，表头 `section`/`metric`/`value`（v10 字面量），行照 v10 `buildExcelRows()`：报表参数（时间范围、维度）→ 基础统计
 *   （PV、UV、会话数、订单金额、平均跳出率 %、平均停留 s）→ 维度（每个取值 PV/UV/订单金额）→ 用户行为（平均停留、跳出率）→ 浏览路径
 *   （流转）→ 热门路径 → 内容热门/冷门（PV、转化率）。单元格做公式转义（维度取值、路径来自前台上报）。
 * - pdf：v10 手写的单字体 PDF（每页 50 行），中日韩用 Adobe 内置 CID 字体，其余语言 Helvetica（v10 同样不嵌字体）。
 *
 * 分段名与指标名随后台界面语言（v10 `lang()`）。没有 zip 扩展时 xlsx 422（v10 抛 `RuntimeException('zip')`）。
 */
final class AnalyticsExportService
{
    public function __construct(private readonly AnalyticsReportService $reportService)
    {
    }

    /**
     * @return array{content: string, mime: string, filename: string, rows: int}
     *
     * @throws ApiException validation_failed（范围非法或超上限；维度非法；没有 zip 扩展）
     */
    public function xlsx(string $from, string $to, string $dimType): array
    {
        // 没有 zip 扩展：与既有 bulk-io 先例（BulkContentIoService::export()、admin-bulk-io.md）一致，422 而不是 500。
        if (!class_exists(\ZipArchive::class)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rows   = self::excelRows($this->reportService->build($from, $to, $dimType), $from, $to, $dimType);
        $handle = BulkTableIo::xlsxBegin(['section', 'metric', 'value']);
        try {
            foreach ($rows as $row) {
                BulkTableIo::xlsxPut($handle, array_map(static fn (mixed $v): mixed => BulkTableIo::escapeFormula($v), $row));
            }
            $content = BulkTableIo::xlsxFinish($handle);
        } catch (Throwable $e) {
            BulkTableIo::xlsxAbort($handle);

            throw $e;
        }

        return [
            'content'  => $content,
            'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'filename' => 'analytics_report_' . date('Ymd_His') . '.xlsx',
            'rows'     => count($rows),
        ];
    }

    /**
     * @return array{content: string, mime: string, filename: string}
     *
     * @throws ApiException validation_failed（范围非法或超上限；维度非法）
     */
    public function pdf(string $from, string $to, string $dimType): array
    {
        $data = $this->reportService->build($from, $to, $dimType);
        $o    = $data['overview'];

        $lines   = [];
        $lines[] = self::t('pdf_title');
        $lines[] = self::t('pdf_range') . ': ' . $from . ' ~ ' . $to;
        $lines[] = self::t('pdf_dimension') . ': ' . $dimType;
        $lines[] = '';
        $lines[] = self::t('pdf_overview');
        $lines[] = 'PV: ' . $o['total_pv'];
        $lines[] = 'UV: ' . $o['total_uv'];
        $lines[] = self::t('session_cnt') . ': ' . $o['total_session_cnt'];
        $lines[] = self::t('order_amount') . ': ' . $o['total_order_amount'];
        $lines[] = self::t('avg_bounce_rate') . '(%): ' . $o['avg_bounce_rate'];
        $lines[] = self::t('avg_stay') . '(s): ' . $o['avg_session_duration_sec'];
        $lines[] = '';
        $lines[] = self::t('pdf_top_dimension');
        foreach ($data['dimension'] as $item) {
            $lines[] = $item['name'] . ' pv=' . $item['pv'] . ' uv=' . $item['uv'] . ' order=' . $item['order_paid_amount'];
        }
        $lines[] = '';
        $lines[] = self::t('pdf_top_flows');
        foreach ($data['behavior']['top_flows'] as $flow) {
            $lines[] = $flow['from'] . ' -> ' . $flow['to'] . ' : ' . $flow['flow_cnt'];
        }
        $lines[] = '';
        $lines[] = self::t('report_section_top_paths');
        foreach ($data['behavior']['top_paths'] as $item) {
            $lines[] = $item['path'] . ' pv=' . $item['pv'] . ' stay=' . $item['avg_stay_ms'];
        }
        $lines[] = '';
        $lines[] = self::t('pdf_hot_content');
        foreach ($data['content']['hot'] as $item) {
            $lines[] = $item['content_key'] . ' pv=' . $item['view_pv'] . ' conversion=' . $item['conversion_rate'] . '%';
        }
        $lines[] = '';
        $lines[] = self::t('report_section_content_cold');
        foreach ($data['content']['cold'] as $item) {
            $lines[] = $item['content_key'] . ' pv=' . $item['view_pv'] . ' conversion=' . $item['conversion_rate'] . '%' . ((int) $item['exposure'] === 0 ? ' [zero-exposure]' : '');
        }

        return [
            'content'  => self::simplePdf($lines, self::fontSpec(Lang::getLangSet())),
            'mime'     => 'application/pdf',
            'filename' => 'analytics_report_' . date('Ymd_His') . '.pdf',
        ];
    }

    /**
     * v10 `buildExcelRows()`。
     *
     * @param array{overview: array<string, mixed>, dimension: list<array<string, mixed>>, behavior: array<string, mixed>, content: array{hot: list<array<string, mixed>>, cold: list<array<string, mixed>>}} $data
     *
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private static function excelRows(array $data, string $from, string $to, string $dimType): array
    {
        $param    = self::t('report_section_param');
        $overview = self::t('report_section_overview');
        $dimSec   = self::t('report_section_dimension');
        $behavior = self::t('report_section_behavior');
        $amount   = self::t('order_amount');
        $bounce   = self::t('avg_bounce_rate') . '(%)';
        $stay     = self::t('avg_stay') . '(s)';
        $conv     = self::t('conversion_rate') . '(%)';
        $o        = $data['overview'];

        $rows = [
            [$param, self::t('report_metric_date_range'), $from . ' ~ ' . $to],
            [$param, self::t('report_metric_dim_type'), $dimType],
            [$overview, 'PV', $o['total_pv']],
            [$overview, 'UV', $o['total_uv']],
            [$overview, self::t('session_cnt'), $o['total_session_cnt']],
            [$overview, $amount, $o['total_order_amount']],
            [$overview, $bounce, $o['avg_bounce_rate']],
            [$overview, $stay, $o['avg_session_duration_sec']],
        ];
        foreach ($data['dimension'] as $item) {
            $rows[] = [$dimSec, $item['name'] . ' PV', $item['pv']];
            $rows[] = [$dimSec, $item['name'] . ' UV', $item['uv']];
            $rows[] = [$dimSec, $item['name'] . ' ' . $amount, $item['order_paid_amount']];
        }
        $rows[] = [$behavior, $stay, $data['behavior']['avg_stay_sec']];
        $rows[] = [$behavior, $bounce, $data['behavior']['bounce_rate']];
        foreach ($data['behavior']['top_flows'] as $flow) {
            $rows[] = [self::t('report_section_path'), $flow['from'] . ' -> ' . $flow['to'], $flow['flow_cnt']];
        }
        foreach ($data['behavior']['top_paths'] as $item) {
            $rows[] = [self::t('report_section_top_paths'), $item['path'], 'pv=' . $item['pv'] . ' stay=' . $item['avg_stay_ms']];
        }
        foreach (['hot' => 'report_section_content_hot', 'cold' => 'report_section_content_cold'] as $list => $section) {
            foreach ($data['content'][$list] as $item) {
                $label  = $item['content_key'] . ($item['content_name'] === '' ? '' : ' ' . $item['content_name']);
                $rows[] = [self::t($section), $label . ' PV', $item['view_pv']];
                $rows[] = [self::t($section), $label . ' ' . $conv, $item['conversion_rate']];
            }
        }

        return $rows;
    }

    private static function t(string $key): string
    {
        return (string) lang('analytics.' . $key);
    }

    /**
     * v10 `detectPdfFontSpec()`：中日韩用 Adobe 内置 CID 字体（阅读器自带，不嵌入），其余语言 Helvetica。
     *
     * @return array{composite: bool, base_font?: string, encoding?: string, registry?: string, ordering?: string, supplement?: int}
     */
    private static function fontSpec(string $langSet): array
    {
        $cjk = [
            'zh-Hans' => ['base_font' => 'STSong-Light', 'encoding' => 'UniGB-UCS2-H', 'registry' => 'Adobe', 'ordering' => 'GB1', 'supplement' => 2],
            'zh-Hant' => ['base_font' => 'MSung-Light', 'encoding' => 'UniCNS-UCS2-H', 'registry' => 'Adobe', 'ordering' => 'CNS1', 'supplement' => 0],
            'ja'      => ['base_font' => 'HeiseiKakuGo-W5', 'encoding' => 'UniJIS-UCS2-H', 'registry' => 'Adobe', 'ordering' => 'Japan1', 'supplement' => 2],
            'ko'      => ['base_font' => 'HYGoThic-Medium', 'encoding' => 'UniKS-UCS2-H', 'registry' => 'Adobe', 'ordering' => 'Korea1', 'supplement' => 2],
        ];
        if (isset($cjk[$langSet])) {
            return ['composite' => true] + $cjk[$langSet];
        }
        // v10：未识别的语言按简体中文
        if (in_array($langSet, ['en', 'de', 'es', 'fr', 'pt'], true)) {
            return ['composite' => false];
        }

        return ['composite' => true] + $cjk['zh-Hans'];
    }

    /**
     * v10 `simplePdfFromLines()` 逐段移植。
     *
     * @param list<string>                                                                                                                  $lines
     * @param array{composite: bool, base_font?: string, encoding?: string, registry?: string, ordering?: string, supplement?: int} $font
     */
    private static function simplePdf(array $lines, array $font): string
    {
        $chunks = array_chunk($lines, 50) ?: [[]];

        // 对象编号：1=Catalog 2=Pages 3=Font（复合字体时 4=下级 CIDFont），之后每页一对 page/content
        $fontObj = 3;
        $next    = $font['composite'] ? 5 : 4;
        $objects = [];
        $pages   = [];
        foreach ($chunks as $chunk) {
            $pageObj    = $next++;
            $contentObj = $next++;
            $pages[]    = $pageObj;

            $content = "BT\n/F1 11 Tf\n40 800 Td\n14 TL\n";
            foreach ($chunk as $line) {
                $content .= self::pdfText($line, $font['composite']) . " Tj\nT*\n";
            }
            $content .= "ET\n";

            $objects[$pageObj]    = $pageObj . " 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 " . $fontObj . ' 0 R >> >> /Contents ' . $contentObj . " 0 R >>\nendobj\n";
            $objects[$contentObj] = $contentObj . " 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream\nendobj\n";
        }

        $kids       = implode(' ', array_map(static fn (int $n): string => $n . ' 0 R', $pages));
        $objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $objects[2] = "2 0 obj\n<< /Type /Pages /Count " . count($pages) . ' /Kids [' . $kids . "] >>\nendobj\n";
        if ($font['composite']) {
            $objects[$fontObj] = $fontObj . " 0 obj\n<< /Type /Font /Subtype /Type0 /BaseFont /" . ($font['base_font'] ?? '') . ' /Encoding /' . ($font['encoding'] ?? '') . " /DescendantFonts [4 0 R] >>\nendobj\n";
            $objects[4]        = "4 0 obj\n<< /Type /Font /Subtype /CIDFontType0 /BaseFont /" . ($font['base_font'] ?? '') . ' /CIDSystemInfo << /Registry (' . ($font['registry'] ?? '') . ') /Ordering (' . ($font['ordering'] ?? '') . ') /Supplement ' . (int) ($font['supplement'] ?? 0) . " >> /DW 1000 >>\nendobj\n";
        } else {
            $objects[$fontObj] = $fontObj . " 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
        }
        ksort($objects);

        $pdf     = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $obj) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $obj;
        }
        $count = count($objects);
        $xref  = strlen($pdf);
        $pdf .= "xref\n0 " . ($count + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        return $pdf . "trailer\n<< /Size " . ($count + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
    }

    /** v10 `pdfTextLine()`：复合字体写 UTF-16BE 十六进制串，Helvetica 写转义后的字面串。 */
    private static function pdfText(string $line, bool $composite): string
    {
        if ($composite) {
            return '<FEFF' . strtoupper(bin2hex((string) mb_convert_encoding($line, 'UTF-16BE', 'UTF-8'))) . '>';
        }

        return '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line) . ')';
    }
}
