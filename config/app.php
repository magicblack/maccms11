<?php
// +----------------------------------------------------------------------
// | 应用设置
// +----------------------------------------------------------------------

return [
    // 应用的命名空间
    'app_namespace'    => '',
    // 是否启用路由
    'with_route'       => true,
    // 默认应用
    'default_app'      => 'web',
    // 默认时区
    'default_timezone' => 'Asia/Shanghai',

    // 应用映射（自动多应用模式有效）
    'app_map'          => [],
    // 域名绑定（自动多应用模式有效）
    'domain_bind'      => [],
    // 禁止URL访问的应用列表（自动多应用模式有效）
    // `.`、`..`、`lang` 不是应用但 is_dir(app/<首段>/) 为真：MultiApp 会据此 setApp()，
    // 把 runtime 设成 runtime/../（仓库根）、runtime/./、runtime/lang/，扫描器探针 `?s=../…` 的日志就落到了 <根>/log/。
    // 列在这里即在 setApp() 之前 404。
    'deny_app_list'    => ['common', '.', '..', 'lang'],
    // 路径首段不是已存在的应用目录时，回落 default_app 并保留完整 pathinfo。
    // 前台语言前缀 /{lang}/vod/123 依赖此项，否则 lang 会被当成应用名。
    'app_express'      => true,

    // 可信反向代理列表（逗号分隔 IP/CIDR，如 "10.0.0.0/8,172.16.0.1"）。
    // 默认空 = 不信任任何反向代理，客户端 IP 直接取连接层 REMOTE_ADDR；
    // 只有 REMOTE_ADDR 命中这份列表时，app\common\util\ClientIp 才会读
    // X-Forwarded-For（审核 P2 决议第 8 条，登录限流按客户端真实 IP 计数，
    // 避免不受信任的 XFF 头被用来绕过或误伤限流）。
    'trusted_proxies'  => env('trusted_proxies', ''),

    // 异常页面的模板文件
    'exception_tmpl'   => app()->getBasePath() . 'common/tpl/exception.tpl',

    // 错误显示信息,非调试模式有效
    'error_message'    => '页面错误！请稍后再试～',
    // 显示错误信息
    'show_error_msg'   => false,
];
