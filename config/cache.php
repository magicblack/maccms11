<?php
// +----------------------------------------------------------------------
// | 缓存设置
// +----------------------------------------------------------------------
return [
    // 默认缓存驱动
    // 无状态铁律（规范第四章）：兜底值必须是 redis，不能是 file。
    // 环境变量缺失时退回本地磁盘缓存，在多节点下会串数据，且单节点开发环境毫无症状。
    'default' => env('cache.type', 'redis'),
    // 缓存连接方式配置
    'stores'  => [
        'file' => [
            // 驱动方式
            'type'       => 'File',
            // 缓存保存目录
            'path'       => '',
            // 缓存前缀
            'prefix'     => '',
            // 缓存有效期 0表示永久缓存
            'expire'     => 0,
            // 缓存标签前缀
            'tag_prefix' => 'tag:',
            // 序列化机制 例如 ['serialize', 'unserialize']
            'serialize'  => [],
        ],
        'redis' => [
            // 阶段 17「监控与安全」计划任务包 17E 独立审核 P0-1 返工：
            // 用 app\common\cache\driver\TimeoutAwareRedis 替代框架自带的
            // 'redis' 别名（think\cache\driver\Redis），补上读超时——见该
            // 类文档，`timeout` 配置项原本只是连接超时，命令级读超时
            // phpredis 默认是 0（永不超时）。think\Manager::resolveClass()
            // 支持 type 直接传完整类名（含反斜杠时不走别名映射）。
            'type'       => \app\common\cache\driver\TimeoutAwareRedis::class,
            'host'       => env('cache.host', '127.0.0.1'),
            'port'       => env('cache.port', 6379),
            'password'   => env('cache.password', ''),
            'persistent' => filter_var(env('cache.persistent', false), FILTER_VALIDATE_BOOLEAN),
            'select'     => 0,
            'timeout'    => 3,
            'prefix'     => 'cmsai:',
            'expire'     => 0,
            'tag_prefix' => 'tag:',
            'serialize'  => [],
        ],
    ],
];
