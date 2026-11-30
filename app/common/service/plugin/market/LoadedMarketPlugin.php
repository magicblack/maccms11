<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\plugin\PluginInterface;
use Closure;

final class LoadedMarketPlugin
{
    /** @param array<string, mixed> $manifest */
    public function __construct(
        public readonly PluginInterface $plugin,
        public readonly array $manifest,
        public readonly string $root,
        public readonly PluginManagementReader $reader,
        private readonly Closure $autoload,
    ) {
    }

    public function close(): void
    {
        spl_autoload_unregister($this->autoload);
    }
}
