<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/** 内容偏好标签（§2.11）。 */
final class KanjuPreferencesService
{
    private const TABLE = 'plugin_kanjutheme_preference_label';

    /** 每人最多几个偏好标签；同名标签不重复插入。 */
    public const LABEL_MAX = 30;

    /**
     * @return array<string, mixed>
     */
    public function get(int $userId): array
    {
        $labels   = $this->listLabels($userId);
        $inferred = $this->inferFromHistory($userId);
        if ($labels === [] && $inferred !== []) {
            $labels = $inferred;
        }

        return [
            'labels'       => $labels,
            'confidence'   => $labels !== [] ? 'known' : 'unknown',
            'summary_text' => $labels !== [] ? '已了解偏好' : '暂无足够观看数据',
            'has_data'     => $labels !== [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addLabel(int $userId, string $label): array
    {
        $label = trim($label);
        if ($userId <= 0 || $label === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($label) > 64) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $existing = Db::name(self::TABLE)->where('user_id', $userId)->where('label', $label)->value('id');
        if ($existing !== null) {
            return ['id' => (int) $existing, 'label' => $label];
        }
        if ((int) Db::name(self::TABLE)->where('user_id', $userId)->count() >= self::LABEL_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $id = (int) Db::name(self::TABLE)->insertGetId([
            'user_id'    => $userId,
            'label'      => $label,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'label' => $label];
    }

    public function deleteLabel(int $userId, int $id): void
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        if ((int) $row['user_id'] !== $userId) {
            throw new ApiException(ErrorCode::Forbidden);
        }
        Db::name(self::TABLE)->where('id', $id)->delete();
    }

    /**
     * @return list<array{id: int|string, label: string}>
     */
    private function listLabels(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $rows = Db::name(self::TABLE)->where('user_id', $userId)->order('id', 'asc')->select()->toArray();
        $out  = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int) $row['id'], 'label' => (string) $row['label']];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function inferFromHistory(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        $rows  = $query
            ->alias('r')
            ->join('vod v', 'v.id = r.rid')
            ->join('type t', 't.id = v.type_id')
            ->where('r.user_id', $userId)
            ->where('r.mid', 1)
            ->whereIn('r.type', [2, 3, 4])
            ->field('t.name AS type_name, COUNT(*) AS cnt')
            ->group('t.name')
            ->order('cnt', 'desc')
            ->limit(8)
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $i => $row) {
            $name = trim((string) ($row['type_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $out[] = ['id' => 'inferred-' . $i, 'label' => $name];
        }

        return $out;
    }
}
