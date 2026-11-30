<?php

declare(strict_types=1);

namespace app\common\service\queue;

use InvalidArgumentException;

/**
 * 队列名显式注册表（阶段 18「部署编排」计划任务包 18J，同 18G
 * `app\common\service\schedule\ScheduleRegistry` 的根治思路，遵守阶段
 * 12F 取舍 7 的既定口径：显式静态清单，不扫描类目录、不由配置值拼名字）。
 *
 * **起因**：三个 worker（部署侧角色 `queue`/`queue-db`/`queue-data`，
 * 各自消费 `config/queue.php` 的 `redis`/`db`/`data` 一个连接）的
 * `--queue=` 参数在 `../deploy/`（仓库外、手工管理、不进版本控制）里是
 * 一份硬编码清单，与代码侧 `Queue::push()` 实际用到的队列名脱节——
 * 与 18G 修复的 scheduler shell 循环硬编码是完全同源的失败模式（部署
 * 文件维护一份清单、代码侧新增没人同步、没有任何检查工具会报）。本表
 * 是队列名这一侧的单一来源；`php think queue:names --role=<角色>`
 * （{@see \app\common\command\QueueNames}）从本表现查现算输出，取代
 * 部署文件里的手工清单。
 *
 * **角色与连接的对应关系**（四个 worker 角色的分工是既有的，本表不改，
 * 只是把它显式登记下来）——依据 `config/queue.php` 的连接定义 + 全仓
 * `Queue::push()`/`Queue::connection()` 调用点逐一核实，不是猜测：
 *
 * - `queue`：消费默认连接 `redis`（`config/queue.php` `'default' =>
 *   env('queue.type', 'redis')`）。凡是裸调用 `Queue::push(...)`（不经
 *   `Queue::connection()`）的队列名都落在这个连接上——本表登记的
 *   `queue` 角色队列名，逐一核实过对应 push 点确实是裸调用。
 * - `queue-db`：消费独立连接 `db`（`config/queue.php` 注释：「`db.backup`/
 *   `db.restore` 单开一个连接，不复用上面的 `redis`」）。两条 push 点都在
 *   `app\common\service\database\BackupTaskService`，显式
 *   `Queue::connection(self::QUEUE_CONNECTION)->push(...)`，
 *   `QUEUE_CONNECTION = 'db'`。
 * - `queue-data`：消费独立连接 `data`（`config/queue.php` 注释：
 *   「`data.replace`……单开一个连接，既不复用上面的 `db`，也不复用默认的
 *   `redis`」）。唯一 push 点在
 *   `app\common\service\data\DataReplaceTaskService`，显式
 *   `Queue::connection(self::QUEUE_CONNECTION)->push(...,
 *   self::QUEUE_NAME)`，`QUEUE_CONNECTION = 'data'`、`QUEUE_NAME =
 *   'data.replace'`。
 * - `queue-ai-member`：消费默认连接 `redis` 上的
 *   `ai.task.member`。会员生图（`MemberAiImageService`）与会员片单
 *   （`MemberPlaylistService`）的 `MemberAiImageJob`/`MemberPlaylistJob`
 *   从 `ai.task` 迁到这条专用队列，与后台 `TaskJob`/`ThemeAiJob`/
 *   `ThemeAiImageJob`（仍走 `ai.task`）隔离——后台任务不再被会员任务在
 *   「同队列先来先服务」下排队阻塞。独立 worker 服务 `queue-ai-member`
 *   （`docker/common/workers.yml`）只消费这条队列，`queue` 角色清单
 *   **不包含** `ai.task.member`。
 *
 * **登记条目**：`ENTRIES` 数组是唯一权威清单，条目数与
 * `php think queue:names` 的输出现查现算，本注释不再写死会过期的累计
 * 数字（历史新增记录见 18J 及后续各任务包计划文档； 起新增
 * `ai.task.member`，role 见上）。条目与全仓
 * `Queue::push()`/`Queue::later()` 实际出现的队列名字面量的一一对应
 * （正向：调用点必须登记；反向：登记的名字必须有调用点）由
 * `tests/Unit/Queue/QueueRegistryScanTest.php` 的正反两条防线保证。
 */
final class QueueRegistry
{
    public const ROLE_QUEUE           = 'queue';
    public const ROLE_QUEUE_DB        = 'queue-db';
    public const ROLE_QUEUE_DATA      = 'queue-data';
    public const ROLE_QUEUE_AI_MEMBER = 'queue-ai-member';

    /** @var array<int, string> */
    public const ROLES = [
        self::ROLE_QUEUE,
        self::ROLE_QUEUE_DB,
        self::ROLE_QUEUE_DATA,
        self::ROLE_QUEUE_AI_MEMBER,
    ];

    /**
     * @var array<string, array{role: string, description: string}>
     */
    private const ENTRIES = [
        // ---- role: queue（默认 redis 连接，裸 Queue::push()）----
        'ai.task' => [
            'role'        => self::ROLE_QUEUE,
            'description' => 'AI 调用执行（app\\common\\job\\Ai\\TaskJob，阶段16C AiJobService::enqueue() 入队；部署侧一直漏配，见本包计划文档）',
        ],
        'annex.init' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '附件台账重建预览/执行（app\\common\\job\\Annex\\InitJob，阶段18T，POST /admin/annexes/init(/execute) 入队；低频人工触发，不复用独立连接）',
        ],
        'annex.scan' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '附件台账扫存储预览/执行（app\\common\\job\\Annex\\ScanJob，阶段18T，POST /admin/annexes/scan(/execute) 入队；低频人工触发，不复用独立连接）',
        ],
        'annex.verify' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '附件台账核对预览/执行（app\\common\\job\\Annex\\VerifyJob，阶段18T，POST /admin/annexes/verify(/execute) 入队；低频人工触发，不复用独立连接）',
        ],
        'buffer.flush' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '刷写单个异步缓冲计数到业务表（app\\common\\job\\Buffer\\FlushJob，CounterBuffer::incr() 达阈值时投递）',
        ],
        'cj.content' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '自定义规则采集·阶段二取内容（app\\common\\job\\Cj\\ContentJob，阶段8D）',
        ],
        'cj.publish' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '自定义规则采集·阶段三发布（app\\common\\job\\Cj\\PublishJob，阶段8D）',
        ],
        'cj.url' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '自定义规则采集·阶段一取链接（app\\common\\job\\Cj\\UrlJob，阶段8D）',
        ],
        'collect.fetch' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '采集抓页（app\\common\\job\\Collect\\FetchJob，阶段8B）',
        ],
        'collect.image' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '采集图片下载（app\\common\\job\\Collect\\ImageJob，阶段8B）',
        ],
        'collect.health_check' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '资源站健康检测（app\\common\\job\\Collect\\HealthCheckJob，阶段18M，collect:health-check 命令入队；阶段18N-A 起同时被 app\\common\\job\\ResourceHub\\DispatchJob（resource-hub:health-check 命令入队，取目录后逐条投递）与 app\\common\\job\\ResourceHub\\CheckJob 复用，同一类探测工作不另开队列）',
        ],
        'collect.ingest' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '采集入库（app\\common\\job\\Collect\\IngestJob，阶段8B）',
        ],
        'custom_schedule.run' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '执行站长自定义定时任务（app\\common\\job\\CustomSchedule\\RunJob，阶段19，custom-schedule:dispatch-due 命令 / 立即执行端点入队）',
        ],
        'content.batch' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '内容按筛选批量分片执行（app\\common\\job\\Content\\BatchJob，，POST /admin/{vods,arts,mangas,websites}/batch 的 filter 模式入队；每次投递处理 5 块后自我重投）',
        ],
        'playfail.batch' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '播放失败按筛选批量处置（app\\common\\job\\Content\\PlayFailBatchJob，，POST /admin/play-fails/batch 入队；去重影片数被 20000 硬顶封顶，单任务一次 job 内完成）',
        ],
        'content_quality.rebuild' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '内容质量分批量重算（app\\common\\job\\ContentQuality\\RebuildJob，阶段16E，quality:rebuild 命令入队；部署侧一直漏配，见本包计划文档）',
        ],
        'ext.sync' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '外部数据源同步（app\\common\\job\\Ext\\SyncJob，阶段8，collect:dispatch-due 命令入队）',
        ],
        'image.localize' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '图片本地化异步分批执行（app\\common\\job\\Image\\LocalizeJob，阶段18T，POST /admin/images/localize 入队；复用默认 redis 连接与其默认 retry_after=600 秒即够，崩溃恢复语义同 integrity.scan——安全重来一遍）',
        ],
        'integrity.scan' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '文件完整性异步比对（app\\common\\job\\Integrity\\ScanJob，阶段18K-A，POST /admin/safety/integrity/scan 入队；只读比对本地文件与对象存储清单，不需要独立连接，复用默认 redis 连接与其默认 retry_after=600 秒即够）',
        ],
        'malware.clean' => [
            'role'        => self::ROLE_QUEUE,
            'description' => 'DB 挂马异步清洗（app\\common\\job\\Malware\\CleanJob，阶段18K-B，POST /admin/safety/malware/clean 入队；低频人工触发、命中行数受限于扫描阶段产生的结果集，不复用独立连接）',
        ],
        'malware.scan' => [
            'role'        => self::ROLE_QUEUE,
            'description' => 'DB 挂马异步扫描（app\\common\\job\\Malware\\ScanJob，阶段18K-B，POST /admin/safety/malware/scan 入队；只读扫描，复用默认 redis 连接与其默认 retry_after=600 秒即够）',
        ],
        'mail.send' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '邮件发送（app\\common\\job\\Mail\\SendJob，阶段10B）',
        ],
        'notify.push' => [
            'role'        => self::ROLE_QUEUE,
            'description' => 'Web Push 批次投递（app\\common\\job\\Notify\\PushJob，阶段10）',
        ],
        'schedule.run' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '执行 ScheduleRegistry 登记的定时任务命令（app\\common\\job\\Schedule\\RunJob，阶段12F，后台手动触发）',
        ],
        'seo.push' => [
            'role'        => self::ROLE_QUEUE,
            'description' => 'SEO 主动推送（app\\common\\job\\Seo\\PushJob，阶段13E；部署侧一直漏配，见本包计划文档）； 起另含批量推送逐页接力 BatchPageJob',
        ],
        'sms.send' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '短信发送（app\\common\\job\\Sms\\SendJob，阶段10C）',
        ],
        'social.dynamics_fanout' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '公开类型动态推给发布者全部粉丝（app\\common\\job\\Social\\DynamicsFanoutJob，，每批 500 个粉丝）',
        ],
        'static.warm' => [
            'role'        => self::ROLE_QUEUE,
            'description' => '静态生成／page_cache 预热（app\\common\\job\\Static\\WarmJob，阶段18U，POST /admin/static/build 入队；实测单页渲染+写缓存耗时后判定复用默认 redis 连接即够，见  第 7 节第 6 条）',
        ],

        // ---- role: queue-ai-member（默认 redis 连接，会员 AI 专用消费者）----
        'ai.task.member' => [
            'role'        => self::ROLE_QUEUE_AI_MEMBER,
            'description' => '会员 AI 异步任务（app\\common\\job\\Ai\\MemberAiImageJob 与 app\\common\\job\\Ai\\MemberPlaylistJob， 会员/后台队列隔离，MemberAiImageService/MemberPlaylistService 入队）',
        ],

        // ---- role: queue-db（独立 db 连接）----
        'db.backup' => [
            'role'        => self::ROLE_QUEUE_DB,
            'description' => '整库备份（app\\common\\job\\Db\\BackupJob，阶段12D，独立 db 连接）',
        ],
        'db.restore' => [
            'role'        => self::ROLE_QUEUE_DB,
            'description' => '整库还原（app\\common\\job\\Db\\RestoreJob，阶段12D，独立 db 连接）',
        ],
        'system.migrate' => [
            'role'        => self::ROLE_QUEUE_DB,
            'description' => '后台执行待执行的数据库迁移（app\\common\\job\\System\\MigrateJob，，POST /admin/system/migrations/run 入队；分钟级长任务，同备份还原走 db 连接）',
        ],

        // ---- role: queue-data（独立 data 连接）----
        'data.replace' => [
            'role'        => self::ROLE_QUEUE_DATA,
            'description' => '批量数据替换（app\\common\\job\\Data\\DataReplaceJob，阶段12E，独立 data 连接）',
        ],
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $name): bool
    {
        return array_key_exists($name, self::ENTRIES);
    }

    /**
     * @return array{name: string, role: string, description: string}
     */
    public static function get(string $name): array
    {
        if (!self::isKnown($name)) {
            throw new InvalidArgumentException("未登记的队列名：{$name}");
        }

        return ['name' => $name, ...self::ENTRIES[$name]];
    }

    /**
     * @return array<int, array{name: string, role: string, description: string}>
     */
    public static function all(): array
    {
        $result = [];
        foreach (self::ENTRIES as $name => $entry) {
            $result[] = ['name' => $name, ...$entry];
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    public static function names(): array
    {
        return array_keys(self::ENTRIES);
    }

    /**
     * 指定 worker 角色应当消费的队列名，按字典序排列（供
     * `php think queue:names --role=` 输出，确定性顺序）。
     *
     * @return array<int, string>
     */
    public static function namesForRole(string $role): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException("未知的 worker 角色：{$role}");
        }

        $names = [];
        foreach (self::ENTRIES as $name => $entry) {
            if ($entry['role'] === $role) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }
}
