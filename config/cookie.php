<?php
// +----------------------------------------------------------------------
// | Cookie设置
// +----------------------------------------------------------------------
return [
    // cookie 保存时间
    'expire'    => 0,
    // cookie 保存路径
    'path'      => '/',
    // cookie 有效域名
    'domain'    => '',
    //  cookie 启用安全传输
    'secure'    => false,
    // httponly设置
    'httponly'  => false,
    // 是否使用 setcookie
    'setcookie' => true,
    // samesite 设置，支持 'strict' 'lax'。：出厂 Lax = v10（`application/config.php:216,236`），会话 Cookie 与旧入口登录 Cookie
    // 都经 `think\Cookie::set()` 取这里的默认值；显式传了 samesite 的 Cookie 保持原值（option 与本配置合并，不会重复追加）。
    'samesite'  => 'Lax',
];
