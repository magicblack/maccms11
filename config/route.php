<?php
// +----------------------------------------------------------------------
// | 路由设置
// +----------------------------------------------------------------------

return [
    // pathinfo分隔符
    'pathinfo_depr'         => '/',
    // 是否开启路由延迟解析
    'url_lazy_route'        => false,
    // 是否强制使用路由
    //
    // **必须为 true（安全硬性要求）**：置 false 时 ThinkPHP 会对未命中路由规则的
    // 请求回退到「控制器/方法」自动解析，于是 `POST /admin/user/index` 这类路径
    // 会直接调用 `app\admin\controller\User::index()`，**完全绕过路由规则上声明
    // 的 AdminAuth 与 AdminPermission 中间件**（本项目的鉴权全部挂在路由规则上，
    // 应用级 middleware.php 只挂语言解析）。2026-09-17 在 <部署服务器> 实测：未认证
    // `GET /admin/user/index` 返回 200 + 会员列表。所有对外可达的入口一律显式
    // 声明在 app/{admin,api,web}/route/route.php，不依赖自动解析。
    'url_route_must'        => true,
    // 是否区分大小写
    'url_case_sensitive'    => false,
    // 自动扫描子目录分组
    'route_auto_group'      => false,
    // 合并路由规则
    'route_rule_merge'      => false,
    // 路由是否完全匹配
    'route_complete_match'  => false,
    // 去除斜杠
    'remove_slash'          => false,
    // 默认的路由变量规则
    'default_route_pattern' => '[\w\.]+',
    // URL伪静态后缀
    'url_html_suffix'       => 'html',
    // 访问控制器层名称
    'controller_layer'      => 'controller',
    // 空控制器名
    'empty_controller'      => 'Error',
    // 是否使用控制器后缀
    'controller_suffix'     => false,
    // 默认模块名（开启自动多模块有效）
    'default_module'        => 'index',
    // 默认控制器名
    'default_controller'    => 'Index',
    // 默认操作名
    'default_action'        => 'index',
    // 操作方法后缀
    'action_suffix'         => '',
    // 非路由变量是否使用普通参数方式（用于URL生成）
    'url_common_param'      => true,
    // 操作方法的参数绑定方式 route get param
    'action_bind_param'     => 'get',
    // 请求缓存规则 true为自动规则
    'request_cache_key'     => true,
    // 请求缓存有效期
    'request_cache_expire'  => null,
    // 全局请求缓存排除规则
    'request_cache_except'  => [],
    // 请求缓存的Tag
    'request_cache_tag'     => '',
    // API版本header变量
    'api_version'           => 'Api-Version',
];
