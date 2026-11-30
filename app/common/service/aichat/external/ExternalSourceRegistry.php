<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

use app\common\service\ConfigService;

/**
 * 由 `ai_search.ext_*` 配置构造已启用的数据源（v10 `ExternalSourceProviderRegistry::listEnabledProviders()`）。顺序固定 tmdb、douban、imdb（v10 按配置键顺序，同）。
 *
 * 不是 final：同步执行器的「数据源抛异常」分支靠测试里换一个返回假数据源的子类来覆盖。
 */
class ExternalSourceRegistry
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ExternalSourceHttp $http,
    ) {
    }

    /**
     * @return array<string, ExternalSourceProvider> code => 数据源（只含已启用的）
     */
    public function enabled(): array
    {
        $cfg = $this->configService->get('ai_search');

        $all = [
            new TmdbSource([
                'enabled'        => (bool) $cfg['ext_tmdb_enabled'], 'api_key' => (string) $cfg['ext_tmdb_api_key'], 'base_url' => (string) $cfg['ext_tmdb_base_url'],
                'image_base_url' => (string) $cfg['ext_tmdb_image_base_url'], 'language' => (string) $cfg['ext_tmdb_language'], 'region' => (string) $cfg['ext_tmdb_region'],
            ], $this->http),
            new DoubanSource([
                'enabled' => (bool) $cfg['ext_douban_enabled'], 'search_url' => (string) $cfg['ext_douban_search_url'], 'recent_url' => (string) $cfg['ext_douban_recent_url'],
                'referer' => (string) $cfg['ext_douban_referer'], 'user_agent' => (string) $cfg['ext_douban_user_agent'],
            ], $this->http),
            new ImdbSource([
                'enabled'           => (bool) $cfg['ext_imdb_enabled'], 'search_url' => (string) $cfg['ext_imdb_search_url'],
                'recent_seed_query' => (string) $cfg['ext_imdb_recent_seed_query'], 'user_agent' => (string) $cfg['ext_imdb_user_agent'],
            ], $this->http),
        ];
        $enabledFlags = ['tmdb' => (bool) $cfg['ext_tmdb_enabled'], 'douban' => (bool) $cfg['ext_douban_enabled'], 'imdb' => (bool) $cfg['ext_imdb_enabled']];

        $out = [];
        foreach ($all as $provider) {
            if ($enabledFlags[$provider->code()]) {
                $out[$provider->code()] = $provider;
            }
        }

        return $out;
    }

    /**
     * 写进 `ext_provider.conf` 的快照：去掉全部密钥（`api_key`），其余是该数据源的非敏感配置。
     *
     * @return array<string, mixed>
     */
    public function snapshotConf(string $code): array
    {
        $cfg    = $this->configService->get('ai_search');
        $prefix = 'ext_' . $code . '_';
        $conf   = [];
        foreach ($cfg as $key => $value) {
            if (str_starts_with($key, $prefix) && !str_ends_with($key, '_api_key')) {
                $conf[substr($key, strlen($prefix))] = $value;
            }
        }

        return $conf;
    }
}
