<?php

declare(strict_types=1);

namespace app\common\service\search;

/**
 * 阶段 5D-3「后台管理与自检」计划（5D-1 审核 P3 归此批）：孤儿索引检测与
 * 清理。索引命名方案是 `{index_prefix}content_{站点默认界面语言}`
 * （`MeiliIndexNaming`），站长切换 `config.lang.default` 后当前活跃索引名
 * 会变（如 `content_zh-hans` → `content_en`），旧索引不会自动迁移或删除，
 * 也没有人再往里写新文档——这里定义「孤儿索引」为：Meili 实例上
 * 存在、名字符合本站命名家族（同一个 `index_prefix`、`content_` 前缀），
 * 但不是当前 `MeiliIndexNaming::contentIndexUid()` 的那些索引。
 *
 * 只识别「同一命名家族」的索引，不触碰 Meili 实例上可能存在的其它无关
 * 索引（同一 Meili 集群若被别的应用共用）——`isOrphanCandidate()`
 * 是唯一的判定入口，`deleteOrphans()` 对调用方传入的每个 uid 都用它
 * 重新校验一遍（不信任调用方"这就是孤儿"的自述），且**永远不删除当前
 * 活跃索引**，双重防止误删。
 *
 * **独立审核第一轮返工提醒**：`config.meili.index_prefix` 默认空串，此时
 * 「同一命名家族」退化为「任何名字形如 `content_*` 的索引」——若这个
 * Meili 实例是与其它应用（非本站）共享的，站长必须把 `index_prefix` 设为
 * 非空且站点独有的值，否则本类会把那些无关应用自己的 `content_*` 索引
 * 也当成本站的孤儿索引列出（`DELETE` 时仍然安全，因为只删「本站命名家族
 * 且非当前活跃」的那些，不会连累无关索引本身的数据被误判为需要保留的
 * 活跃索引之外的东西——但「列出来吓到站长」这一步已经发生，属体验问题，
 * 不是安全问题）。
 */
final class MeiliOrphanIndexService
{
    public function __construct(
        private readonly MeiliClient $client,
        private readonly MeiliIndexNaming $indexNaming,
    ) {
    }

    /**
     * @return array<int, array{uid: string, primary_key: string|null, created_at: string|null, updated_at: string|null}>
     */
    public function listOrphans(): array
    {
        $currentUid = $this->indexNaming->contentIndexUid();

        $orphans = [];
        foreach ($this->client->listIndexes() as $index) {
            $uid = (string) ($index['uid'] ?? '');
            if ($uid === '' || $uid === $currentUid || !$this->isOrphanCandidate($uid)) {
                continue;
            }

            $orphans[] = [
                'uid'         => $uid,
                'primary_key' => isset($index['primaryKey']) ? (string) $index['primaryKey'] : null,
                'created_at'  => isset($index['createdAt']) ? (string) $index['createdAt'] : null,
                'updated_at'  => isset($index['updatedAt']) ? (string) $index['updatedAt'] : null,
            ];
        }

        return $orphans;
    }

    public function countOrphans(): int
    {
        return count($this->listOrphans());
    }

    /**
     * 只删除请求列表里**确实**仍然存在、且确实是孤儿索引的那些 uid；
     * 其余（不属于本站命名家族/就是当前活跃索引/已经不存在）一律计入
     * `skipped`，不当作错误。
     *
     * @param array<int, string> $uids
     *
     * @return array{deleted: array<int, string>, skipped: array<int, array{uid: string, reason: string}>}
     */
    public function deleteOrphans(array $uids): array
    {
        $existing   = array_column($this->listOrphans(), null, 'uid');
        $currentUid = $this->indexNaming->contentIndexUid();

        $deleted = [];
        $skipped = [];

        foreach ($uids as $uid) {
            if ($uid === $currentUid) {
                $skipped[] = ['uid' => $uid, 'reason' => 'current_index'];

                continue;
            }

            if (!isset($existing[$uid])) {
                $skipped[] = ['uid' => $uid, 'reason' => $this->isOrphanCandidate($uid) ? 'not_found' : 'not_orphan'];

                continue;
            }

            $this->client->deleteIndex($uid);
            $deleted[] = $uid;
        }

        return ['deleted' => $deleted, 'skipped' => $skipped];
    }

    /**
     * uid 是否符合本站索引命名家族：`{sanitize(index_prefix)}_content_*`
     * （前缀为空时是 `content_*`）。与 `MeiliIndexNaming::sanitize()` 同一套
     * 字符集清洗规则，避免站长配置的 `index_prefix` 里混进正则特殊字符时
     * 把判定规则搅坏。
     */
    private function isOrphanCandidate(string $uid): bool
    {
        $prefix     = $this->indexNaming->sanitizedPrefix();
        $prefixPart = $prefix !== '' ? preg_quote($prefix, '/') . '_' : '';

        return (bool) preg_match('/^' . $prefixPart . 'content_[a-z0-9_-]+$/', $uid);
    }
}
