<?php

declare(strict_types=1);

// 资源站中心·云端目录配置（阶段 18N-A「资源站中心对齐 v10」计划 §2.1）。
//
// `cloud_api_url`/`encrypt_key` 是 v10
// `application\admin\controller\ResourceHub` 源码里的公开常量
// （`CLOUD_API_URL`/`CLOUD_ENCRYPT_KEY`）——`api.maccms.ai` 是苹果 CMS
// 官方对外公开的第三方地址，AES 密钥同样是 v10 开源代码里的明文常量，均
// 不是本仓库的私密信息，可以作为默认值出现在这里；生产环境如需切换到
// 自建镜像/更换密钥，用环境变量覆盖，不改代码。
//
// 三个 TTL 复刻 v10 `fetchCloudSites()` 的三层缓存语义（主缓存 3 小时 /
// 备份缓存 30 小时=主缓存 10 倍 / hash 记录 9 小时=主缓存 3 倍），但落地
// 位置改为 Valkey（`think\facade\Cache` 默认驱动，见 config/cache.php），
// 不写本地磁盘——无状态铁律。
return [
    'cloud_api_url' => env('resource_hub.cloud_api_url', 'https://api.maccms.ai/sites.json'),
    'encrypt_key'   => env('resource_hub.encrypt_key', 'maccms_rh_2024_s3cr3t_k3y!@#$%^&'),
    'cache_ttl'     => (int) env('resource_hub.cache_ttl', 10800),
    'backup_ttl'    => (int) env('resource_hub.backup_ttl', 108000),
    'hash_ttl'      => (int) env('resource_hub.hash_ttl', 32400),
];
