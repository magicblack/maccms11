<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\tools\SiteShortcutService;
use app\common\validate\ApiToolsValidate;
use think\App;
use think\Response;

final class SiteShortcut extends BaseController
{
    public function __construct(App $app, private readonly SiteShortcutService $shortcutService, private readonly ApiToolsValidate $input)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $query    = $this->input->query($this->request, ['name', 'url']);
        $download = $this->shortcutService->download($query['name'] ?? '', $query['url'] ?? '', $this->request->server('HTTP_HOST'));

        return Response::create($download['content'], 'html')->header([
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => $download['disposition'],
        ]);
    }
}
