<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\service\rss\RssFeedService;
use app\Request;
use think\Response;

final class Rss
{
    public function __construct(private readonly RssFeedService $service, private readonly Request $request)
    {
    }

    public function index(string $variant = 'index', ?string $map = null): Response
    {
        $context = $this->request->domainContext;
        $xml     = $this->service->feed($variant, $map, $context['site_id'] ?? null, $context['domain'] ?? null);

        return Response::create($xml)->contentType('text/xml', 'utf-8');
    }
}
