<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Config;

/**
 * 分类名称模糊匹配（移植 v10 `ResourceHub::fuzzyMatchType()`，对齐总表 P2-6 的
 * 命名；本包只供采集「自动绑定」使用，接收端复用留给 P2-6）。
 *
 * 匹配优先级（与 v10 逐轮一致）：
 * 1. 去后缀精确匹配——后缀 `片/劇/剧/类/類`，远端名与本站名各自去掉（只去一个、
 *    且名称长度必须大于后缀长度）后相等，或一方去后缀后等于另一方原名；
 * 2. 同义词匹配——同义词表（`'标准名' => [同义词...]`）里，远端名（或其去后缀形式）
 *    与本站名（或其去后缀形式）同属一个词组。表的来源：`collect.type_synonyms` 非空时用它整表替换
 *    ，
 *    空串时用内置的 `config/type_synonyms.php`（= v10 出厂表）；
 * 3. 包含匹配（最弱）——短边 >= 3 个字符且短边/长边 >= 60%，一方包含另一方；
 *    原名与去后缀形式各比一次。
 * 每一轮都先于下一轮扫完整个本站分类列表，同一轮内取列表里最先命中者。
 */
final class TypeMatchService
{
    /** @var array<int, string> */
    private const SUFFIXES = ['片', '劇', '剧', '类', '類'];

    /**
     * @param array<string, array<int, string>>|null $synonyms 注入用（测试）；null 时按类文档读 `collect.type_synonyms` 或内置表
     */
    public function __construct(
        private readonly ?array $synonyms = null,
        private readonly ?ConfigService $configService = null,
    ) {
    }

    /**
     * `collect.type_synonyms` 的文本 → 同义词表。每行 `标准名=同义词1,同义词2`；空行、没有 `=`、标准名为空的行跳过。
     *
     * @return array<string, array<int, string>>
     */
    public static function parseSynonyms(string $text): array
    {
        $table = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $parts = explode('=', $line, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '') {
                continue;
            }
            $words                  = array_values(array_filter(array_map('trim', explode(',', $parts[1])), static fn (string $w): bool => $w !== ''));
            $table[trim($parts[0])] = $words;
        }

        return $table;
    }

    /**
     * 同义词表 → `collect.type_synonyms` 的文本（{@see parseSynonyms()} 的逆运算）。
     *
     * @param array<string, array<int, string>> $table
     */
    public static function formatSynonyms(array $table): string
    {
        $lines = [];
        foreach ($table as $standard => $words) {
            $lines[] = $standard . '=' . implode(',', $words);
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function synonymTable(): array
    {
        if ($this->synonyms !== null) {
            return $this->synonyms;
        }
        $configured = $this->configService !== null ? (string) $this->configService->get('collect')['type_synonyms'] : '';
        if (trim($configured) !== '') {
            return self::parseSynonyms($configured);
        }

        return (array) Config::get('type_synonyms', []);
    }

    /**
     * @param array<int, array{id: int, name: string}> $localTypes 按优先顺序排列的本站分类
     *
     * @return int 命中的本站 type id；未命中为 0
     */
    public function fuzzyMatch(string $remoteName, array $localTypes): int
    {
        $remoteName = trim($remoteName);
        if ($remoteName === '') {
            return 0;
        }

        $remoteStripped = $this->stripSuffix($remoteName);
        $synonyms       = $this->synonymTable();

        // 第一轮：去后缀精确匹配（强规则）
        foreach ($localTypes as $local) {
            $localName     = $local['name'];
            $localStripped = $this->stripSuffix($localName);

            if ($remoteStripped === $localStripped && $remoteStripped !== '') {
                return $local['id'];
            }
            if ($remoteStripped === $localName || $remoteName === $localStripped) {
                return $local['id'];
            }
        }

        // 第二轮：同义词匹配（中等规则）
        foreach ($localTypes as $local) {
            $localName     = $local['name'];
            $localStripped = $this->stripSuffix($localName);

            foreach ($synonyms as $key => $values) {
                $allNames = array_merge([(string) $key], array_map('strval', (array) $values));
                $remoteIn = in_array($remoteName, $allNames, true) || in_array($remoteStripped, $allNames, true);
                $localIn  = in_array($localName, $allNames, true)  || in_array($localStripped, $allNames, true);
                if ($remoteIn && $localIn) {
                    return $local['id'];
                }
            }
        }

        // 第三轮：包含匹配（最弱规则，收紧条件）
        foreach ($localTypes as $local) {
            $localName = $local['name'];
            if ($this->containsMatch($remoteName, $localName)) {
                return $local['id'];
            }

            if ($this->containsMatch($remoteStripped, $this->stripSuffix($localName))) {
                return $local['id'];
            }
        }

        return 0;
    }

    private function stripSuffix(string $name): string
    {
        foreach (self::SUFFIXES as $suffix) {
            $suffixLen = mb_strlen($suffix);
            if (mb_substr($name, -$suffixLen) === $suffix && mb_strlen($name) > $suffixLen) {
                return mb_substr($name, 0, -$suffixLen);
            }
        }

        return $name;
    }

    /**
     * 短边 >= 3 个字符、短边/长边 >= 60%，且一方包含另一方。
     */
    private function containsMatch(string $a, string $b): bool
    {
        $lenA = mb_strlen($a);
        $lenB = mb_strlen($b);
        if ($lenA < 3 || $lenB < 3) {
            return false;
        }

        if (min($lenA, $lenB) / max($lenA, $lenB) < 0.6) {
            return false;
        }

        return mb_strpos($a, $b) !== false || mb_strpos($b, $a) !== false;
    }
}
