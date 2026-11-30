<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\LabelPageService;
use app\common\service\PageCacheService;
use app\common\service\ThemeAdsService;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use think\App;
use think\exception\HttpException;
use think\Response;

final class Label extends BaseController
{
    public function __construct(
        App $app,
        private readonly LabelPageService $labelPageService,
        private readonly TypeService $typeService,
        private readonly PageCacheService $pageCacheService,
        private readonly UserAuthService $userAuthService,
        private readonly VodPublicService $vodPublicService,
        private readonly ThemeAdsService $themeAdsService,
    ) {
        parent::__construct($app);
    }

    public function rank(string $lang = ''): Response
    {
        return $this->renderPage('rank', $lang, true);
    }

    public function show(string $file, string $lang = ''): Response
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,60}\z/', $file) !== 1) {
            throw new HttpException(404);
        }
        return $this->renderPage($file, $lang, false);
    }

    private function renderPage(string $file, string $lang, bool $rank): Response
    {
        if ($lang !== '' && !in_array($lang, $this->typeService->allowedLangs(), true)) {
            throw new HttpException(404);
        }
        $activeLang = $lang === '' ? $this->typeService->defaultLang() : $lang;
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $pack       = is_string($this->request->activeTemplatePack ?? null) ? (string) $this->request->activeTemplatePack : '';
        $luluRank   = $rank && $pack === 'lulu';
        // 有宫格广告卡时：20 条视频 + 4 张广告卡 = 24 格；无广告时每页 24 条。都能被 2/3/4/6 列整除。
        $luluPerPage = $luluRank ? ($this->hasRankGridAds() ? 20 : 24) : 0;
        if ($luluPerPage > 0) {
            $this->request->withGet(array_merge($this->request->get(), ['per_page' => (string) $luluPerPage]));
        }
        // 缓存键带 page / per_page，避免各页或 20/24 切换后共用一份 HTML。
        $allowedQueryKeys = $luluRank ? ['page', 'per_page'] : [];
        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/label/' . $file,
            'category',
            $allowedQueryKeys,
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($file, $activeLang, $identity, $rank, $luluRank, $luluPerPage): array {
                if (!$rank && !ThemeRenderer::templateExists($this->app, 'label/' . $file)) {
                    throw new HttpException(404);
                }
                try {
                    if ($luluRank) {
                        $pageNum = (int) ($this->request->get('page') ?? 1);
                        if ($pageNum < 1) {
                            $pageNum = 1;
                        }
                        $perPage = $luluPerPage;
                        $data    = $this->labelPageService->page($file, $activeLang, (string) $this->request->traceId);
                        $list    = $this->vodPublicService->list(
                            ['order' => 'hits', 'page' => $pageNum, 'per_page' => $perPage],
                            $activeLang,
                            $identity,
                        );
                        $data['items']         = $this->attachTypeNames($list['items'], $activeLang);
                        $data['rank_total']    = (int) $list['total'];
                        $data['rank_page']     = (int) $list['page'];
                        $data['rank_per_page'] = (int) $list['per_page'];

                        return ['response' => ThemeRenderer::render($this->app, 'label/' . $file, $data, false), 'tags' => []];
                    }
                    $result = $rank
                        ? $this->labelPageService->rank($activeLang, $identity, (string) $this->request->traceId)
                        : ['data' => $this->labelPageService->page($file, $activeLang, (string) $this->request->traceId), 'tags' => []];
                } catch (ApiException $exception) {
                    throw new HttpException($exception->code()->httpStatus());
                }
                return ['response' => ThemeRenderer::render($this->app, 'label/' . $file, $result['data'], !$rank), 'tags' => $result['tags']];
            },
        );
    }

    /** icon1 有图且有链接时，宫格会插入 4 张广告卡，此时每页改取 20 条视频。 */
    private function hasRankGridAds(): bool
    {
        if (!$this->themeAdsService->visible()) {
            return false;
        }
        foreach ($this->themeAdsService->slotRows('icon1') as $row) {
            $href = trim((string) ($row['url'] ?? $row['link'] ?? ''));
            $img  = trim((string) ($row['image'] ?? $row['image_mobile'] ?? ''));
            if ($href !== '' && $img !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function attachTypeNames(array $items, string $lang): array
    {
        $needed = [];
        foreach ($items as $item) {
            $typeId = (int) ($item['type_id'] ?? 0);
            if ($typeId > 0) {
                $needed[$typeId] = true;
            }
        }
        if ($needed === []) {
            return $items;
        }

        // 一次拉树再展平，避免按条 publicById N+1
        $names = [];
        $stack = $this->typeService->publicTree(1, $lang);
        while ($stack !== []) {
            $node = array_shift($stack);
            if (!is_array($node)) {
                continue;
            }
            $id = (int) ($node['id'] ?? 0);
            if ($id > 0 && isset($needed[$id])) {
                $names[$id] = (string) ($node['name'] ?? '');
            }
            $kids = $node['children'] ?? null;
            if (is_array($kids) && $kids !== []) {
                foreach ($kids as $kid) {
                    $stack[] = $kid;
                }
            }
        }

        foreach ($items as $i => $item) {
            $typeId                  = (int) ($item['type_id'] ?? 0);
            $name                    = $names[$typeId] ?? '';
            $items[$i]['type_name']  = $name;
            $items[$i]['type_label'] = $name;
        }

        return $items;
    }
}
