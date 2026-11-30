<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 从 kit 组件 template.twig（及 _shared 片段）解析 `page-builder-components/*` 依赖，
 * 供编译器注入 style.css / KitSync 收集文件。
 */
final class PageBuilderComponentPeers
{
    /**
     * @param list<string>              $rootIds
     * @param array<string, string>     $componentDirs componentId => absolute kit dir
     *
     * @return list<string> 稳定排序的组件 id（含 root）
     */
    public function expandIds(array $rootIds, array $componentDirs): array
    {
        /** @var array<string, true> $done */
        $done    = [];
        $pending = [];
        foreach ($rootIds as $id) {
            $id = (string) $id;
            if ($id === '' || $id === '_shared') {
                continue;
            }
            if (!isset($done[$id])) {
                $pending[] = $id;
            }
        }

        $visitedShared = [];

        while ($pending !== []) {
            $id = array_shift($pending);
            if ($id === '' || isset($done[$id])) {
                continue;
            }
            $done[$id] = true;

            $tpl = isset($componentDirs[$id]) ? $componentDirs[$id] . '/template.twig' : '';
            if ($tpl !== '' && is_file($tpl)) {
                $this->ingestTwig((string) file_get_contents($tpl), $componentDirs, $done, $pending, $visitedShared);
            }
        }

        $ids = array_keys($done);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @return list<string>
     */
    public function idsFromTwigContent(string $content): array
    {
        $peers = [];
        if (preg_match_all('#page-builder-components/([a-z0-9_]+)/#', $content, $matches) < 1) {
            return [];
        }
        foreach ($matches[1] as $id) {
            if ($id === '_shared') {
                continue;
            }
            $peers[$id] = true;
        }

        return array_keys($peers);
    }

    /**
     * @param array<string, string> $componentDirs
     * @param array<string, true>   $done
     * @param list<string>          $pending
     * @param array<string, true>   $visitedShared 已读过的 kit/shared 片段，防止互相 include 递归爆内存
     */
    private function ingestTwig(string $content, array $componentDirs, array &$done, array &$pending, array &$visitedShared): void
    {
        foreach ($this->idsFromTwigContent($content) as $peer) {
            if (!isset($done[$peer])) {
                $pending[] = $peer;
            }
        }

        if (preg_match_all('#page-builder-components/_shared/([a-z0-9_.-]+)\.twig#', $content, $sharedMatches) < 1) {
            return;
        }

        $sharedRoot = PageBuilderKitPaths::kitRoot() . '/shared';
        foreach ($sharedMatches[1] as $name) {
            $path = $sharedRoot . '/' . $name . '.twig';
            if (!is_file($path)) {
                continue;
            }
            $key = realpath($path) ?: $path;
            if (isset($visitedShared[$key])) {
                continue;
            }
            $visitedShared[$key] = true;
            $this->ingestTwig((string) file_get_contents($path), $componentDirs, $done, $pending, $visitedShared);
        }
    }
}
