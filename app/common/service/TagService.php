<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\Pinyin;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 标签字典（阶段 1「配置入库」计划做法第 5 条）：`tag`（全局唯一 name）+
 * `content_tag(mid,rid,tag_id,sort)`。名称规范化、slug 生成、删除限制在这里；
 * 关联表写入由各内容切片调用 `sync()`，本计划只交付这一个同步方法与 CRUD 字典
 * 维护端点。
 */
final class TagService
{
    /** `tag.slug` 列宽（独立审核第一轮 P1-1）。 */
    private const SLUG_MAX_LENGTH = 60;

    /**
     * 标签名上限 = `tag.name` 列宽：v10 `*_tag` 最宽 255，单个标签最长 255 字符，
     * 原 60 会让迁移在超长标签上整步失败。
     */
    private const NAME_MAX_LENGTH = 255;

    /**
     * 独立审核第二轮 P2-2：`slug` 现在有唯一索引（`uk_slug`，迁移同步补上），
     * 不同名称转写出同一个 slug（如 `café`/`cafe` 都转成 `cafe`）时先按数字
     * 后缀重试有限次数，仍然撞车再退化成哈希后缀重试有限次数——两段都有
     * 上限，不会死循环。
     */
    private const SLUG_SUFFIX_ATTEMPTS = 20;

    /**
     * 去首尾空白、连续空白合并为一个空格（计划做法第 5 条）。
     */
    public static function normalizeName(string $name): string
    {
        $name = trim($name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);

        return $name;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('tag')->order('id', 'asc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $name): array
    {
        $name = self::normalizeName($name);
        $this->assertNameValid($name);
        $this->assertNameAvailable($name, null);

        try {
            $id = $this->insertTagRow($name);
        } catch (DuplicateException) {
            // 独立审核第一轮 P2-1：上面的 assertNameAvailable() 是「先查后插」，
            // 判重和插入之间有窗口期，并发请求可能都通过判重、都尝试插入同名行；
            // `tag.name` 有唯一索引 `uk_name`，第二个插入会被 MySQL 拒绝
            // （1062，think-orm 转成 DuplicateException），直接映射成跟同步判重
            // 一样的业务码，不让它冒泡成未捕获异常。
            throw new ApiException(ErrorCode::TagNameDuplicate);
        }

        return $this->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function update(int $id, string $name): array
    {
        $this->findOrFail($id);

        $name = self::normalizeName($name);
        $this->assertNameValid($name);
        $this->assertNameAvailable($name, $id);

        $this->updateTagRow($id, $name, $this->slugFor($name));

        return $this->findOrFail($id);
    }

    /**
     * 独立审核第二轮 P2-2：改名同样可能撞上另一个标签已经占用的 slug（比如
     * 改成 `café`，而 `cafe` 已经存在），跟 `insertTagRow()` 同一套数字后缀→
     * 哈希后缀重试逻辑；`uk_name` 冲突（同 `create()`：`assertNameAvailable()`
     * 与这条 UPDATE 之间的并发窗口期）仍然映射成 `tag_name_duplicate`。
     */
    private function updateTagRow(int $id, string $name, string $baseSlug): void
    {
        for ($attempt = 0; $attempt <= self::SLUG_SUFFIX_ATTEMPTS; $attempt++) {
            $slug = $attempt === 0 ? $baseSlug : $this->slugWithSuffix($baseSlug, (string) ($attempt + 1));

            try {
                Db::name('tag')->where('id', $id)->update(['name' => $name, 'slug' => $slug]);

                return;
            } catch (DuplicateException $e) {
                if (!self::isSlugConflict($e)) {
                    throw new ApiException(ErrorCode::TagNameDuplicate);
                }
            }
        }

        for ($attempt = 0; $attempt < self::SLUG_SUFFIX_ATTEMPTS; $attempt++) {
            $slug = $this->slugWithHashSuffix($baseSlug, $name . '#' . $attempt);

            try {
                Db::name('tag')->where('id', $id)->update(['name' => $name, 'slug' => $slug]);

                return;
            } catch (DuplicateException $e) {
                if (!self::isSlugConflict($e)) {
                    throw new ApiException(ErrorCode::TagNameDuplicate);
                }
            }
        }

        throw new ApiException(ErrorCode::InternalError);
    }

    /**
     * `ids` 中任意一个仍被 `content_tag` 引用即整批拒绝（与分类切片
     * `type_has_content` 同一设计语言：不做"能删的先删、跳过不能删的"）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): void
    {
        // 独立审核第一轮 P2-3：重复 id（如 `[5,5]`）先去重——不去重的话下面
        // `count($rows) !== count($ids)` 会把「同一行命中两次」误判成「有一个
        // id 不存在」，对着明明存在的标签返回 404。
        $ids = array_values(array_unique($ids));

        Db::transaction(function () use ($ids): void {
            $rows = Db::name('tag')->whereIn('id', $ids)->lock(true)->select()->toArray();

            if (count($rows) !== count($ids)) {
                throw new ApiException(ErrorCode::NotFound);
            }

            $inUse = Db::name('content_tag')->whereIn('tag_id', $ids)->count();
            if ($inUse > 0) {
                throw new ApiException(ErrorCode::TagInUse);
            }

            Db::name('tag')->whereIn('id', $ids)->delete();
        });
    }

    /**
     * 同步一个内容的标签集合：名称规范化、find-or-create、按「解析出的 tag_id
     * 首次出现顺序」写连续的 `sort`（从 1 开始）、多余的关联行删除。幂等——
     * 重复调用相同 `names` 结果不变。
     *
     * 独立审核第一轮 P2-2：去重不能按「规范化后的 PHP 字符串」做——`tag.name`
     * 是 `utf8mb4_0900_ai_ci`（大小写、全半角不敏感），`['A','B','a']` 里的
     * `'A'`/`'a'` 在 DB 里 `find-or-create` 会解析成同一个 tag_id，但 PHP 字符串
     * 比较 `'A' !== 'a'`，按字符串去重会把它们当成两个不同标签，各自占一个
     * `sort`，导致同一个 tag_id 出现两行、`sort` 也不连续。改成先逐个
     * find-or-create 拿到 tag_id，再按 tag_id 去重（保留首次出现的位置），
     * 最后按去重后的顺序把 `sort` 连续重编号。
     *
     * 独立审核第二轮 P2-1：find-or-create 不再跟 content_tag 写入挤在同一个
     * 事务里——两个并发 `sync()` 以相反顺序创建同一批新标签名时（如 worker1
     * `sync(['x-i','y-i'])`、worker2 `sync(['y-i','x-i'])`），如果每次都在一个
     * 事务内依次对 `x`、`y`（或 `y`、`x`）加锁，两个事务会以相反顺序互相等待
     * 对方持有的锁，InnoDB 检测到后以 `1213 Deadlock` 杀掉其中一个（实测：
     * 双进程各跑 200 次交叉顺序 sync，约一半抛出未捕获的 `PDOException`）。
     * 拆成两步（审核意见要求的两处修复都做）：
     * 1) 按「规范化后的名称」排序（不是按传入顺序），逐个 find-or-create——
     *    每次调用不再包在外层事务里，是独立的自动提交语句，不会跨多个名称
     *    持有锁；排序固定了两个并发调用对 `tag` 表加锁的顺序，不会出现
     *    「一个先锁 x 再等 y、另一个先锁 y 再等 x」这种交叉等待。
     * 2) 解析出全部 tag_id 后，只用一个事务读写 content_tag（这张表按
     *    `(mid,rid)` 操作，不同内容之间不冲突）。
     * `sort` 仍然按 `$normalized`（去重前，也就是调用方传入的原始顺序）编号，
     * 排序只影响 find-or-create 的加锁顺序，不影响关联表里记录的展示顺序。
     *
     * 双重保险：`withDeadlockRetry()` 包住每一次 find-or-create 与最终写
     * content_tag 的事务——单行 INSERT 遇到并发插入同一个唯一键时，InnoDB
     * 有文档记录的行为是可能报 1213 而不是 1062（两个事务都先拿到 insert
     * intention lock 再互相等待对方的间隙锁），排序只能消除「多行范围」内的
     * 交叉等待，消不掉这种「单行」层面的锁冲突，所以两处修复都需要。
     *
     * 第三轮独立审核 P3-4（已知限制，可接受）：find-or-create 循环里，一批
     * `$names` 有多个新名称时，每个名称各自一次独立的自动提交 INSERT（不在
     * 同一个事务里，见上面 P2-1 的拆分），如果中途某个名称校验失败（如超长）
     * 抛出异常，前面已经成功 INSERT 的 `tag` 行不会被回滚——留下一个孤立的
     * `tag` 行（没有任何 `content_tag` 关联，因为最终写 `content_tag` 那一步
     * 还没跑到）。这类孤立行不影响正确性（`tag.name` 唯一索引保证下次同名
     * `sync()`/`create()` 会复用它，不会重复创建；`recount()`/后台标签列表
     * 也能正常看到并按 P3-5 之类的清理流程手动处理），只是「资源占用」层面
     * 的已知限制，不在这轮修复范围内（同样记录在计划文档「已知限制」一节）。
     *
     * 第四轮独立审核 P3-3：`withDeadlockRetry()` 里判断"是否已经处于外层
     * 事务中"（见该方法与 `inTransaction()` 的 PHPDoc）用的是
     * `Db::connect()`——不传参数解析到的是**默认连接**（`config('database.
     * default')`，本项目里就是 `mysql` 这一个连接）。`sync()` 全程也只用
     * 默认连接（`Db::name(...)`/`Db::transaction(...)` 同样都不传连接名），
     * 两者读的是同一条连接，判断是准的；但如果以后有调用方通过
     * `Db::connect('其它连接名')` 在非默认连接上开事务、又在那个事务里调用
     * `sync()`，这里的 `inTransaction()` 检测不到那个连接上的事务（检测的
     * 是默认连接，不是"调用方当前活跃的随便哪条连接"），会被误判成"不在
     * 事务中"从而错误地允许重试——目前项目只有一个 `mysql` 连接，不构成
     * 实际风险，仅在此注明这个前提，避免以后接入多连接时被这里的假设绊倒。
     *
     * @param array<int, string> $names
     */
    public function sync(int $mid, int $rid, array $names): void
    {
        $this->attachIds($mid, $rid, $this->resolveIds($names));
    }

    /**
     * `sync()` 的第一段：find-or-create，返回按调用方传入顺序去重后的
     * `tag_id` 列表（阶段 2B「影片核心」计划做法第 2 条第 1 点：这一步不在
     * `VodService::save()` 的写事务与死锁重试范围内，独立拆出供其复用）。
     * 行为与原 `sync()` 完全一致，只是把结果的应用（写 `content_tag`）挪到
     * `attachIds()`。
     *
     * @param array<int, string> $names
     *
     * @return array<int, int>
     */
    public function resolveIds(array $names): array
    {
        $normalized = [];
        foreach ($names as $name) {
            $value = self::normalizeName($name);
            if ($value !== '') {
                $normalized[] = $value;
            }
        }

        $sortedForLocking = $normalized;
        sort($sortedForLocking);

        $tagIdByName = [];
        foreach ($sortedForLocking as $name) {
            if (!isset($tagIdByName[$name])) {
                $tagIdByName[$name] = DeadlockRetry::run(
                    fn (): int => $this->findOrCreateTagId($name),
                );
            }
        }

        $tagIds = [];
        foreach ($normalized as $name) {
            $tagId = $tagIdByName[$name];
            if (!in_array($tagId, $tagIds, true)) {
                $tagIds[] = $tagId;
            }
        }

        return $tagIds;
    }

    /**
     * `sync()` 的第二段：把已解析好的 `tag_id` 列表写进 `content_tag`
     * （多余的关联行删除，`sort` 按传入顺序从 1 编号）。
     *
     * @param array<int, int> $tagIds
     */
    public function attachIds(int $mid, int $rid, array $tagIds): void
    {
        DeadlockRetry::run(function () use ($mid, $rid, $tagIds): void {
            Db::transaction(function () use ($mid, $rid, $tagIds): void {
                $existingIds = Db::name('content_tag')
                    ->where('mid', $mid)->where('rid', $rid)
                    ->column('tag_id');

                $toRemove = array_diff($existingIds, $tagIds);
                if ($toRemove !== []) {
                    Db::name('content_tag')
                        ->where('mid', $mid)->where('rid', $rid)
                        ->whereIn('tag_id', $toRemove)
                        ->delete();
                }

                foreach ($tagIds as $index => $tagId) {
                    /** @var \think\db\Query $query */
                    $query = Db::name('content_tag');
                    $query->duplicate(['sort'])->insert([
                        'mid'    => $mid,
                        'rid'    => $rid,
                        'tag_id' => $tagId,
                        'sort'   => $index + 1,
                    ]);
                }
            });
        });
    }

    /**
     * 按 `content_tag` 实际引用数重算全部标签的 `use_count`（`php think tag:recount`）。
     *
     * 不对 `content_tag` 加锁：这条命令通常是运维手动/定时跑的批量任务，跟它
     * 同时发生的 `sync()` 写入如果落在重算的间隙，`use_count` 会有一次性的
     * 瞬时偏差（下次重算或下次这个标签的 `sync()` 会自然纠正），换取不用在
     * 这条命令运行期间拿一把全表锁挡住所有内容的标签写入——契约
     * `Tag.use_count` 字段说明已注明这个字段只在 `recount` 之后是准确值。
     */
    public function recount(): void
    {
        Db::transaction(function (): void {
            // think-orm 的 update() 要求必须带 where 条件（否则抛
            // `miss update condition`），`id > 0` 对自增主键恒成立，等价于
            // 「全表更新」但满足这个校验。
            Db::name('tag')->where('id', '>', 0)->update(['use_count' => 0]);

            // Db::name() 的声明返回类型是 think\db\BaseQuery（无 group()），实际运行时
            // 是 think\db\Query；同 TypeService::countsByType() 的处理，用 @var 显式
            // 标注给 PHPStan，不改变运行时行为。
            /** @var \think\db\Query $query */
            $query  = Db::name('content_tag');
            $counts = $query
                ->field('tag_id, count(*) as cnt')
                ->group('tag_id')
                ->select()
                ->toArray();

            foreach ($counts as $row) {
                Db::name('tag')->where('id', (int) $row['tag_id'])->update(['use_count' => (int) $row['cnt']]);
            }
        });
    }

    private function findOrCreateTagId(string $name): int
    {
        $existing = Db::name('tag')->where('name', $name)->find();
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        try {
            return $this->insertTagRow($name);
        } catch (DuplicateException) {
            // 独立审核第一轮 P2-1：判重（上面的 where('name',...)）和插入之间的
            // 窗口期里，另一个并发的 sync() 可能已经抢先插入了同名行——MySQL/
            // InnoDB 的重复键错误不会让当前事务整体失败（不同于 PostgreSQL），
            // 重新查一次直接拿对方插入的那一行即可，不需要重试插入。
            //
            // 这里必须用 `lock(true)`（SELECT ... FOR UPDATE）而不是普通
            // SELECT：`sync()` 把 findOrCreateTagId() 包在一个事务里，
            // InnoDB 默认隔离级别 REPEATABLE READ 下，事务的一致性读快照
            // 在事务内第一条语句时就已经建立——如果这条事务更早已经做过别的
            // 普通 SELECT（比如上面判重那次 where('name',...)->find()），
            // 之后哪怕再查一次，看到的仍是那个旧快照，不会包含刚才导致
            // 1062 的那一行"在别的事务提交之后"的最新状态。`lock(true)`
            // 是加锁读（current read），绕过快照直接读最新已提交数据，
            // 真实并发测试（TagServiceSyncTest 里用两个数据库连接）验证过
            // 这里如果只用普通 SELECT 会查到 null。
            $existing = Db::name('tag')->where('name', $name)->lock(true)->find();

            if ($existing === null) {
                // 理论上不会发生（刚刚才因为唯一键冲突失败，说明那一行确实存在）；
                // 真的查不到时不要吞掉异常悄悄返回一个假 id，原样抛出。
                throw new ApiException(ErrorCode::InternalError);
            }

            return (int) $existing['id'];
        }
    }

    /**
     * 生成非空 slug 后插入一行新标签（`slugFor()` 保证非空——独立审核第二轮
     * P2-2 更正：不再对空 slug 422，见 `slugFor()` 的文档注释）；`slug` 撞上
     * 另一个标签已占用的值时数字后缀→哈希后缀重试，见 `tryInsertTagRow()`
     * 外层的重试循环。
     *
     * 独立审核第一轮 P1-1：这里也要重复一次 `assertNameValid()`（名称长度
     * 上限）——`create()`/`update()` 在调用这个方法之前已经各自校验过一次，
     * 但 `sync()` 的 `findOrCreateTagId()` 是直接调用这个方法，中间没有走
     * `assertNameValid()`，如果这里不再校验一次，超过 `tag.name` 列宽
     * 的名称会在插入时抛未捕获的 `1406 Data too
     * long`（`sync()` 对超长名与 `create()` 同口径：422，不是各写各的判断）。
     */
    private function insertTagRow(string $name): int
    {
        $this->assertNameValid($name);
        $baseSlug = $this->slugFor($name);

        for ($attempt = 0; $attempt <= self::SLUG_SUFFIX_ATTEMPTS; $attempt++) {
            $slug = $attempt === 0 ? $baseSlug : $this->slugWithSuffix($baseSlug, (string) ($attempt + 1));

            try {
                return $this->tryInsertTagRow($name, $slug);
            } catch (DuplicateException $e) {
                if (!self::isSlugConflict($e)) {
                    // uk_name 冲突——不是这里该处理的（调用方 create()/
                    // findOrCreateTagId() 各自决定怎么应对同名冲突）。
                    throw $e;
                }
                // uk_slug 冲突，换下一个数字后缀重试。
            }
        }

        // 数字后缀重试上限内仍然全部撞车——极端情况（同一个 base slug 已经被
        // 20+ 个不同名称占用），退化成哈希后缀再试一轮，仍然有上限。
        for ($attempt = 0; $attempt < self::SLUG_SUFFIX_ATTEMPTS; $attempt++) {
            $slug = $this->slugWithHashSuffix($baseSlug, $name . '#' . $attempt);

            try {
                return $this->tryInsertTagRow($name, $slug);
            } catch (DuplicateException $e) {
                if (!self::isSlugConflict($e)) {
                    throw $e;
                }
            }
        }

        // 理论上不会走到这里（40 次重试仍然全部撞车）；不悄悄吞掉，原样报错。
        throw new ApiException(ErrorCode::InternalError);
    }

    private function tryInsertTagRow(string $name, string $slug): int
    {
        return (int) Db::name('tag')->insertGetId([
            'name'       => $name,
            'slug'       => $slug,
            'use_count'  => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 独立审核第二轮 P2-2：`DuplicateException` 不区分是 `uk_name` 还是
     * `uk_slug` 撞车，MySQL 的错误信息里带了具体的索引名（如
     * `for key 'tag.uk_slug'`），从消息文本里判断——`think-orm` 没有把索引名
     * 结构化暴露出来，只能这样识别。
     */
    private static function isSlugConflict(DuplicateException $e): bool
    {
        return str_contains($e->getMessage(), 'uk_slug');
    }

    private function slugWithSuffix(string $baseSlug, string $suffix): string
    {
        $suffix = '-' . $suffix;
        $base   = mb_substr($baseSlug, 0, max(1, self::SLUG_MAX_LENGTH - mb_strlen($suffix)));

        return $base . $suffix;
    }

    private function slugWithHashSuffix(string $baseSlug, string $seed): string
    {
        return $this->slugWithSuffix($baseSlug, substr(sha1($seed), 0, 8));
    }

    /**
     * 独立审核第二轮 P2-2：标签名没有「手填 slug」这个入口（不同于分类切片
     * `type.en` 那种用户可以自己填一个合法值的场景），9 种语言的名称都必须
     * 能落到一个非空 slug——`Pinyin::slug()` 转写不出拉丁字符的极端输入
     * （纯表情符号等）兜底成 `t-<name 的 sha1 前 10 位>`，不再像第一轮 P3-4
     * 那样对空 slug 直接 422（那条规则改为只适用于分类切片的手填 en 场景，
     * 计划文档已同步更正）。
     */
    private function slugFor(string $name): string
    {
        $slug = Pinyin::slug($name, self::SLUG_MAX_LENGTH);

        if ($slug === '') {
            $slug = 't-' . substr(sha1($name), 0, 10);
        }

        return $slug;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('tag')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * 独立审核第一轮 P3-3：长度上限按「规范化之后」的长度判断——校验层
     * （`TagWriteValidate`）只做一个宽松的原始长度上限，真正的业务上限
     * （`NAME_MAX_LENGTH`）在这里对规范化后的字符串生效，避免"原始输入里塞一堆会被合并/
     * 去掉的空白，绕过校验层的上限"或者反过来"规范化后明明不超但因为
     * 带了很多空白被校验层提前拒绝"这两种错位。
     *
     * 第四轮独立审核 P3-2：标签名之前完全没有格式/控制字符校验——能塞
     * `U+202E` 这类双向覆盖字符伪装标签展示文本。跟 `ConfigService`/
     * `OptionsService` 共用同一处规则 `FormatCharGuard`（含第四轮 P3-1
     * 放行的 U+200C/U+200D/U+00AD，波斯语等书写系统与 emoji ZWJ 序列
     * 需要它们，标签名同样不应该因此被误拒）。这里收到的 `$name` 已经过
     * `normalizeName()`（调用方先做的规范化），PCRE 在 Unicode 模式下
     * `\s` 本来就认 `U+2028`/`U+2029`（`White_Space` 属性为真），这两个
     * 码位在到达这里之前已经被折叠成普通空格，折叠之后就是无害的空格，
     * `FormatCharGuard` 自然也测不到、不需要针对它们额外处理。
     */
    private function assertNameValid(string $name): void
    {
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (FormatCharGuard::hasDisallowedChar($name)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function assertNameAvailable(string $name, ?int $selfId): void
    {
        $query = Db::name('tag')->where('name', $name);
        if ($selfId !== null) {
            $query->where('id', '<>', $selfId);
        }

        if ($query->find() !== null) {
            throw new ApiException(ErrorCode::TagNameDuplicate);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'name'      => (string) $row['name'],
            'slug'      => (string) $row['slug'],
            'use_count' => (int) $row['use_count'],
        ];
    }
}
