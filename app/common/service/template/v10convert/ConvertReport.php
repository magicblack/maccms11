<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

/**
 * 转换报告：每个输入文件一节，逐条记录「已转换 / 部分转换 / 未转换」的标签、行号与手改建议。
 */
final class ConvertReport
{
    public const CONVERTED   = 'converted';
    public const PARTIAL     = 'partial';
    public const UNCONVERTED = 'unconverted';

    /** 「未转换」条目的种类：`{php}` 块（含 `<?php`）与其它。验收第 4 条只允许前者。 */
    public const KIND_PHP   = 'php';
    public const KIND_OTHER = 'other';

    /** @var array<string, list<array{line: int, status: string, kind: string, tag: string, note: string, guide: list<string>, snippet: ?string}>> */
    private array $files = [];

    /** @var array<string, int> 每个文件的已转换标签数 */
    private array $convertedCount = [];

    /** @var list<string> 包级别的说明（被跳过的文件、移动的目录等） */
    private array $packNotes = [];

    public function file(string $relPath): void
    {
        $this->files[$relPath]          ??= [];
        $this->convertedCount[$relPath] ??= 0;
    }

    public function converted(string $relPath): void
    {
        $this->file($relPath);
        $this->convertedCount[$relPath]++;
    }

    /**
     * @param list<string> $guide   手改指引：「未转换」项一律要给，{@see V10ManualGuide}
     * @param ?string      $snippet 可直接替换这一处注释的 Twig 片段（只有认得出的 v10 默认模板原文才有）
     */
    public function add(string $relPath, int $line, string $status, string $tag, string $note, string $kind = self::KIND_OTHER, array $guide = [], ?string $snippet = null): void
    {
        $this->file($relPath);
        $tag = preg_replace('/\s+/', ' ', trim($tag)) ?? $tag;
        if (mb_strlen($tag) > 160) {
            $tag = mb_substr($tag, 0, 160) . '…';
        }
        $this->files[$relPath][] = ['line' => $line, 'status' => $status, 'kind' => $kind, 'tag' => $tag, 'note' => $note, 'guide' => $guide, 'snippet' => $snippet];
    }

    public function packNote(string $note): void
    {
        $this->packNotes[] = $note;
    }

    /**
     * @return list<array{file: string, line: int, status: string, kind: string, tag: string, note: string, guide: list<string>, snippet: ?string}>
     */
    public function entries(?string $status = null): array
    {
        $out = [];
        foreach ($this->files as $file => $items) {
            foreach ($items as $item) {
                if ($status === null || $item['status'] === $status) {
                    $out[] = ['file' => $file] + $item;
                }
            }
        }

        return $out;
    }

    /**
     * @return array{files: int, converted: int, partial: int, unconverted: int, php_blocks: int}
     */
    public function summary(): array
    {
        $partial     = count($this->entries(self::PARTIAL));
        $unconverted = $this->entries(self::UNCONVERTED);
        $php         = count(array_filter($unconverted, static fn (array $e): bool => $e['kind'] === self::KIND_PHP));

        return [
            'files'       => count($this->files),
            'converted'   => array_sum($this->convertedCount),
            'partial'     => $partial,
            'unconverted' => count($unconverted),
            'php_blocks'  => $php,
        ];
    }

    public function summaryLine(): string
    {
        $s = $this->summary();

        return sprintf('files=%d converted=%d partial=%d unconverted=%d php_blocks=%d', $s['files'], $s['converted'], $s['partial'], $s['unconverted'], $s['php_blocks']);
    }

    public function toMarkdown(): string
    {
        $labels = [self::CONVERTED => '已转换', self::PARTIAL => '部分转换', self::UNCONVERTED => '未转换'];
        $s      = $this->summary();
        $md     = "# v10 模板转换报告\n\n";
        $md .= sprintf("- 文件 %d 个；已转换标签 %d 处；部分转换 %d 处；未转换 %d 处（其中 `{php}` 块 %d 处）\n", $s['files'], $s['converted'], $s['partial'], $s['unconverted'], $s['php_blocks']);
        $md .= "- `{php}` 块不会执行（v11 主题禁止运行任意 PHP），已原样注释在 `{# v10-php … #}` 里；需要的逻辑请改用 Twig 写法或模板变量。\n";
        $md .= "- 每个文件的表格后面有「手改指引」：逐处给出对应的 Twig 写法与 v11 变量；带「替代片段」的可以直接替换转换结果里那一处注释。\n";
        foreach ($this->packNotes as $note) {
            $md .= '- ' . $note . "\n";
        }
        ksort($this->files);
        foreach ($this->files as $file => $items) {
            $md .= "\n## " . $file . "\n\n";
            $md .= sprintf("已转换 %d 处", $this->convertedCount[$file] ?? 0);
            if ($items === []) {
                $md .= "，无需手改。\n";
                continue;
            }
            $md .= "。\n\n| 行 | 结果 | 标签 | 说明 / 手改建议 |\n|---|---|---|---|\n";
            usort($items, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
            foreach ($items as $item) {
                $md .= sprintf(
                    "| %d | %s | `%s` | %s |\n",
                    $item['line'],
                    $labels[$item['status']],
                    str_replace(['|', '`'], ['\\|', "'"], $item['tag']),
                    str_replace('|', '\\|', $item['note']),
                );
            }
            $md .= self::guideMarkdown($items);
        }

        return $md;
    }

    /**
     * @param list<array{line: int, status: string, kind: string, tag: string, note: string, guide: list<string>, snippet: ?string}> $items
     */
    private static function guideMarkdown(array $items): string
    {
        $md = '';
        foreach ($items as $item) {
            if ($item['guide'] === [] && $item['snippet'] === null) {
                continue;
            }
            $md .= "\n**第 " . $item['line'] . " 行手改指引**\n\n";
            foreach ($item['guide'] as $hint) {
                $md .= '- ' . $hint . "\n";
            }
            if ($item['snippet'] !== null) {
                $md .= "\n替代片段（替换这一处的 `{# v10-php … #}` 注释）：\n\n`twig\n" . rtrim($item['snippet']) . "\n`\n";
            }
        }

        return $md === '' ? '' : "\n### 手改指引\n" . $md;
    }
}
