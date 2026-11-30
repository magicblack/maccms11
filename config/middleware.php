<?php
// 中间件配置
return [
    // 别名或分组
    'alias'    => [],
    // 优先级设置，此数组中的中间件会按照数组中的顺序优先执行
    //
    // think\app\MultiApp 是通过 HttpRun 事件动态挂进 global 队列的（见
    // vendor/topthink/think-multi-app/src/Service.php），天然排在 app/middleware.php
    // 里显式声明的中间件之后，所以需要显式声明顺序才能让 TraceId 排在它前面。
    //
    // TraceId 必须是全局队列里最外层的一个（priority 数组里排最前）：
    // think\Middleware::pipeline() 给每一层中间件各自包了一层 try/catch（见
    // vendor/topthink/framework/src/think/Pipeline.php 的 carry()），内层异常会
    // 在离它最近的外层 try/catch 处被转成 Response，然后这个 Response 沿着调用栈
    // 正常往外传——不是异常传播。这意味着只要 TraceId 排在 MultiApp 外面，
    // MultiApp::handle() 自己抛出的异常（比如 deny_app_list 命中）、或者更深的
    // 'app' 分组中间件（如 LangResolver）抛出的异常，最终都会变成一个正常返回给
    // TraceId::handle() 里 $next() 调用的 Response，TraceId 收尾时设置的
    // X-Trace-Id 头照常生效。如果顺序反过来（MultiApp 在外层），MultiApp 自己
    // 抛出时 TraceId::handle() 根本没机会执行，响应就没有 X-Trace-Id 头
    // （审核 P2 决议第 10 条）。
    //
    // 阶段 17「监控与安全」计划任务包 17B：`RequestMetricsMiddleware` 同样
    // 必须显式列进这份 priority 数组，且排在 `MultiApp` 之前——
    // `think\Middleware::sortMiddleware()` 对不在这份数组里的中间件一律给
    // -1 优先级（见该方法源码），而 `MultiApp` 显式排在数组里、优先级为 0，
    // 结果是任何"忘记登记进这份数组"的全局中间件都会被排到 `MultiApp`
    // 之后。`MultiApp::handle()`（vendor/topthink/think-multi-app/src/
    // MultiApp.php）内部是"跑完 app 分组中间件管道 + 控制器后，才把结果
    // 交给 $next()"，因此排在它之后的中间件实际上完全没有机会在
    // "请求真正开始处理之前"执行——`app/middleware.php` 里只把
    // `RequestMetricsMiddleware` 放在 `TraceId` 后面完全不够，两处配置
    // （`app/middleware.php` 声明"有哪些"、这里的 `priority` 决定"顺序"）
    // 都要改，只改一处会在测试里表现为"中间件看起来注册了，但计数永远是
    // 0"——本条注释就是这个坑的实测记录，来自
    // `tests/Feature/Metric/RequestMetricsMiddlewareTest.php` 第一次跑出
    // 全 0 之后的排查。
    'priority' => [
        // ：存活探针在一切中间件之前应答，不碰 MySQL / Valkey。
        \app\common\middleware\HealthzShortCircuit::class,
        \app\common\middleware\InstallDirPrefix::class,
        \app\common\util\TraceId::class,
        \app\common\middleware\RequestMetricsMiddleware::class,
        \app\common\middleware\ContentLangRouteMiddleware::class,
        \think\app\MultiApp::class,
    ],
];
