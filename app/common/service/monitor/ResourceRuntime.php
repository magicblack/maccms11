<?php

declare(strict_types=1);

namespace app\common\service\monitor;

interface ResourceRuntime
{
    public function osFamily(): string;

    public function role(): string;

    public function runtimePath(): string;

    public function temporaryPath(): string;

    public function diskTotal(string $path): int|float|false;

    public function diskFree(string $path): int|float|false;

    public function memory(): int;

    public function peakMemory(): int;

    /** @return array<string, mixed>|false */
    public function opcache(): array|false;
}
