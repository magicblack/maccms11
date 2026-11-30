<?php

declare(strict_types=1);

namespace app\common\util;

use RuntimeException;
use XMLReader;
use XMLWriter;
use ZipArchive;

/**
 * 批量导出 / 导入的表格文件读写。
 * 纯静态、无状态、不含任何内容域逻辑：CSV 读写、XLSX 读写、列过滤、CSV 公式注入的转义与还原。
 *
 * 读写行为照 v10，另做安全与健壮性收紧（类别「安全」）：
 * - **XLSX 读取**：用 `XMLReader` 流式解析，**不替换实体**（`SUBST_ENTITIES=false`）、带 `LIBXML_NONET`；工作表与共享字符串的解压后大小先查
 *   `ZipArchive::statName()` 再读，超过 {@see self::XLSX_MAX_PART_BYTES} 直接拒绝（防 zip 炸弹）；列数、行数都有上限。
 * - **CSV 公式注入**：导出时以 `= + - @ TAB CR` 开头（允许前面已有若干个 `'`）的字符串单元格前加一个 `'`；导入读取时对同样模式
 *   （一个或多个 `'` 后跟这些字符）的单元格去掉**一个**前导 `'`，两者互为逆运算，导出再导入数据不变。XLSX 一律按字符串类型写入，不会被当作公式，无需处理。
 * - 不落持久目录：读取直接用 PHP 上传临时文件；XLSX 导出在系统临时目录组包，输出后即删。
 *
 * 读取失败（格式不对、超限、zip 损坏）一律抛 {@see RuntimeException}，由调用方转成 422，消息只用于日志。
 */
final class BulkTableIo
{
    /** 单次导入最多处理的数据行数（v10 `MAX_IMPORT_ROWS`）。 */
    public const MAX_IMPORT_ROWS = 2000;

    /** 导入文件大小上限：20 MB（v10）。 */
    public const MAX_FILE_SIZE = 20971520;

    /** 表头列数上限（v10 表最宽约 100 列，留足余量）。 */
    public const MAX_COLUMNS = 300;

    /** XLSX 工作表 / 共享字符串解压后大小上限：50 MB。 */
    public const XLSX_MAX_PART_BYTES = 52428800;

    /** 统计「超出部分有多少行」时最多往后数多少行（防止对超大文件无限计数）。 */
    private const MAX_COUNTED_ROWS = 200000;

    /** 共享字符串个数上限。 */
    private const MAX_SHARED_STRINGS = 500000;

    private const FORMULA_PATTERN = "/^'*[=+\\-@\t\r]/";

    private const FORMULA_ESCAPED_PATTERN = "/^'+[=+\\-@\t\r]/";

    private function __construct()
    {
    }

    // ---------------------------------------------------------------------
    // 公式注入转义
    // ---------------------------------------------------------------------

    /**
     * 导出用：字符串单元格以 `= + - @ TAB CR` 开头（前面可有若干 `'`）时前加一个 `'`。非字符串原样返回。
     */
    public static function escapeFormula(mixed $value): mixed
    {
        if (is_string($value) && preg_match(self::FORMULA_PATTERN, $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * 导入用：{@see self::escapeFormula()} 的逆运算，去掉一个前导 `'`。
     */
    public static function unescapeFormula(string $value): string
    {
        if (preg_match(self::FORMULA_ESCAPED_PATTERN, $value) === 1) {
            return substr($value, 1);
        }

        return $value;
    }

    // ---------------------------------------------------------------------
    // 列过滤
    // ---------------------------------------------------------------------

    /**
     * 只保留 `$allowed` 里列出的键，保持行内原有顺序。
     *
     * @param array<string, mixed> $row
     * @param list<string>         $allowed
     *
     * @return array<string, mixed>
     */
    public static function filterRowKeys(array $row, array $allowed): array
    {
        return array_intersect_key($row, array_flip($allowed));
    }

    // ---------------------------------------------------------------------
    // CSV
    // ---------------------------------------------------------------------

    /**
     * 写 UTF-8 BOM（v10 同，Excel 打开不乱码）。
     *
     * @param resource     $out
     * @param list<string> $columns
     */
    public static function csvBegin($out, array $columns): void
    {
        fwrite($out, "\xEF\xBB\xBF");
        self::csvPut($out, $columns, false);
    }

    /**
     * @param resource                $out
     * @param array<int, mixed>       $values
     */
    public static function csvPut($out, array $values, bool $escapeFormula = true): void
    {
        $cells = [];
        foreach ($values as $value) {
            $value   = $escapeFormula ? self::escapeFormula($value) : $value;
            $cells[] = is_bool($value) ? (int) $value : $value;
        }

        // escape 参数显式传空串：不使用 PHP 的反斜杠转义（PHP 8.4 起默认值被弃用，且反斜杠转义会破坏往返）。
        fputcsv($out, $cells, ',', '"', '', "\n");
    }

    /**
     * 读 CSV / TXT：首行表头（去 BOM、`trim`），跳过全空行，单元格还原公式转义。
     *
     * @return array{header: list<string>, rows: list<array{0: int, 1: array<int, string>}>, ignored_rows: int}
     *         `rows` 每项是 `[文件中的行号（表头为 1）, 单元格列表]`，最多 `$limit` 项；`ignored_rows` 是其后还有多少非空行。
     */
    public static function readCsv(string $path, int $limit = self::MAX_IMPORT_ROWS): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('无法打开上传文件');
        }

        try {
            $header   = null;
            $rows     = [];
            $ignored  = 0;
            $recordNo = 0;

            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                ++$recordNo;

                if ($header === null) {
                    $first = $cells[0] ?? '';
                    if (str_starts_with((string) $first, "\xEF\xBB\xBF")) {
                        $cells[0] = substr((string) $first, 3);
                    }
                    $header = array_map(static fn ($c): string => trim((string) $c), $cells);
                    if (count($header) > self::MAX_COLUMNS) {
                        throw new RuntimeException('列数超过上限');
                    }

                    continue;
                }

                if (self::isEmptyRow($cells)) {
                    continue;
                }

                if (count($rows) >= $limit) {
                    ++$ignored;
                    if ($ignored >= self::MAX_COUNTED_ROWS) {
                        break;
                    }

                    continue;
                }

                $rows[] = [$recordNo, array_map(static fn ($c): string => self::unescapeFormula((string) $c), $cells)];
            }
        } finally {
            fclose($handle);
        }

        if ($header === null) {
            throw new RuntimeException('文件为空');
        }

        return ['header' => $header, 'rows' => $rows, 'ignored_rows' => $ignored];
    }

    // ---------------------------------------------------------------------
    // XLSX 写
    // ---------------------------------------------------------------------

    /**
     * 开始写一个 XLSX（只含一个工作表）。返回写入句柄，之后 {@see self::xlsxPut()} 逐行追加，最后 {@see self::xlsxFinish()} 收尾。
     * 所有临时文件在系统临时目录。
     *
     * @param list<string> $columns
     *
     * @return array{zip: ZipArchive, zipPath: string, sheetPath: string, writer: XMLWriter, row: int}
     */
    public static function xlsxBegin(array $columns): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('需要 zip 扩展');
        }

        $zipPath   = self::tempPath('xlsx-zip');
        $sheetPath = self::tempPath('xlsx-sheet');

        $writer = new XMLWriter();
        $writer->openUri($sheetPath);
        $writer->startDocument('1.0', 'UTF-8', 'yes');
        $writer->startElement('worksheet');
        $writer->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $writer->startElement('sheetData');

        $handle = ['zip' => new ZipArchive(), 'zipPath' => $zipPath, 'sheetPath' => $sheetPath, 'writer' => $writer, 'row' => 0];
        self::xlsxPut($handle, $columns);

        return $handle;
    }

    /**
     * @param array{zip: ZipArchive, zipPath: string, sheetPath: string, writer: XMLWriter, row: int} $handle
     * @param array<int, mixed>                                                                         $values
     */
    public static function xlsxPut(array &$handle, array $values): void
    {
        $writer = $handle['writer'];
        ++$handle['row'];

        $writer->startElement('row');
        $writer->writeAttribute('r', (string) $handle['row']);

        foreach (array_values($values) as $index => $value) {
            $text = is_bool($value) ? (string) (int) $value : (string) ($value ?? '');
            $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

            $writer->startElement('c');
            $writer->writeAttribute('r', self::columnName($index) . $handle['row']);
            $writer->writeAttribute('t', 'inlineStr');
            $writer->startElement('is');
            $writer->startElement('t');
            $writer->writeAttribute('xml:space', 'preserve');
            $writer->text($text);
            $writer->endElement();
            $writer->endElement();
            $writer->endElement();
        }

        $writer->endElement();
    }

    /**
     * 收尾并返回 XLSX 文件内容；临时文件随即删除。
     *
     * @param array{zip: ZipArchive, zipPath: string, sheetPath: string, writer: XMLWriter, row: int} $handle
     */
    public static function xlsxFinish(array $handle): string
    {
        $writer = $handle['writer'];
        $writer->endElement(); // sheetData
        $writer->endElement(); // worksheet
        $writer->endDocument();
        $writer->flush();

        $zip = $handle['zip'];
        if ($zip->open($handle['zipPath'], ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建 xlsx 临时文件');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>');
        $zip->addFile($handle['sheetPath'], 'xl/worksheets/sheet1.xml');
        $zip->close();

        $content = file_get_contents($handle['zipPath']);
        @unlink($handle['zipPath']);
        @unlink($handle['sheetPath']);

        if ($content === false) {
            throw new RuntimeException('无法读取 xlsx 临时文件');
        }

        return $content;
    }

    /**
     * 放弃一个写了一半的 XLSX（出错路径清理临时文件）。
     *
     * @param array{zip: ZipArchive, zipPath: string, sheetPath: string, writer: XMLWriter, row: int} $handle
     */
    public static function xlsxAbort(array $handle): void
    {
        @unlink($handle['zipPath']);
        @unlink($handle['sheetPath']);
    }

    // ---------------------------------------------------------------------
    // XLSX 读
    // ---------------------------------------------------------------------

    /**
     * 读 XLSX 第一个工作表，返回结构同 {@see self::readCsv()}（XLSX 单元格不做公式还原：写入按字符串类型，本来就没有转义）。
     *
     * @return array{header: list<string>, rows: list<array{0: int, 1: array<int, string>}>, ignored_rows: int}
     */
    public static function readXlsx(string $path, int $limit = self::MAX_IMPORT_ROWS): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('需要 zip 扩展');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('不是有效的 xlsx 文件');
        }

        try {
            $sheetName = self::firstSheetPart($zip);
            self::assertPartSize($zip, $sheetName);

            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                self::assertPartSize($zip, 'xl/sharedStrings.xml');
                $shared = self::readSharedStrings($path);
            }

            return self::readSheet($path, $sheetName, $shared, $limit);
        } finally {
            $zip->close();
        }
    }

    private static function assertPartSize(ZipArchive $zip, string $name): void
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            throw new RuntimeException('xlsx 缺少必要部件：' . $name);
        }
        if ((int) $stat['size'] > self::XLSX_MAX_PART_BYTES) {
            throw new RuntimeException('xlsx 部件解压后过大：' . $name);
        }
    }

    private static function firstSheetPart(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels     = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook === false || $rels === false || strlen($workbook) > 1048576 || strlen($rels) > 1048576) {
            return 'xl/worksheets/sheet1.xml';
        }

        $rid    = null;
        $reader = new XMLReader();
        $reader->XML($workbook, null, LIBXML_NONET);
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'sheet') {
                $rid = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

                break;
            }
        }
        $reader->close();

        if ($rid === null || $rid === '') {
            return 'xl/worksheets/sheet1.xml';
        }

        $target = null;
        $reader = new XMLReader();
        $reader->XML($rels, null, LIBXML_NONET);
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Relationship' && $reader->getAttribute('Id') === $rid) {
                $target = $reader->getAttribute('Target');

                break;
            }
        }
        $reader->close();

        if ($target === null || $target === '') {
            return 'xl/worksheets/sheet1.xml';
        }

        $target = ltrim($target, '/');

        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
    }

    /**
     * @return list<string>
     */
    private static function readSharedStrings(string $path): array
    {
        $reader = new XMLReader();
        if (!$reader->open('zip://' . $path . '#xl/sharedStrings.xml', null, LIBXML_NONET)) {
            throw new RuntimeException('无法读取共享字符串');
        }
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);

        $strings   = [];
        $current   = null;
        $inText    = false;
        $skipDepth = null;

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->localName;
                if ($name === 'si') {
                    $current = '';
                    if ($reader->isEmptyElement) {
                        $strings[] = '';
                        $current   = null;
                    }
                } elseif ($name === 'rPh') {
                    // 拼音注音，不属于单元格文本。
                    $skipDepth = $reader->depth;
                } elseif ($name === 't' && $current !== null && $skipDepth === null) {
                    $inText = !$reader->isEmptyElement;
                }
            } elseif (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA || $reader->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) && $inText && $current !== null) {
                $current .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $name = $reader->localName;
                if ($name === 't') {
                    $inText = false;
                } elseif ($name === 'rPh' && $skipDepth === $reader->depth) {
                    $skipDepth = null;
                } elseif ($name === 'si' && $current !== null) {
                    $strings[] = $current;
                    $current   = null;
                    if (count($strings) > self::MAX_SHARED_STRINGS) {
                        $reader->close();

                        throw new RuntimeException('共享字符串个数超过上限');
                    }
                }
            }
        }
        $reader->close();

        return $strings;
    }

    /**
     * @param list<string> $shared
     *
     * @return array{header: list<string>, rows: list<array{0: int, 1: array<int, string>}>, ignored_rows: int}
     */
    private static function readSheet(string $path, string $part, array $shared, int $limit): array
    {
        $reader = new XMLReader();
        if (!$reader->open('zip://' . $path . '#' . $part, null, LIBXML_NONET)) {
            throw new RuntimeException('无法读取工作表');
        }
        // 不替换实体：DOCTYPE 里声明的外部实体（XXE）一律不展开，引用处读到的是空文本。
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);

        $header  = null;
        $rows    = [];
        $ignored = 0;

        $cells     = [];
        $maxCol    = -1;
        $rowNo     = 0;
        $cellCol   = 0;
        $cellType  = '';
        $cellValue = null;
        $inV       = false;
        $inInlineT = false;
        $inInline  = false;

        while (@$reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $cells  = [];
                        $maxCol = -1;
                        $attr   = $reader->getAttribute('r');
                        $rowNo  = $attr !== null && ctype_digit($attr) ? (int) $attr : $rowNo + 1;

                        break;
                    case 'c':
                        $ref       = (string) $reader->getAttribute('r');
                        $cellCol   = $ref !== '' ? self::columnIndex($ref) : $maxCol + 1;
                        $cellType  = (string) $reader->getAttribute('t');
                        $cellValue = null;
                        if ($cellCol >= self::MAX_COLUMNS) {
                            throw new RuntimeException('列数超过上限');
                        }
                        if ($reader->isEmptyElement) {
                            $cellValue       = '';
                            $cells[$cellCol] = '';
                            $maxCol          = max($maxCol, $cellCol);
                        }

                        break;
                    case 'v':
                        $inV = !$reader->isEmptyElement;
                        if ($inV) {
                            $cellValue = '';
                        }

                        break;
                    case 'is':
                        $inInline  = true;
                        $cellValue = '';

                        break;
                    case 't':
                        if ($inInline) {
                            $inInlineT = !$reader->isEmptyElement;
                        }

                        break;
                }
            } elseif ($type === XMLReader::TEXT || $type === XMLReader::CDATA || $type === XMLReader::SIGNIFICANT_WHITESPACE) {
                if ($inV || $inInlineT) {
                    $cellValue .= $reader->value;
                }
            } elseif ($type === XMLReader::END_ELEMENT) {
                switch ($reader->localName) {
                    case 'v':
                        $inV = false;

                        break;
                    case 't':
                        $inInlineT = false;

                        break;
                    case 'is':
                        $inInline = false;

                        break;
                    case 'c':
                        if ($cellValue !== null) {
                            $text = $cellValue;
                            if ($cellType === 's') {
                                $text = $shared[(int) $cellValue] ?? '';
                            }
                            $cells[$cellCol] = $text;
                            $maxCol          = max($maxCol, $cellCol);
                        }

                        break;
                    case 'row':
                        $line = $maxCol < 0 ? [] : array_replace(array_fill(0, $maxCol + 1, ''), $cells);

                        if ($header === null) {
                            if ($maxCol >= 0) {
                                $header = array_values(array_map(static fn ($c): string => trim((string) $c), $line));
                                if (count($header) > self::MAX_COLUMNS) {
                                    $reader->close();

                                    throw new RuntimeException('列数超过上限');
                                }
                            }

                            break;
                        }

                        if (self::isEmptyRow($line)) {
                            break;
                        }

                        if (count($rows) >= $limit) {
                            ++$ignored;
                            if ($ignored >= self::MAX_COUNTED_ROWS) {
                                $reader->close();

                                return ['header' => $header, 'rows' => $rows, 'ignored_rows' => $ignored];
                            }

                            break;
                        }

                        $rows[] = [$rowNo, $line];

                        break;
                }
            }
        }
        $reader->close();

        if ($header === null) {
            throw new RuntimeException('文件为空');
        }

        return ['header' => $header, 'rows' => $rows, 'ignored_rows' => $ignored];
    }

    // ---------------------------------------------------------------------
    // 内部工具
    // ---------------------------------------------------------------------

    /**
     * @param array<int, mixed> $cells
     */
    private static function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /** 0 → A，25 → Z，26 → AA。 */
    public static function columnName(int $index): string
    {
        $name = '';
        ++$index;
        while ($index > 0) {
            $mod   = ($index - 1) % 26;
            $name  = chr(65 + $mod) . $name;
            $index = intdiv($index - 1, 26);
        }

        return $name;
    }

    /** 单元格引用（`AB12`）里的列字母 → 0 起的列号。 */
    private static function columnIndex(string $ref): int
    {
        $letters = (string) preg_replace('/[^A-Za-z]/', '', $ref);
        $n       = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return max(0, $n - 1);
    }

    private static function tempPath(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cmsai-' . $prefix . '-');
        if ($path === false) {
            throw new RuntimeException('无法创建临时文件');
        }

        return $path;
    }
}
