<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 收集 kit 组件文件，供 `TemplatePackageService::publishFiles` 一次写入。
 */
final class PageBuilderKitSync
{
    public function __construct(
        private readonly PageBuilderKitCatalog $catalog,
        private readonly PageBuilderComponentPeers $peers = new PageBuilderComponentPeers(),
    ) {
    }

    /**
     * @param array<string, mixed> $page homepage / route page（含 regions 与嵌套 slots）
     *
     * @return array<string, string>
     */
    public function collectFilesForPage(array $page): array
    {
        return $this->collectFilesForBlocks($this->enumerateBlocksFromPage($page));
    }

    /**
     * v10 `syncToTheme($dir, true)`：manifest 内全部组件 + `_shared`。
     *
     * @return array<string, string>
     */
    public function collectAllKitFiles(): array
    {
        $dirs   = array_keys($this->catalog->discoverComponentDirs());
        $blocks = [];
        foreach ($dirs as $compId) {
            $blocks[] = ['enabled' => true, 'component' => $compId];
        }

        return $this->collectFilesForBlocks($blocks);
    }

    /**
     * @param array<mixed> $blocks 允许混入非数组项（运行期跳过）
     *
     * @return array<string, string> relpath => bytes
     */
    public function collectFilesForBlocks(array $blocks): array
    {
        $rootIds = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (isset($block['enabled']) && $block['enabled'] === false) {
                continue;
            }
            $comp = (string) ($block['component'] ?? '');
            if ($comp !== '') {
                $rootIds[] = $comp;
            }
        }

        $dirs    = $this->catalog->discoverComponentDirs();
        $relRoot = PageBuilderKitPaths::themeComponentsRel();
        $files   = [];
        foreach ($this->peers->expandIds($rootIds, $dirs) as $compId) {
            if (!isset($dirs[$compId])) {
                continue;
            }
            $files = array_merge($files, $this->readTree($dirs[$compId], $relRoot . '/' . $compId));
        }

        $shared = PageBuilderKitPaths::kitRoot() . '/shared';
        if (is_dir($shared)) {
            $files = array_merge($files, $this->readTree($shared, $relRoot . '/_shared'));
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<array<mixed>>
     */
    public function enumerateBlocksFromPage(array $page): array
    {
        $out     = [];
        $regions = $page['regions'] ?? null;
        if (is_array($regions)) {
            foreach ($regions as $list) {
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $block) {
                    $this->appendBlockTree($block, $out);
                }
            }
        }
        if (isset($page['blocks']) && is_array($page['blocks'])) {
            foreach ($page['blocks'] as $block) {
                $this->appendBlockTree($block, $out);
            }
        }

        return $out;
    }

    /**
     * @param list<array<mixed>> $out
     */
    private function appendBlockTree(mixed $block, array &$out): void
    {
        if (!is_array($block)) {
            return;
        }
        $out[] = $block;
        if (!isset($block['slots']) || !is_array($block['slots'])) {
            return;
        }
        foreach ($block['slots'] as $children) {
            if (!is_array($children)) {
                continue;
            }
            foreach ($children as $child) {
                $this->appendBlockTree($child, $out);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function readTree(string $srcDir, string $relDest): array
    {
        $out = [];
        if (!is_dir($srcDir)) {
            return $out;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $sub   = substr($file->getPathname(), strlen($srcDir) + 1);
            $sub   = str_replace('\\', '/', $sub);
            $bytes = file_get_contents($file->getPathname());
            if ($bytes !== false) {
                $out[$relDest . '/' . $sub] = $bytes;
            }
        }

        return $out;
    }
}
