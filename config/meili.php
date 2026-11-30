<?php
// +----------------------------------------------------------------------
// | Meilisearch 敏感项（阶段 5D-0「运维与配置骨架」计划）
// +----------------------------------------------------------------------
// host/port/timeout 等可调项走 app\common\service\ConfigService 的 `meili`
// scope（落库、经 GET/PUT /admin/config/meili 读写）。鉴权凭据：.env 的
// MEILI_MASTER_KEY 非空时优先；为空时用后台 `meili.api_key`（，v10
// 后台可填、迁移带过来，读取时回显掩码）。两者都空表示 Meili 未启用鉴权。
return [
    'master_key' => env('MEILI_MASTER_KEY', ''),
];
