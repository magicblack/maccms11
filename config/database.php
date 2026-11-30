<?php

// 阶段 2G 计划「数据库会话时区与应用时区统一」：`mysql` 连接建立时用
// `PDO::MYSQL_ATTR_INIT_COMMAND` 把会话时区对齐到应用时区（config/app.php
// 的 `default_timezone`），让 SQL 时钟函数（`NOW()`/`CURDATE()`/
// `YEARWEEK(NOW())` 等，见 app/common/buffer/flusher/VodHitsFlusher.php）与
// PHP 侧 `date()` 写入的 datetime 值口径一致。
//
// 用数字偏移（如 `+08:00`）而不是时区名：MySQL 容器未必加载了
// `mysql.time_zone_name` 时区表，时区名会直接报错。`Asia/Shanghai` 没有
// 夏令时，数字偏移在这个时区下永远正确；若日后把应用时区改成有夏令时的
// 时区，这里必须改成时区名并确保 MySQL 已加载时区表，数字偏移写法会失效。
//
// 时区来源只读 app.php 这一份配置（用 require 直接取值，不经过尚未初始化
// 的 config()/App 容器），不在这里另外写死一份 `+08:00`，避免两处配置
// 失配。
$dbSessionTimeZoneOffset = (new \DateTimeImmutable(
    'now',
    new \DateTimeZone((require __DIR__ . '/app.php')['default_timezone'] ?? 'UTC'),
))->format('P');

// 阶段 18H「降级韧性收尾」H1：给 mysqlnd 补一个进程级读超时。
//
// **背景**：本文件原先两处连接（`mysql`/`v10`）都只配了
// `PDO::MYSQL_ATTR_INIT_COMMAND`，没有任何读超时。MySQL 挂起（TCP 三次
// 握手已完成、对端进程之后完全不响应，例如 `docker pause`）时查询会
// 无限期阻塞——18D 审核 `docker pause mysql` 实测过一次内容详情接口从
// 31.4ms 变成 45 秒不返回，与 `app\common\cache\driver\TimeoutAwareRedis`
// 要解决的是同一类故障，只是发生在 MySQL 一侧。
//
// **三个常量/配置项的实际语义（本包实测查证，不是查文档/凭印象）**：
// 1. `PDO::ATTR_TIMEOUT` 只管连接阶段，不管读——实测给
//    `new PDO(..., [PDO::ATTR_TIMEOUT => 2])` 建连后 `docker pause`
//    对端，随后一次查询在读阶段挂起 30+ 秒仍未超时（该参数在
//    pdo_mysql/mysqlnd 下只会传给 `MYSQLND_OPT_CONNECT_TIMEOUT`，限制
//    的是 TCP 握手与认证阶段，不覆盖已建立连接上的后续读操作）。
// 2. `PDO::MYSQL_ATTR_READ_TIMEOUT` 在本项目的运行时环境下压根不存在——
//    实测 `defined('PDO::MYSQL_ATTR_READ_TIMEOUT')` 返回 `false`。这个
//    pdo_mysql 常量只在编译期链接 libmysqlclient 时才会注册；本项目镜像
//    的 `pdo_mysql` 走的是 `mysqlnd`（`phpinfo()` 的 `pdo_mysql` 段
//    `Client API version => mysqlnd 8.3.33`），mysqlnd 构建下这个常量
//    从未被定义，写进 `params` 会直接是致命的"未定义常量"错误。
// 3. 真正管读超时的是 `mysqlnd.net_read_timeout` 这个 php.ini 指令
//    （默认值 86400 秒，即 24 小时），且必须在 `new PDO()` 建连**之前**
//    用 `ini_set()` 改写——它在建连那一刻被读取并"焗"进这条连接内部，
//    之后哪怕全局 ini 值被改掉也不影响已建立的连接（实测：连接建连时
//    ini 值是 100 秒，建连成功后、首次查询前把全局值再改成 3 秒，
//    `docker pause` 后这条连接仍在第 100 秒才超时，不是 3 秒——证明是
//    "建连那一刻固化"，`after_connect` 这类"建连之后"的钩子已经太晚，
//    改不动已经建立的连接）。
//
// **为什么是全局 `ini_set()` 而不是每条连接各自的连接器类**：最初考虑过
// 用自定义 connector 类（模仿 `config/cache.php` 的
// `TimeoutAwareRedis`）覆盖 `createPdo()`，可以给 `mysql`/`v10` 两条连接
// 各自配不同的超时值——但 `vendor/topthink/think-migration` 的
// `Command::getDbConfig()` 直接把 `database.connections.{database.default}
// .type` 原样传给 Phinx 的 `AdapterFactory::getAdapter()` 当"adapter 名字"
// （`Phinx\Db\Adapter\AdapterFactory` 只认 `mysql`/`pgsql`/`sqlite`/
// `sqlsrv` 这几个注册过的短名字，不认任意类名）；`database.default` 指向
// `mysql` 连接，一旦把 `mysql` 连接的 `type` 改成完整类名，
// `php think migrate:status/run/rollback` 会直接报
// `Adapter "..." has not been registered`（实测复现）——这是会砸线上
// 迁移工具的真回归，不能为了 H1 引入。而 think-orm 自己的
// `DbManager::createConnection()`/`PDOConnection::getBuilderClass()`
// 又没有独立于 `type` 的"连接器类"配置项可用。两边对 `type` 的解读方式
// 冲突，无法在保留 Phinx 兼容的前提下让 `mysql` 连接单独换连接器类。
//
// 折衷方案：`config/database.php` 是框架启动时最早、且无论 Web 请求还是
// `php think` 任何子命令都必然会被 include 一次的配置文件，早于任何
// `Db::connect()`——在这里对 mysqlnd 做一次进程级 `ini_set()`，两条连接
// 共用同一个值，不再需要各自的连接器类，`type`/`builder` 两处配置维持
// 原样，不影响 Phinx。
//
// **取值依据**：全链路可用预算来自 `../deploy/etc/caddy/Caddyfile` 与
// `../deploy/etc/php/php.ini`（部署配置不在本仓库，只读引用）——Caddy
// `servers.timeouts.write` = 300s（原 `max_execution_time` 的等价物）、
// `php.ini` `max_execution_time` = 300、`config/cache.php` 的 Valkey
// 单次读超时 = 3s。取 **8 秒**：比 Valkey 单次超时宽（MySQL 查询——尤其
// 带 JOIN 的列表页——正常延迟天然比单个 Redis GET 高一个量级），但远小于
// 300 秒硬上限（两个数量级的安全边际），MySQL 真的挂起时请求在个位数秒内
// 失败退出，不会拖到 worker 连接池被占满。同一连接对象上后续查询一旦读
// 超时抛出 `PDOException`（`MySQL server has gone away`），`mysql`/`v10`
// 两条连接都配了 `break_reconnect => false`，不会自动重连再等一次超时，
// 不存在 `TimeoutAwareRedis` 那边"多次串行调用各等一次"的叠加问题
// （H2 只在 Valkey 那侧修，MySQL 侧天然不需要，见阶段 18H 计划）。
// `v10` 连接只在 `migration/step/*Step.php` 的分块 CLI 里使用（默认 500
// 行/块，从不出现在 Web 请求路径），8 秒对"单块查询"仍是远超正常耗时的
// 余量；不为它单独放宽是上面那条 Phinx 约束的直接结果，不是疏漏。
//
// 取值只在这里写一份（下面 `mysqlnd_read_timeout_seconds` 把它也暴露进
// 返回的配置数组），测试里读 `config('database.mysqlnd_read_timeout_seconds')`
// 动态比对，不在测试文件里再抄一份 `8` 这个数字。
//
// **只对 Web 请求生效**：上面的取值依据全部是 Web 请求的预算。`php think`（scheduler、queue、迁移、补算）
// 也会 include 本文件，8 秒曾把 `stat:rollup-day` 与长查询一起切断（官网 2026-10-23 起 `stat_day` 缺天、欢迎页 500）。
// 命令行不改写、沿用 php.ini；按 SAPI 判定与理由见 {@see \app\common\util\MysqlReadTimeout}。
$mysqlReadTimeoutSeconds = \app\common\util\MysqlReadTimeout::WEB_SECONDS;
$mysqlReadTimeoutApplied = \app\common\util\MysqlReadTimeout::forSapi(PHP_SAPI);
if ($mysqlReadTimeoutApplied !== null) {
    ini_set('mysqlnd.net_read_timeout', (string) $mysqlReadTimeoutApplied);
}

// （阶段 1）：MySQL 一主多从配置面。默认 `deploy=0`，行为与改动前
// 完全一致；只有显式设置 `DB_DEPLOY=1` + `DB_RW_SEPARATE=true` + 多 host 时才
// 启用读写分离。命令行（迁移、队列、备份/还原、发布 dump）一律只连主库，见
// `DatabaseTopology::connection()`。
$dbHosts      = \app\common\util\DatabaseTopology::split((string) env('DB_HOST', '127.0.0.1'));
$dbPorts      = \app\common\util\DatabaseTopology::split((string) env('DB_PORT', '3306'));
// 主库固定为 DB_HOST/DB_PORT 第一项（方案约定）：不再提供 DB_MASTER_HOST 覆盖，
// 避免「后台 SQL 连显式主库、业务写入连列表第一项」两套主库。
$dbMasterHost = $dbHosts[0] ?? '127.0.0.1';
$dbMasterPort = $dbPorts[0] ?? '3306';
$dbTopology   = \app\common\util\DatabaseTopology::connection(
    $dbHosts,
    $dbPorts,
    $dbMasterHost,
    $dbMasterPort,
    env('DB_DEPLOY', '0'),
    env('DB_RW_SEPARATE', 'false'),
    env('DB_READ_MASTER', null),
    (string) env('DB_SLAVE_NO', ''),
    PHP_SAPI,
);
// 只有启用了读写分离，database/username/password 才保留逗号列表给 ThinkORM
// 按索引取；CLI 强制单主、单 host 回退时必须是单值，否则 `a,b` 会被整体当成
// 库名/账号/密码。单 host 时保留原值，避免把含逗号的密码截断。
$dbLists  = count($dbHosts) >= 2;
$dbNameRaw = (string) env('DB_NAME', '');
$dbUserRaw = (string) env('DB_USER', 'root');
$dbPassRaw = (string) env('DB_PASS', '');
$dbName   = $dbTopology['deploy'] === 1 ? $dbNameRaw : \app\common\util\DatabaseTopology::masterValue($dbNameRaw, $dbLists);
$dbUser   = $dbTopology['deploy'] === 1 ? $dbUserRaw : \app\common\util\DatabaseTopology::masterValue($dbUserRaw, $dbLists);
$dbPass   = $dbTopology['deploy'] === 1 ? $dbPassRaw : \app\common\util\DatabaseTopology::masterValue($dbPassRaw, $dbLists);
// `mysql_master` 永远只连第一台，凭据也永远取第一项。
$dbMasterName = \app\common\util\DatabaseTopology::masterValue($dbNameRaw, $dbLists);
$dbMasterUser = \app\common\util\DatabaseTopology::masterValue($dbUserRaw, $dbLists);
$dbMasterPass = \app\common\util\DatabaseTopology::masterValue($dbPassRaw, $dbLists);
$dbTriggerSql = (bool) filter_var(env('APP_DEBUG', 'true'), FILTER_VALIDATE_BOOLEAN);
$dbParams = defined('PDO::MYSQL_ATTR_INIT_COMMAND')
    ? [\PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '{$dbSessionTimeZoneOffset}'"]
    : [];

return [
    // 默认使用的数据库连接配置
    'default'         => env('DB_DRIVER', 'mysql'),

    // 阶段 18H H1：见本文件头部 `ini_set('mysqlnd.net_read_timeout', ...)`
    // 前的说明。只读值，不是任何连接的 `params`。这是 **Web 请求**的值；命令行不改写。
    'mysqlnd_read_timeout_seconds' => $mysqlReadTimeoutSeconds,

    // 自定义时间查询规则
    'time_query_rule' => [],

    // 自动写入时间戳字段
    // true为自动识别类型 false关闭
    // 字符串则明确指定时间字段类型 支持 int timestamp datetime date
    'auto_timestamp'  => true,

    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',

    // 时间字段配置 配置格式：create_time,update_time
    'datetime_field'  => '',

    // 数据库连接配置信息
    'connections'     => [
        'mysql' => [
            // 数据库类型
            'type'            => env('DB_TYPE', 'mysql'),
            // 服务器地址：可写 `主,从1,从2`；未开启读写分离时自动只连主库。
            'hostname'        => $dbTopology['hostname'],
            // 数据库名
            'database'        => $dbName,
            // 用户名（多机时可写逗号列表，ThinkORM 按索引取值）
            'username'        => $dbUser,
            // 密码（同 username，可写逗号列表）
            'password'        => $dbPass,
            // 端口：与 hostname 对应时可写逗号列表
            'hostport'        => $dbTopology['hostport'],
            // 数据库连接参数：会话时区对齐应用时区（见本文件头部说明）。
            'params'          => $dbParams,
            // 数据库编码
            'charset'         => env('DB_CHARSET', 'utf8mb4'),
            // 数据库表前缀
            'prefix'          => env('DB_PREFIX', ''),

            // 数据库部署方式:0 集中式(单一服务器),1 分布式(主从服务器)
            'deploy'          => $dbTopology['deploy'],
            // 数据库读写是否分离 主从式有效
            'rw_separate'     => $dbTopology['rw_separate'],
            // 读写分离后 主服务器数量
            'master_num'      => $dbTopology['master_num'],
            // 指定从服务器序号
            'slave_no'        => $dbTopology['slave_no'],
            // 写后同请求粘主（阶段 1 方案建议开启读写分离时默认 true）
            'read_master'     => $dbTopology['read_master'],
            // 是否严格检查字段是否存在
            'fields_strict'   => true,
            // 是否需要断线重连
            'break_reconnect' => false,
            // 监听SQL
            'trigger_sql'     => $dbTriggerSql,
            // 开启字段缓存
            'fields_cache'    => false,
        ],

        // ：显式只读主的连接。后台 SQL/维护类读必须打主时用它，
        // 不依赖 `mysql` 的部署参数；CLI 已由 DatabaseTopology 固定只连主库。
        'mysql_master' => [
            'type'            => env('DB_TYPE', 'mysql'),
            'hostname'        => $dbMasterHost,
            'database'        => $dbMasterName,
            'username'        => $dbMasterUser,
            'password'        => $dbMasterPass,
            'hostport'        => $dbMasterPort,
            'params'          => $dbParams,
            'charset'         => env('DB_CHARSET', 'utf8mb4'),
            'prefix'          => env('DB_PREFIX', ''),
            'deploy'          => 0,
            'rw_separate'     => false,
            'master_num'      => 1,
            'slave_no'        => '',
            'fields_strict'   => true,
            'break_reconnect' => false,
            'trigger_sql'     => $dbTriggerSql,
            'fields_cache'    => false,
        ],

        // v10 迁移 CLI 源库连接（migration/ 计划）。只读账号即可，CLI 不得写这个连接。
        // prefix 走 env('V10_DB_PREFIX')：v10 表名自带前缀（如 mac_type），think-orm 的
        // `->name('type')` 靠这个 prefix 拼出真实表名 mac_type，migration/step/*
        // 因此不需要在每处调用里手写前缀；默认 'mac_' 是官方安装包的默认前缀，
        // 自定义过前缀的旧站点可通过 .env 覆盖（独立审核第二轮 P2-8）。
        //
        // `params.PDO::MYSQL_ATTR_INIT_COMMAND` 在连接建立时于会话级别执行
        // `SET SESSION TRANSACTION READ ONLY`：这条连接此后任何写操作（哪怕是
        // 隐式的单语句自动提交事务）都会被 MySQL 直接拒绝，是「CLI 对 v10 连接
        // 零写操作」这条硬性约束的数据库侧兜底，不只是依赖业务代码自律
        // （独立审核第二轮 P2-9）。这只是会话级的兜底，账号本身仍必须只授予
        // SELECT——见计划「实施修订」与 migration\support\V10AccountAudit
        // （独立审核第三轮 P2-6）。
        //
        // `defined('PDO::MYSQL_ATTR_INIT_COMMAND')` 判断：这个常量由 ext-pdo_mysql
        // 声明，环境里没装这个扩展时直接引用会是致命的"未定义常量"错误——
        // 而这是个 PHP 数组字面量，`php think` 不管跑什么子命令都要先把这个
        // 配置文件 include 一遍，缺 pdo_mysql 的环境（比如只是想跑
        // `php think list` 之类完全不碰数据库的命令）会被这一行直接拖垮
        // （独立审核第三轮 P3-8）。
        'v10' => [
            'type'            => env('V10_DB_TYPE', 'mysql'),
            'hostname'        => env('V10_DB_HOST', '127.0.0.1'),
            'database'        => env('V10_DB_NAME', ''),
            'username'        => env('V10_DB_USER', 'root'),
            'password'        => env('V10_DB_PASS', ''),
            'hostport'        => env('V10_DB_PORT', '3306'),
            'params'          => defined('PDO::MYSQL_ATTR_INIT_COMMAND')
                ? [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY']
                : [],
            // ：v10 新版表是 utf8mb4（mac_danmaku、mac_dynamics 等），用 utf8 连接读会把 4 字节字符读成 ?；
            // utf8mb4 读 utf8 表无损，所以默认 utf8mb4。
            'charset'         => env('V10_DB_CHARSET', 'utf8mb4'),
            'prefix'          => env('V10_DB_PREFIX', 'mac_'),
            'deploy'          => 0,
            'rw_separate'     => false,
            'master_num'      => 1,
            'slave_no'        => '',
            'fields_strict'   => true,
            'break_reconnect' => false,
            'trigger_sql'     => $dbTriggerSql,
            'fields_cache'    => false,
        ],

        // 独立审核第三轮 P2-5：可写的 `v10_fixture` 测试连接不允许出现在生产配置里
        // （哪怕只是给测试用）。改为 tests/Pest.php 在运行时用 `config()->set()`
        // 现场注入，仍然沿用 isV10TestEnvironment() 的 maccms10_test 库名护栏。

        // 更多的数据库配置信息
    ],
];
