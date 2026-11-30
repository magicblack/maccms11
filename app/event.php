<?php

declare(strict_types=1);
// 事件定义文件
return [
    'bind' => [
    ],

    'listen' => [
        'AppInit'  => [],
        'HttpRun'  => [],
        'HttpEnd'  => [],
        'LogLevel' => [],
        'LogWrite' => [],
        // 阶段 17「监控与安全」计划任务包 17B，独立审核 P1-3 返工：队列
        // 处理耗时，见 app\common\listener\metric\QueueJobDurationListener
        // 类文档——挂在 think-queue 通用事件上，覆盖全部队列任务类，不需要
        // 逐个任务类改动。
        \think\queue\event\JobProcessing::class        => [\app\common\listener\metric\QueueJobDurationListener::class],
        \think\queue\event\JobProcessed::class         => [\app\common\listener\metric\QueueJobDurationListener::class],
        \think\queue\event\JobExceptionOccurred::class => [\app\common\listener\metric\QueueJobDurationListener::class],
        \think\queue\event\JobFailed::class            => [\app\common\listener\metric\QueueJobDurationListener::class],
    ],

    'subscribe' => [
    ],
];
