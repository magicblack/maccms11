<?php

declare(strict_types=1);

// think-queue 配置（2026-09-11 计划「异步批量写入」/「阶段 2D」2D1：提前刷写
// 队列 `buffer.flush`，任务类 `app\common\job\Buffer\FlushJob`）。
//
// 默认连接 redis：与缓存共用同一个 Valkey 实例（规范「Redis 全量投入：
// 缓存 + 会话 + 队列 + 计数/限流」），环境变量沿用 config/cache.php 那一份，
// 不另开一套。

return [
    'default'     => env('queue.type', 'redis'),
    'connections' => [
        'sync' => [
            'type' => 'sync',
        ],
        'redis' => [
            'type'       => 'redis',
            'queue'      => 'buffer.flush',
            'host'       => env('cache.host', '127.0.0.1'),
            'port'       => env('cache.port', 6379),
            'password'   => env('cache.password', ''),
            'select'     => 0,
            'timeout'    => 0,
            'persistent' => false,
            // 独立审核第二轮返工 P1-1：think-queue Redis 连接器默认
            // `retry_after=60`（vendor/topthink/think-queue/src/queue/connector/
            // Redis.php）——一个任务被 worker 取出后，如果 worker 在这么多秒内
            // 既没有 delete() 也没有 release()（比如进程被杀），Redis 连接器
            // 会认为它"丢了"，超时后自动把它放回队列重新投递一次。8B 的
            // `collect.fetch`/`collect.ingest` 单页处理（含远端 HTTP 往返、
            // 一页条目的入库）可能超过默认 60 秒，改到 600 秒留足余量；worker
            // 启动参数的 `--timeout`（单个任务允许运行的秒数上限，超时会被
            // worker 自己杀掉）必须小于这个值，否则一个正常但较慢的任务会先被
            // worker 自己判定超时杀掉，还没来得及 delete()，就已经先被
            // Redis 连接器当成"丢了"而重新投递，同一页被处理两次。
            'retry_after' => 600,
        ],
        // 阶段 12「后台管理全集」计划任务包 12D 独立审核返工：`db.backup`/
        // `db.restore` 单开一个连接，不复用上面的 `redis`——`retry_after`
        // 是连接级配置，不能按队列覆盖，上面的 600 秒是给 8B 采集任务用的
        // （注释已写明理由），不能为了全库备份/还原这种可能跑很久的任务改大，
        // 否则 8B 那边"worker 判定超时"与"Redis 连接器判定丢了"的时序关系
        // 就被打乱了。
        //
        // 这里的 `retry_after` 只是纵深防御第二层，缩小"worker 终止到被
        // 重新投递"这个窗口——主防线是 `BackupTaskService::claim()`：任何
        // `$job->attempts()` 取值都会先检查任务状态，`BackupJob` 对"上一次
        // 执行异常终止"安全重来一遍，`RestoreJob` 直接判失败、绝不自动
        // 重跑（半途终止的还原可能已经改动数据，盲目重跑会抹掉终止后产生
        // 的新数据），见两者代码注释与
        // `docs/contracts/admin-database.md`「已知限制」节。
        //
        // 取值 3600 秒：本仓库全量迁移压力测试里最慢的单项操作（20000 行
        // 合成 vod 迁移）约 414 秒，给到接近 9 倍余量；生产库如果明显更大，
        // 运维应按实际备份/还原耗时调大这个值。
        //
        // 2026-09-21：pcntl 已装入部署镜像（`deploy/Dockerfile` 的
        // `install-php-extensions` 列表含 pcntl，容器内
        // `extension_loaded('pcntl')` 实测为 true）。也就是说 think-queue
        // worker 的 `--timeout` 从此**真正生效**——`Worker.php:210` 的
        // `supportsAsyncSignals()` 就是 `extension_loaded('pcntl')`，为真
        // 才注册 `pcntl_alarm`。
        //
        // 因此 `deploy/docker-compose.yml` 的三个 worker 都**必须**显式给出
        // `--timeout`，否则 `Work.php:48` 的默认值 60 秒会把长任务直接杀掉
        // （备份/还原、批量替换全部会中途死掉，比不装 pcntl 更差）。现取值：
        // `redis` 连接 540（retry_after=600）、`db` 连接 3300
        // （retry_after=3600）、`data` 连接 840（retry_after=900）——
        // **`--timeout` 必须小于本连接的 `retry_after`**，否则任务还在跑就
        // 被 `retry_after` 重派，等于并发跑两遍。
        //
        // 新增队列/worker 时这一条要一起加，漏了就是「默认 60 秒斩杀」。
        'db' => [
            'type'        => 'redis',
            'queue'       => 'db.backup',
            'host'        => env('cache.host', '127.0.0.1'),
            'port'        => env('cache.port', 6379),
            'password'    => env('cache.password', ''),
            'select'      => 0,
            'timeout'     => 0,
            'persistent'  => false,
            'retry_after' => 3600,
        ],
        // 阶段 12「后台管理全集」计划任务包 12E「批量数据操作」：
        // `data.replace`（`POST /admin/data-replace`/`POST /admin/batch-player`
        // 登记的任务）单开一个连接，既不复用上面的 `db`，也不复用默认的
        // `redis`——见 `app\common\service\data\DataReplaceTaskService`
        // 类文档 Q1 的完整推理，这里只记结论：
        //
        // - 不能复用 `db`：`db.backup`/`db.restore` 是分钟级的全库长任务，
        //   与它们挤在同一个单副本 worker 里，会让通常几秒内完成的批量替换
        //   排在一次正在跑的全库备份/还原后面干等——这正是 12D 当初把
        //   `db.backup`/`db.restore` 从 `redis` 连接分离出去要解决的"长
        //   任务阻塞短任务"问题，只是阻塞的对象换成了批量替换。
        // - 不能复用默认 `redis`：理由对称，不应该让一次批量替换（单条
        //   UPDATE 最多波及 10000 行，但仍是一次可能有感知延迟的写操作）
        //   去挤占 `buffer.flush`/`collect.*` 等任务的处理时机。
        // - 不能"往 `db` 或 `redis` 现有 worker 的 `--queue=` 后面追加
        //   `data.replace`"：`--queue` 只影响这个连接内消费哪些队列名，
        //   不解决上面两条"共用单副本 worker 导致互相阻塞"的问题，追加
        //   队列名并不会让它们变成各自独立的 worker。
        //
        // `retry_after` 取 900 秒（15 分钟）：独立审核第一轮实测——单次
        // 上限 10000 行的子串替换（`DataReplaceTaskService::execute()`
        // 最坏情况）约 8.5 秒，对 900 秒有约 100 倍余量。**`retry_after`
        // 从来不是新建这个连接的理由**（独立审核第一轮返工项 2：早期
        // 文档在别处写过"不能复用 redis 是因为 retry_after 不够用"，与
        // 这个实测数字矛盾，已改写——真实理由是上面的队首阻塞，900 秒
        // 只是顺手留的宽松余量，不是隔离的原因）；明显小于 `db` 连接的
        // 3600 秒，如实反映"批量替换比全库备份/还原轻得多"这个真实差异。
        //
        // 独立审核第一轮 D3 结论：单副本前提依赖的是"每个**队列名**只有
        // 一个消费者进程"，不是"每个连接只有一个进程"——因此即使把
        // `data.replace` 塞回 `db` 连接的配置里，为了隔离队首阻塞仍然
        // 必须新增一个独立的 worker 进程消费它。3 个 worker 服务
        // （`redis`/`db`/`data`）这个数字是隔离需求本身决定的，分不分
        // 连接只影响这个配置文件里十几行配置，不影响需要几个 worker 进程
        // 这个部署复杂度——不要以为"少建一个连接"能省掉一个服务。
        'data' => [
            'type'        => 'redis',
            'queue'       => 'data.replace',
            'host'        => env('cache.host', '127.0.0.1'),
            'port'        => env('cache.port', 6379),
            'password'    => env('cache.password', ''),
            'select'      => 0,
            'timeout'     => 0,
            'persistent'  => false,
            'retry_after' => 900,
        ],
    ],
    // 失败任务持久化（阶段 8「采集与数据交换」计划 8A，v11 取舍 3）：改用
    // database 驱动，配 database/migrations/20260914000001_create_failed_jobs_table.php；
    // worker 跑 `--tries=3`，重试耗尽后写进 failed_jobs 表，不再是 none（静默丢弃）。
    'failed' => [
        'type'  => 'database',
        'table' => 'failed_jobs',
    ],
];
