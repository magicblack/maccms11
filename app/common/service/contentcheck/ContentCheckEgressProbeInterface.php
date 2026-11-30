<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

/**
 * 外网连通性探测：断路器用来区分「内容失效」与「本机断网」。
 */
interface ContentCheckEgressProbeInterface
{
    public function ok(): bool;
}
