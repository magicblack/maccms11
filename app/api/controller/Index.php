<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use think\Response;

class Index extends BaseController
{
    public function index(): Response
    {
        return json(['status' => 'ok', 'data' => ['app' => 'api'], 'trace_id' => null]);
    }
}
