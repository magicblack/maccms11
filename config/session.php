<?php
// +----------------------------------------------------------------------
// | 会话设置
// +----------------------------------------------------------------------
// 无状态铁律（规范第四章）：会话不得落节点本地磁盘。
// 这里固定走 cache 驱动 + redis store，不提供 file 回退——
// 开发环境是单节点，file 驱动跑起来毫无症状，只能靠配置层面堵死。
//
// 阶段 19V「Valkey 挂起时前台会话中间件 500」：`type` 从框架自带的别名
// 'cache'（解析到 think\session\driver\Cache）改成完整类名
// app\common\session\driver\ValkeyDegradingCache——同一个驱动，只多了
// Valkey 故障时的降级（读失败视为空会话、写/删失败丢弃并记警告日志），
// 不再让 RedisException 冒泡到框架异常处理器变成 500。见该类文档。
// think\Manager::resolveClass() 支持 type 直接传完整类名（含反斜杠时不
// 走别名映射），`config/cache.php` 的 TimeoutAwareRedis 是同一手法的先例。

return [
    // session name
    'name'           => 'CMSAISESSID',
    // SESSION_ID的提交变量,解决flash上传跨域
    'var_session_id' => '',
    // 驱动方式：固定走 app\common\session\driver\ValkeyDegradingCache
    // （禁止改回 file，也不要改回框架自带的 'cache' 别名，见上方注释）
    'type'           => \app\common\session\driver\ValkeyDegradingCache::class,
    // 存储连接标识，指向 config/cache.php 的 redis store
    'store'          => 'redis',
    // 过期时间
    'expire'         => 1440,
    // 前缀
    'prefix'         => 'sess:',
];
