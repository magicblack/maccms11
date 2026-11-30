<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\StatusPageText;
use think\Lang;

final class LabelPageService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly TypeService $typeService,
        private readonly VodPublicService $vodPublicService,
        private readonly ThemeDisplayConfigService $themeDisplayConfigService,
        private readonly Lang $langPack,
    ) {
    }

    /** @return array<string, mixed> */
    public function page(string $file, string $lang, string $traceId): array
    {
        $config     = $this->configService->get('lang');
        $default    = (string) $config['default'];
        $enabled    = (array) $config['enabled'];
        $base       = '/label/' . $file;
        $alternates = [];
        foreach ($enabled as $alternate) {
            $alternates[] = ['lang' => $alternate, 'href' => $alternate === $default ? $base : '/' . $alternate . $base];
        }
        return [
            'site'       => ['name' => (string) $this->configService->get('site')['name'], 'default_lang' => $default, 'enabled_langs' => $enabled],
            'lang'       => $lang,
            'page'       => ['canonical' => $lang === $default ? $base : '/' . $lang . $base, 'alternates' => $alternates],
            'trace_id'   => $traceId,
            'categories' => $this->typeService->publicTree(null, $lang),
        ];
    }

    /** @return array{data: array<string, mixed>, tags: array<int, string>} */
    public function rank(string $lang, string $identity, string $traceId): array
    {
        $config    = $this->themeDisplayConfigService->getPublic()['rank'] ?? [];
        $selection = trim((string) ($config['hid'] ?? ''));
        if ($selection === '') {
            $selection = trim((string) ($config['id'] ?? ''));
        }
        // ：当前访客没有列表权限的分类直接跳过（不出这一栏、不取它的条目），用后面有权限的分类补足 6 个；
        // 否则一个分类 403 整页跟着 403（v10 各栏由前端分别取，取不到只影响那一栏）。
        $types = [];
        if ($selection === '' || $selection === 'parent') {
            foreach ($this->typeService->publicTree(1, $lang) as $row) {
                if ($this->vodPublicService->canListType((int) $row['id'], $identity)) {
                    $types[] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'en' => (string) $row['en']];
                }
            }
        } else {
            $ids = array_map('intval', explode(',', $selection));
            foreach ($ids as $id) {
                $row = $this->typeService->publicById($id, $lang);
                if ($row !== null && (int) $row['mid'] === 1 && $this->vodPublicService->canListType($id, $identity)) {
                    $types[] = ['id' => $id, 'name' => (string) $row['name'], 'en' => (string) $row['en']];
                }
            }
        }
        $types   = array_slice($types, 0, 6);
        $allSite = $types === [];
        if ($allSite) {
            // ：全站兜底行的名称按页面语言取（模板原样输出 name）
            $types[] = ['id' => 0, 'name' => StatusPageText::inLang($this->langPack, $lang, static fn (): string => (string) lang('web.all_site')), 'en' => ''];
        }
        $num   = max(1, min(50, (int) ($config['num'] ?? 6)));
        $title = trim((string) ($config['title'] ?? ''));
        $rows  = [];
        $tags  = [];
        foreach (['week' => 'hits_week', 'month' => 'hits_month', 'all' => 'hits'] as $tab => $order) {
            foreach ($types as $type) {
                $query   = ['order' => $order, 'page' => 1, 'per_page' => $num];
                $content = $type['id'] > 0
                    ? $this->typeService->contentList($type['id'], 1, $query, $lang, $identity)
                    : $this->vodPublicService->list($query, $lang, $identity);
                $rows[$tab][] = ['type' => $type, 'items' => $content['items'] ?? []];
                if ($type['id'] > 0) {
                    $tags[] = PageCacheInvalidator::categoryTag('vod', $type['id']);
                }
            }
        }
        return ['data' => array_merge($this->page('rank', $lang, $traceId), [
            'rank_types' => $types, 'rank_num' => $num, 'rank_title' => $title === '' ? '排行榜' : $title,
            'rank_rows'  => $rows, 'rank_all_site' => $allSite,
        ]), 'tags' => array_values(array_unique($tags))];
    }
}
