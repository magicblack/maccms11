<?php

declare(strict_types=1);

// 全局中间件定义文件。
//
// LoadLangPack（web 专属的 URL-唯一权威语言机制）与 SessionInit
// （依赖 Valkey）都已挪到 app/web/middleware.php（think-multi-app 'app' 分组，
// 只在解析出 web 应用后才加载）——admin/api 不需要 session，也不用 LoadLangPack
// （它们的语言选择走 app\common\util\LangResolver，见 app/admin/middleware.php、
// app/api/middleware.php），没必要让这两个应用的每次请求都白付 Valkey 依赖
// （审核 P1 决议第 4、7 条）。
return [
    // ：`/healthz` 在最外层短路（priority 第一位），见该类文档。
    \app\common\middleware\HealthzShortCircuit::class,
    // ：子目录部署时给 Location 头与 HTML 里的站内地址加 install_dir 前缀。config/middleware.php 的 priority 把它排在最外层，
    // 所有应用、所有中间件与异常处理器产生的响应都经过它；install_dir 为 `/` 时原样返回。
    \app\common\middleware\InstallDirPrefix::class,
    \app\common\middleware\ContentLangRouteMiddleware::class,
    // trace_id：每请求生成/沿用 32 位十六进制追踪 ID，写响应头 X-Trace-Id 与日志
    // （规范第十章、计划决策 2）。config/middleware.php 的 priority 把它排在
    // think\app\MultiApp 之前（而不是像最初那样反过来）：think\Middleware 的
    // 管道每一层都在自己的 try/catch 里把内层异常转成 Response 再正常往外传，
    // 所以只要 TraceId 是最外层，无论异常发生在 MultiApp 解析阶段本身还是更深的
    // 'app' 分组中间件（如 LangResolver）里，TraceId::handle() 的 $next() 调用
    // 拿到的都是已经渲染好的 Response，header/日志这段收尾代码总能跑到；反过来
    // 如果 MultiApp 在最外层、它自己在调用 $next（也就是 TraceId）之前就抛出，
    // TraceId::handle() 根本不会被执行，响应头就会没有 X-Trace-Id（审核 P2 决议
    // 第 10 条）。
    \app\common\util\TraceId::class,
    // access_log 抽样采集（阶段 17「监控与安全」计划任务包 17E，取舍 7）：
    // 覆盖 web/api/admin 三个应用，与 TraceId 同一执行层级——`$next()`
    // 返回的始终是已经完成异常转换的 Response（见该类类文档），不需要像
    // TraceId 那样对相对 MultiApp 的前后位置有硬性要求，排在 TraceId 之后
    // 只是可读性上"先有 trace_id 再做旁路采集"，不是功能依赖。
    \app\common\middleware\AccessLogSampler::class,
    // request_metrics：各路由请求数与错误数（阶段 17「监控与安全」计划
    // 任务包 17B，取舍 3）。同样注册为全局中间件、排在 TraceId 之后，
    // 理由与顺序对 TraceId 同款论证同样成立——$next() 拿到的是异常处理器
    // 渲染完毕的最终 Response，因此把统计放在 TraceId 之后、之前均不影响
    // 正确性，选择跟随其后只是保持这份清单的时间顺序可读。见
    // `app\common\middleware\RequestMetricsMiddleware` 类文档。
    \app\common\middleware\RequestMetricsMiddleware::class,
    // ip_access_guard：封禁/降速执行点（阶段 17「监控与安全」计划任务包
    // 17D，取舍 5）。排在 RequestMetricsMiddleware 之后（而不是之前）：
    // 本类命中封禁/降速时在 $next() 之前直接抛出 ApiException，如果排在
    // AccessLogSampler/RequestMetricsMiddleware 之前，这两个中间件的
    // $next() 永远不会被调用到更深层，但由于 think\Pipeline 每层都会把
    // 内层异常转换成 Response 再向外传（同 TraceId 类文档的论证），
    // 排在其后反而能让 AccessLogSampler/RequestMetricsMiddleware 读到
    // 本类产生的最终状态码（429/403）并计入各自统计——被拦截的请求
    // 同样是需要被观测到的流量，不应该在指标/访问日志里完全消失。见
    // `app\common\middleware\IpAccessGuard` 类文档。
    \app\common\middleware\IpAccessGuard::class,
];
