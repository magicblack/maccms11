<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Db;

final class ReceiveTypeMapper
{
    private const MID = ['vod' => 1, 'art' => 2, 'actor' => 8, 'website' => 11, 'manga' => 12];

    private const DEFAULT_MAPS = ['vod' => '动作片=动作', 'art' => '头条=头条'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly TypeMatchService $typeMatchService,
    ) {
    }

    public function resolve(string $type, string $externalName): ?int
    {
        if (!isset(self::MID[$type]) || $externalName === '') {
            return null;
        }

        $config     = $this->configService->get('legacy');
        $mapping    = self::parseMap((string) ($config['receive_type_map_' . $type] ?? self::DEFAULT_MAPS[$type] ?? ''));
        $rows       = Db::name('type')->where('mid', self::MID[$type])->order('id')->field('id,name')->select()->toArray();
        $localTypes = [];
        foreach ($rows as $row) {
            $localTypes[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        if (array_key_exists($externalName, $mapping)) {
            foreach ($localTypes as $local) {
                if ($local['name'] === $mapping[$externalName]) {
                    return $local['id'];
                }
            }

            return null;
        }

        if (!(bool) ($config['receive_type_fuzzy'] ?? false)) {
            return null;
        }

        $matched = $this->typeMatchService->fuzzyMatch($externalName, $localTypes);

        return $matched > 0 ? $matched : null;
    }

    /** @return array<string, string> */
    public static function parseMap(string $value): array
    {
        $mapping = [];
        foreach (explode('#', str_replace(["\r\n", "\r", "\n"], '#', $value)) as $line) {
            $parts = explode('=', $line);
            if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
                continue;
            }
            $mapping[$parts[1]] = $parts[0];
        }

        return $mapping;
    }
}
