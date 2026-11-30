<?php

declare(strict_types=1);

namespace app\common\service\monitor;

interface ProcFileReader
{
    public function read(string $path): ?string;
}
