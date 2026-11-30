<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 独立审核第二轮 P2-2 的后续（协调者纠正）：`tag.slug` 加唯一索引
 * `uk_slug`——原实现误把这个索引加进了已合并、且 <部署服务器> 已经跑过的
 * `20260910000003_create_taxonomy_tables.php`（已执行过的 migration 不会
 * 重跑，服务器上不会真的有这个索引），改成新迁移，不碰旧文件。
 *
 * `up()` 分两步、都做成幂等：
 * 1. 先处理存量数据——`tag` 表在这个索引落地之前可能已经积累了空 slug
 *    （早期未部署本轮 slug 兜底逻辑时写入的行）或者重复 slug（不同名称
 *    偶然转写出同一个 slug，加索引之前没有唯一约束挡住），直接加唯一索引
 *    会在这些行上失败（`1062 Duplicate entry`）。`deduplicateSlugs()` 按
 *    `id` 升序遍历：空 slug 用跟 `TagService::slugFor()` 同一套兜底规则
 *    生成（`t-` + `sha1(name#id)` 前 10 位，带上 id 避免同名不同行撞成
 *    同一个哈希）；同一个 slug 第二次出现时追加 `-2`、`-3`……（超过 60
 *    列宽时先截断 base 再拼后缀），第一次出现的行保留原样——不改变已经
 *    唯一的 slug，只动真正冲突的那些行。
 *
 *    第三轮独立审核 P3-5：挑后缀时不能只避开"本次遍历目前为止已经赋值过"
 *    的 `$seen` 集合，还必须避开"表里所有行原本的 slug"（`$reserved`，遍历
 *    开始前一次性收集，不随遍历推进）——否则会出现「A/B 两行原本都是
 *    `hao`、C 行原本是本来就唯一的 `hao-2`」时，按 id 顺序处理到 B 时只看
 *    到 `$seen={hao}`（C 还没遍历到），选中 `hao-2` 当新值，等真正遍历到 C
 *    才发现 `hao-2` 被 B "抢先"占用，于是把 C 本来唯一、根本不冲突的
 *    `hao-2` 也顶成 `hao-2-2`——把一个不需要改的唯一 slug 意外改掉了。挑
 *    候选后缀时用 `$seen ∪ $reserved` 判断是否已被占用，`$reserved` 保证
 *    "会不会跟某一行原本的值撞上"这件事从一开始就是全表视角，不受遍历顺序
 *    影响；判断"这一行自己需不需要改"仍然只看 `$seen`（`$reserved` 天然
 *    包含每一行自己的原始值，不能拿来判断自身是否冲突，否则所有行都会被
 *    误判成冲突）。
 * 2. 加索引前先 `hasIndexByName()` 判断，已存在（比如重复执行这个
 *    migration、或者手工分两次跑）就跳过，不重复 `addIndex()` 报错。
 *
 * `down()` 同样先判断索引是否存在再删，允许重复执行 `migrate:rollback`
 * 不报错（虽然正常使用下 phinx 的版本台账不会让同一个 migration 的
 * `down()` 被连续调用两次，这里仍按协调者要求做成防御性幂等）。
 */
final class AddTagUkSlug extends Migrator
{
    private const UK_SLUG         = 'uk_slug';
    private const MAX_SLUG_LENGTH = 60;

    public function up(): void
    {
        if ($this->table('tag')->hasIndexByName(self::UK_SLUG)) {
            return;
        }

        $this->deduplicateSlugs();

        $this->table('tag')
            ->addIndex(['slug'], ['name' => self::UK_SLUG, 'unique' => true])
            ->update();
    }

    public function down(): void
    {
        if (!$this->table('tag')->hasIndexByName(self::UK_SLUG)) {
            return;
        }

        $this->table('tag')->removeIndexByName(self::UK_SLUG)->update();
    }

    /**
     * @return void
     */
    private function deduplicateSlugs(): void
    {
        /** @var array<int, array{id: int|string, name: string, slug: string}> $rows */
        $rows = $this->fetchAll('SELECT `id`, `name`, `slug` FROM `tag` ORDER BY `id` ASC');

        // 第三轮独立审核 P3-5：全表视角的"原始 slug 已被占用"集合，遍历开始前
        // 一次性收集，不随遍历推进——只用来判断"挑一个新候选值时能不能选它"，
        // 不用来判断"这一行自己是不是冲突"（那仍然只看 `$seen`）。
        $reserved = [];
        foreach ($rows as $row) {
            $originalSlug = (string) $row['slug'];
            if ($originalSlug !== '') {
                $reserved[$originalSlug] = true;
            }
        }

        $seen = [];

        foreach ($rows as $row) {
            $id           = (int) $row['id'];
            $originalSlug = (string) $row['slug'];
            $slug         = $originalSlug;

            if ($slug === '') {
                $slug = $this->fallbackSlug((string) $row['name'], $id);
            }

            if (isset($seen[$slug])) {
                $slug = $this->slugWithSuffix($slug, $seen + $reserved);
            }

            $seen[$slug] = true;

            if ($slug !== $originalSlug) {
                $this->execute('UPDATE `tag` SET `slug` = ? WHERE `id` = ?', [$slug, $id]);
            }
        }
    }

    private function fallbackSlug(string $name, int $id): string
    {
        return 't-' . substr(sha1($name . '#' . $id), 0, 10);
    }

    /**
     * 从 `-2` 开始找一个 `$occupied` 里还没出现过的后缀；超过 60 列宽时先
     * 截断 `$base` 再拼后缀，保证结果始终在列宽内。理论上不会用完（`tag`
     * 表在这条迁移执行时的数据量远小于要遍历的后缀上限），仍设一个上限
     * 退化成哈希兜底，避免死循环。
     *
     * @param array<string, bool> $occupied 调用方传入「本次遍历已经确定占用」
     *                                       与「全表原始 slug」的并集（P3-5），
     *                                       保证候选值既不撞已改过的行，也不
     *                                       撞还没遍历到、但本来就唯一的行。
     */
    private function slugWithSuffix(string $base, array $occupied): string
    {
        for ($suffix = 2; $suffix <= 1000; $suffix++) {
            $suffixText = '-' . $suffix;
            $maxBaseLen = self::MAX_SLUG_LENGTH - strlen($suffixText);
            $truncated  = $maxBaseLen > 0 ? mb_substr($base, 0, $maxBaseLen) : '';
            $candidate  = $truncated . $suffixText;

            if (!isset($occupied[$candidate])) {
                return $candidate;
            }
        }

        // 兜底：正常情况下不会走到这里。
        return 't-' . substr(sha1($base . '#' . uniqid('', true)), 0, 10);
    }
}
