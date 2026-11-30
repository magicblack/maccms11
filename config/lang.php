<?php
// +----------------------------------------------------------------------
// | 多语言设置
// +----------------------------------------------------------------------
// 规范 11.2 硬约束：**URL 是语言的唯一权威**。
// 同一个 URL 在任何情况下都必须返回同一种语言的内容。禁止靠 cookie / session /
// Accept-Language 去改变一个已确定 URL 的输出语言——那会让页面缓存与 CDN 串语言，
// 性质与无状态违规相同，Review 按 P0 处理。
//
// 因此下面三项与 ThinkPHP 出厂默认相反：
//   auto_detect_browser = false   （出厂 true）
//   use_cookie          = false   （出厂 true）
//   allow_lang_list     = 九种语言（出厂 [] 即不限制）
//
// cookie 与 Accept-Language 只在**一个地方**允许起作用：访问未带语言前缀的入口
// （站点根、外链落地）时，用来决定跳转到哪个语言前缀。那段逻辑属于路由中间件，
// 不在本文件——本文件负责的是「已确定 URL 之后不许再被改语言」。
//
// 规范 11.2 在 v2.11补了一条窄例外：不带语言前缀、且不进入页面缓存的
// 会员中心页（/user/*）可按 content_lang cookie 决定 SSR 界面语言，由
// MemberPageController::baseEnvelope() 读同一 cookie 实现，与本文件的开关无关。

return [
    // 默认语言。规范第十一章：语言码只表达语言本身，中文按书写系统区分。
    'default_lang'        => env('lang.default', 'zh-Hans'),
    // 允许的语言列表——未启用的语言前缀返回 404，不做静默回退
    // （静默回退会制造无限的重复内容 URL）
    'allow_lang_list'     => ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'],
    // 关闭浏览器语言自动侦测：URL 已确定语言后不得被 Accept-Language 改写
    'auto_detect_browser' => false,
    // 关闭 cookie 记忆：同上，cookie 不得改变已确定 URL 的输出语言
    'use_cookie'          => false,
    // 多语言自动侦测变量名
    'detect_var'          => 'lang',
    // 多语言 cookie 变量（use_cookie 为 false 时不生效，保留仅为兼容框架读取）
    'cookie_var'          => 'cmsai_lang',
    // 多语言header变量名。后台 SPA 与 API 走这个头或显式 lang 参数（规范 11.2 末段）
    'header_var'          => 'think-lang',
    // 扩展语言包：think\Lang::switchLangSet() 默认只按「当前子应用目录」加载
    // app/<子应用>/lang/<lang>.php（见 vendor/topthink/framework/src/think/Lang.php），
    // 三个子应用各有各的目录，不会共享。extend_list 是框架专门留的、与当前子应用无关的
    // 扩展点，实测后用它把 admin/api/web 三个应用指向同一份 app/lang/<lang>.php，
    // 做到规范十一章「文案单一来源」（计划「实施修订」记录了这条实测结论）。
    'extend_list'         => array_combine(
        ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'],
        array_map(
            static fn (string $lang): string => dirname(__DIR__) . '/app/lang/' . $lang . '.php',
            ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'],
        ),
    ),
    // 允许语言的分组
    'allow_group'         => false,
    // Accept-Language 到本项目语言码的映射。
    // 仅用于「未带语言前缀的入口该跳去哪个前缀」，不用于改写已确定 URL。
    'accept_language'     => [
        'zh-hans-cn' => 'zh-Hans',
        'zh-cn'      => 'zh-Hans',
        'zh-sg'      => 'zh-Hans',
        'zh-hant-tw' => 'zh-Hant',
        'zh-tw'      => 'zh-Hant',
        'zh-hk'      => 'zh-Hant',
        'zh-mo'      => 'zh-Hant',
    ],
];
