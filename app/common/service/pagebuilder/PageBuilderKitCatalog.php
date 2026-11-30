<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 扫描 `page-builder-kit/` 并生成 admin-ui / OpenAPI 用的 catalog。
 */
final class PageBuilderKitCatalog
{
    /** @var array<string, string>|null componentId => absolute dir */
    private static ?array $discoveredDirsCache = null;

    private static ?string $discoveredDirsCacheKey = null;

    /**
     * @return array{version: int, items: list<array<string, mixed>>}
     */
    public function build(): array
    {
        $version  = 1;
        $manifest = $this->readManifest();
        if (isset($manifest['version'])) {
            $version = (int) $manifest['version'];
        }

        $items = [];
        foreach ($this->discoverComponentDirs() as $id => $dir) {
            $meta = $this->readComponentJson($dir);
            if ($meta === null) {
                continue;
            }
            $items[] = $this->mapKitItem($id, $meta);
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));

        return ['version' => $version, 'items' => $items];
    }

    /**
     * @return array<string, string> componentId => absolute dir
     */
    public function discoverComponentDirs(): array
    {
        $cacheKey = $this->discoveryCacheKey();
        if (self::$discoveredDirsCache !== null && self::$discoveredDirsCacheKey === $cacheKey) {
            return self::$discoveredDirsCache;
        }

        $root = PageBuilderKitPaths::componentsRoot();
        if (!is_dir($root)) {
            self::$discoveredDirsCache    = [];
            self::$discoveredDirsCacheKey = $cacheKey;

            return [];
        }

        $out      = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getFilename() !== 'component.json') {
                continue;
            }
            $dir  = dirname($file->getPathname());
            $json = $this->readComponentJson($dir);
            if ($json === null) {
                continue;
            }
            $id = (string) ($json['id'] ?? basename($dir));
            if ($id === '' || !preg_match('/^[a-z0-9_-]+$/i', $id)) {
                continue;
            }
            $out[$id] = $dir;
        }

        self::$discoveredDirsCache    = $out;
        self::$discoveredDirsCacheKey = $cacheKey;

        return $out;
    }

    private function discoveryCacheKey(): string
    {
        $manifest = PageBuilderKitPaths::manifestFile();
        $mtime    = is_file($manifest) ? (string) filemtime($manifest) : '0';

        return PageBuilderKitPaths::componentsRoot() . ':' . $mtime;
    }

    /**
     * @return array<mixed> component.json 的 props 节（结构未校验）
     */
    public function componentPropsSchema(string $componentId): array
    {
        $dirs = $this->discoverComponentDirs();
        if (!isset($dirs[$componentId])) {
            return [];
        }
        $meta = $this->readComponentJson($dirs[$componentId]);

        return is_array($meta['props'] ?? null) ? $meta['props'] : [];
    }

    /**
     * component.json `peer_styles`（如 shared/css/comment.css）→ `_shared/css/comment.css` 相对路径。
     *
     * @param list<string> $componentIds
     *
     * @return list<string>
     */
    public function peerStyleAssetsForComponents(array $componentIds): array
    {
        $seen = [];
        $dirs = $this->discoverComponentDirs();
        foreach ($componentIds as $id) {
            $id = (string) $id;
            if ($id === '' || !isset($dirs[$id])) {
                continue;
            }
            $meta = $this->readComponentJson($dirs[$id]);
            if ($meta === null) {
                continue;
            }
            $list = $meta['peer_styles'] ?? [];
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $entry) {
                if (!is_string($entry) || $entry === '') {
                    continue;
                }
                if (!preg_match('#^shared/(css|js)/[a-z0-9_.-]+\\.(css|js)$#i', $entry)) {
                    continue;
                }
                $seen[substr($entry, strlen('shared/'))] = true;
            }
        }
        $paths = array_keys($seen);
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readComponentJson(string $dir): ?array
    {
        $file = $dir . '/component.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $json = json_decode($raw, true);

        return is_array($json) ? $json : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(): array
    {
        $file = PageBuilderKitPaths::manifestFile();
        if (!is_file($file)) {
            return [];
        }
        $json = json_decode((string) file_get_contents($file), true);

        return is_array($json) ? $json : [];
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function mapKitItem(string $id, array $meta): array
    {
        $category = (string) ($meta['category'] ?? 'other');
        $labelKey = (string) ($meta['label_key'] ?? '');
        $name     = $labelKey !== '' ? lang($labelKey) : $id;
        if ($name === $labelKey) {
            $name = $id;
        }

        $propsSchema = [];
        foreach ((array) ($meta['props'] ?? []) as $pKey => $pDef) {
            if (!is_string($pKey) || !is_array($pDef)) {
                continue;
            }
            if (!PageBuilderPropSchema::shouldExposeProp($id, $pKey, $pDef)) {
                continue;
            }
            $propsSchema[$pKey] = PageBuilderPropSchema::fieldSchema($id, $pKey, $pDef);
        }
        $propsSchema = PageBuilderPropSchema::appendCoverRatioFields($propsSchema);

        $context   = is_array($meta['context'] ?? null) ? $meta['context'] : [];
        $pageTypes = [];
        foreach ((array) ($context['pageTypes'] ?? []) as $pt) {
            if (is_string($pt) && $pt !== '') {
                $pageTypes[] = $pt;
            }
        }
        $requires = [];
        foreach ((array) ($context['requires'] ?? []) as $req) {
            if (is_string($req) && $req !== '') {
                $requires[] = $req;
            }
        }

        return [
            'id'             => $id,
            'name'           => $name,
            'category'       => $category,
            'kind'           => (string) ($meta['kind'] ?? ''),
            'palette'        => !isset($meta['palette']) || $meta['palette'] !== false,
            'palette_inject' => !empty($meta['palette_inject']),
            'page_types'     => $pageTypes,
            'requires'       => $requires,
            'props_schema'   => $propsSchema,
        ];
    }
}
