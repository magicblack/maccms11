<?php

// +----------------------------------------------------------------------
// | 日志设置
// +----------------------------------------------------------------------
return [
    // 默认日志记录通道
    'default'      => 'file',
    // 日志记录级别
    //
    // ：只把 warning 及以上写进文件。ThinkPHP 把全局 `level` 与通道的
    // `level` 合并成允许列表（think\Log::createDriver()），列表为空时
    // think\log\Channel::record() 全放行——以前 `info`/`notice`/`debug`/`sql`
    // 都会落盘，而线上 `APP_DEBUG=false` 时每天的文件基本只有
    // `app\common\util\TraceId` 每请求写的那一条 info 访问日志，按约 2MB 一卷
    // 滚动，没有排障价值。v10 同样没有这条每请求访问日志，收紧到 warning
    // 即「默认等于 v10」。
    //
    // 失败路径一律用 warning/error 记录（例外：`ExceptionHandle::report()` 用
    // error），所以收紧后不影响排障；改回 `[]` 会让 info 访问日志复活，
    // tests/Unit/TraceIdTest.php 的断言随之变红，可据此验证本配置真的生效。
    'level'        => ['warning', 'error', 'critical', 'alert', 'emergency'],
    // 日志类型记录的通道 ['error'=>'email',...]
    'type_channel' => [],
    // 关闭全局日志写入
    'close'        => false,
    // 全局日志处理 支持闭包
    'processor'    => null,

    // 日志通道列表
    'channels'     => [
        'file' => [
            // 日志记录方式
            'type'           => 'File',
            // 日志保存目录
            'path'           => '',
            // 单文件日志写入
            'single'         => false,
            // 独立日志级别
            'apart_level'    => [],
            // 最大日志文件数量
            'max_files'      => 0,
            // 使用JSON格式记录
            'json'           => false,
            // 日志处理
            'processor'      => null,
            // 关闭通道日志写入
            'close'          => false,
            // 日志输出格式化
            'format'         => '[%s][%s] %s',
            // 是否实时写入
            'realtime_write' => false,
        ],
        // 其它日志通道配置
    ],

];
