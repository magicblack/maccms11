<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\tools\QrCodeService;
use app\common\validate\ApiToolsValidate;
use think\App;
use think\Response;

final class Qrcode extends BaseController
{
    public function __construct(App $app, private readonly QrCodeService $qrCodeService, private readonly ApiToolsValidate $input)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $query = $this->input->query($this->request, ['url']);

        return Response::create($this->qrCodeService->png($query['url'] ?? ''), 'html')->header(['Content-Type' => 'image/png']);
    }
}
