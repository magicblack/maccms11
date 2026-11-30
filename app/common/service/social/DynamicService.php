<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\service\user\LegacyUserPortrait;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 动态流写入 + 可见性判定的集中入口（阶段 9「互动与社交」计划任务包 9E
 * 「关注 + 私信 + 动态流」）。`dynamic` 表只做写入 + 读取两件事（v11 取舍第
 * 10 条），本类是唯一的写入入口，`app\common\service\social\FeedService`
 * 负责读取（两个时间线）。
 *
 * **七类动态**（计划正文「动态流」）：`fav`/`comment`/`reply`/`follow`/
 * `share`/`danmaku`/`chat`。本仓库在 9E 开工时，`share`（9C 留言板+分享）
 * 与 `danmaku`/`chat`（9D 弹幕+聊天室）两个任务包尚未合并进 `main`
 * （见派单「工作区」一节），因此本类只能把 `fav`（`UserRecordService`）/
 * `comment`+`reply`（`CommentService`）/`follow`（`FollowService`，本包
 * 新增）三类接上真实调用点；`share`/`danmaku`/`chat` 三类的可见性判定已经
 * 对着已存在的 `share_log`/`danmaku`/`chat_message` 表实现并测试
 * （`isVisible()`），9C/9D 落地时只需在各自 Service 成功后调用本类
 * `record()`，不需要再改动本类或 `FeedService`。见交付报告「设计取舍」。
 *
 * **插入后必须拿到可靠 id**（`docs/contracts/conventions.md` 第 8 节）：
 * 统一走 `insertGetId()`，不经过 Model::save()。
 *
 * **可见性方案**（读取时校验，非写入时快照/删除时反向清理——契约
 * `api-feed.md` 有完整代价说明）：`dynamic` 行本身一经写入永不修改/删除，
 * `isVisible()` 在读取时回查各类型的源表当前状态，被删除/被屏蔽的源内容
 * 因此不会出现在任何时间线里，且源内容重新变为可见（如评论审核通过）时
 * 已存在的动态行会自动重新出现，不需要任何补偿写入。
 */
final class DynamicService
{
    public function __construct(private readonly SocialBroadcaster $broadcaster)
    {
    }

    /** @var array<int, string> */
    public const TYPES = ['fav', 'comment', 'reply', 'follow', 'share', 'danmaku', 'chat'];

    /**
     * 写入一条动态。`extra['source_id']` 用于 `comment`/`reply`/`danmaku`/
     * `chat` 四类的可见性判定（指向各自源表的主键），`fav`/`follow` 不需要
     * （分别用 `mid`+`rid`+`user_id`、`pid` 就能定位源关系），`share` 恒可见
     * 不需要。
     *
     * @param array<string, mixed>|null $extra
     *
     * @return int 新建动态的自增 id（真实值，见类文档「插入后必须拿到可靠 id」）
     */
    public function record(int $userId, string $type, int $mid = 0, int $rid = 0, int $pid = 0, string $text = '', ?array $extra = null): int
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('未注册的动态类型：' . $type);
        }

        $row = [
            'user_id'    => $userId,
            'type'       => $type,
            'mid'        => $mid,
            'rid'        => $rid,
            'pid'        => $pid,
            'text'       => $text,
            'extra'      => $extra === null ? null : json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $id = (int) Db::name('dynamic')->insertGetId($row);

        // ：公开类型动态推给发布者的全部粉丝（v10 `Dynamics::saveData()` 只对 `PUBLIC_TYPES` 调 social_broadcast，
        // `Dynamics.php:106-121`；danmaku/chat 不推）。扇出在队列里做，这里只入队。
        if (in_array($type, self::LEGACY_PUBLIC_TYPES, true)) {
            $this->broadcaster->enqueueDynamicsFanout($userId, [
                'id'         => $id,
                'user_id'    => $userId,
                'type'       => $type,
                'mid'        => $mid,
                'rid'        => $rid,
                'pid'        => $pid,
                'text'       => $text,
                'created_at' => $row['created_at'],
            ]);
        }

        return $id;
    }

    /**
     * 一条动态当前是否仍应出现在时间线里：源内容被删除/被屏蔽即不可见。
     * 显式 `match` 穷举全部 `TYPES`，`default` 分支只抛异常（PHPStan
     * 无法从入参的通用 `string` 类型证明前 7 个分支已经穷尽，加这条
     * `default` 是满足静态分析要求，不是放宽运行时语义）——新增动态类型
     * 时若忘了在这里登记可见性规则会直接抛异常快速失败，不会静默判定为
     * 恒可见（同 `ContentVoteService::VISIBILITY_COLUMNS` 白名单先例）。
     *
     * @param array<string, mixed> $row `dynamic` 原始行
     */
    public function isVisible(array $row): bool
    {
        $type = (string) $row['type'];

        /** @var array<string, mixed> $extra */
        $extra = $row['extra'] !== null ? (array) json_decode((string) $row['extra'], true, 512, JSON_THROW_ON_ERROR) : [];

        return match ($type) {
            'fav' => Db::name('user_record')->where([
                'user_id' => (int) $row['user_id'], 'mid' => (int) $row['mid'],
                'rid'     => (int) $row['rid'], 'type' => 2,
            ])->find() !== null,
            'comment', 'reply' => isset($extra['source_id'])
                && Db::name('comment')->where(['id' => (int) $extra['source_id'], 'status' => 1])->find() !== null,
            'follow' => Db::name('user_follow')->where([
                'user_id' => (int) $row['user_id'], 'follow_uid' => (int) $row['pid'], 'status' => 1,
            ])->find() !== null,
            'share'   => true,
            'danmaku' => isset($extra['source_id'])
                && Db::name('danmaku')->where(['id' => (int) $extra['source_id'], 'status' => 1])->find() !== null,
            'chat' => isset($extra['source_id'])
                && Db::name('chat_message')->where(['id' => (int) $extra['source_id'], 'status' => 1])->find() !== null,
            // `$type` 来自 `(string) $row['type']`，静态类型是通用
            // `string`（不是 `TYPES` 的字面量联合），PHPStan 无法据此证明
            // 上面 7 个分支已经穷举——加这条 `default` 只是满足静态分析的
            // 穷尽性检查，语义上仍然是"新增类型忘了在这里登记可见性规则就
            // 直接抛异常快速失败"，不是"静默判定为恒可见"（同类文档
            // 说明）。
            default => throw new \InvalidArgumentException("未登记的动态类型: {$type}"),
        };
    }

    /**
     * v10 `Dynamics::PUBLIC_TYPES`（v10 源码 `application/common/model/
     * Dynamics.php`）：`feed`/`user_dynamics` 两个兼容层读接口的类型白名单，
     * 比 {@see self::TYPES} 少 `danmaku`/`chat` 两类（聊天室场景专属，v10 从
     * 不把它们放进这两个读接口）。只给下面两个 `legacy*` 兼容层读方法用，
     * 写入侧（{@see self::record()}）仍接受全部 7 种类型。
     *
     * @var array<int, string>
     */
    private const LEGACY_PUBLIC_TYPES = ['fav', 'comment', 'reply', 'follow', 'share'];

    /**
     * v10 `lang('dynamics/type_' . $type)` 字面值（`zh-cn` 语言包），本兼容层
     * 固定输出中文，不接入 i18n（与本仓库其它 `Legacy*ApiService` 同口径）。
     *
     * @var array<string, string>
     */
    private const LEGACY_TYPE_TEXT = [
        'fav'     => '收藏',
        'comment' => '评论',
        'reply'   => '回复',
        'follow'  => '关注',
        'share'   => '分享',
    ];

    /**
     * 19L-5 批次六 D55：v10 `Dynamics::feed()` → 模型 `feedData($user_id,
     * $page, $limit)` 的等价物，只给 `LegacyDynamicsApiService::feed()` 用。
     * v10 源码：当前用户一个关注对象都没有时**直接返回空列表**（不查询，
     * 也不套用任何"源内容当前状态"校验），否则查
     * `user_id in (关注的人) AND dynamics_type in PUBLIC_TYPES`，按
     * `dyn_time DESC, dynamics_id DESC`（v11 等价列 `created_at DESC,
     * id DESC`）。
     *
     * **不套用 {@see self::isVisible()}**——v10 `feedData()`/`userData()`
     * 从未对 `dynamic` 行做源内容时效性二次过滤，只按类型白名单 +
     * 关注关系（`feed`）/`user_id`（`user_dynamics`）过滤。本方法逐字对应
     * v10，不额外收紧，登记为 D55（非安全相关，行为完全在 v10 既有范围内，
     * 不属于需作者裁决的安全项；与 v11 原生 {@see FeedService}（游标分页 +
     * `isVisible()` 过滤、类型不设白名单）并存，互不影响，互不复用）。
     *
     * 关注人 id 集合直接查 `user_follow`（`status = 1`），不经
     * {@see FollowService}——同 {@see ShareService} 既有先例（其两个
     * `legacy*` 兼容层方法同样直接查表，不跨 Service 调用）。
     *
     * @return array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>}
     */
    public function legacyFeedForUser(int $userId, int $page, int $limit): array
    {
        $page  = max(1, $page);
        $limit = min(100, max(1, $limit));

        /** @var array<int, int> $followIds */
        $followIds = array_map('intval', Db::name('user_follow')
            ->where(['user_id' => $userId, 'status' => 1])
            ->column('follow_uid'));

        if ($followIds === []) {
            return ['total' => 0, 'page' => $page, 'limit' => $limit, 'list' => []];
        }

        return $this->legacyListData(
            ['user_id' => $followIds, 'type' => self::LEGACY_PUBLIC_TYPES],
            $page,
            $limit,
        );
    }

    /**
     * 19L-5 批次六 D55：v10 `Dynamics::user_dynamics()` → 模型
     * `userData($uid, $page, $limit)` → `listData(['user_id' => $uid,
     * 'dynamics_type' => ['in', PUBLIC_TYPES]], ...)` 的等价物，保留旧入口
     * 三参数签名并委托中性公开列表。只按目标用户
     * `user_id` + 类型白名单过滤，**不做任何关注/好友关系校验**——v10
     * 源码本就没有这层限制（任何调用方，含匿名，只要给出 `uid >= 1` 就能
     * 看到该用户的公开动态列表），逐字照抄，同属 D55。
     *
     * @return array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>}
     */
    public function legacyListForUser(int $targetUserId, int $page, int $limit): array
    {
        return $this->publicListForUser($targetUserId, $page, $limit);
    }

    /**
     * @return array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>}
     */
    public function publicListForUser(int $targetUserId, int $page, int $limit): array
    {
        $page  = max(1, $page);
        $limit = min(100, max(1, $limit));

        return $this->legacyListData(
            ['user_id' => $targetUserId, 'type' => self::LEGACY_PUBLIC_TYPES],
            $page,
            $limit,
        );
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>}
     */
    private function legacyListData(array $where, int $page, int $limit): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('dynamic')->where($where);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $limit)->select()->toArray();

        return ['total' => $total, 'page' => $page, 'limit' => $limit, 'list' => $this->legacyDecorate($rows)];
    }

    /**
     * v10 `Dynamics::listData()`/`feedData()` 共用的行装饰：`user_name`
     * （昵称优先，否则用户名）、`user_portrait`（D37 已改回 v10：无头像或会员不存在输出
     * `mac_get_user_portrait()` 的默认图，见 {@see LegacyUserPortrait}）、
     * `dynamics_type_text`（v10 `lang('dynamics/type_' . $type)` 字面值）。
     * 按 `user_id` 批量查一次 `user` 表，不逐行查询。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function legacyDecorate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows)));

        /** @var array<int, array<string, mixed>> $userRows */
        $userRows = Db::name('user')->whereIn('id', $userIds)->field(['id', 'name', 'nick_name', 'portrait'])->select()->toArray();
        $users    = [];
        foreach ($userRows as $u) {
            $users[(int) $u['id']] = $u;
        }

        return array_map(static function (array $row) use ($users): array {
            $userId   = (int) $row['user_id'];
            $u        = $users[$userId] ?? null;
            $userName = '';
            $portrait = '';
            if ($u !== null) {
                $userName = ((string) $u['nick_name']) !== '' ? (string) $u['nick_name'] : (string) $u['name'];
                $portrait = (string) $u['portrait'];
            }

            $type = (string) $row['type'];
            //  第 3c 批：v10 关注动态存 `dyn_rid=被关注人, dyn_pid=0`（`common/model/Follow.php:147`），v11 存 `pid=被关注人`；
            // 兼容层按 v10 形状输出（迁入行与 v11 新写行同样处理）。
            $legacyRid = $type === 'follow' ? (int) $row['pid'] : (int) $row['rid'];
            $legacyPid = $type === 'follow' ? 0 : (int) $row['pid'];

            return [
                'dynamics_id'        => (int) $row['id'],
                'user_id'            => $userId,
                'dynamics_type'      => $type,
                'dyn_mid'            => (int) $row['mid'],
                'dyn_rid'            => $legacyRid,
                'dyn_pid'            => $legacyPid,
                'dyn_text'           => (string) $row['text'],
                'dyn_time'           => (string) $row['created_at'] !== '' ? strtotime((string) $row['created_at']) : 0,
                'user_name'          => $userName,
                'user_portrait'      => LegacyUserPortrait::of($portrait),
                'dynamics_type_text' => self::LEGACY_TYPE_TEXT[$type] ?? '',
            ];
        }, $rows);
    }
}
