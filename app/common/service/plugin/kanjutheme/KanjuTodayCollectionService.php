<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\Request;
use think\facade\Db;

/** `/collections/today` 偏好加权 + 热门兜底。 */
final class KanjuTodayCollectionService
{
    public function __construct(
        private readonly KanjuPreferencesService $preferences,
        private readonly VodPublicService $vods,
        private readonly ConfigService $config,
        private readonly UserAuthService $userAuth,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function items(Request $request, int $userId, int $limit = 24): array
    {
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        $pref     = $this->preferences->get($userId);
        $typeIds  = $this->typeIdsFromLabels($pref['labels'] ?? []);
        $items    = [];
        if ($typeIds !== []) {
            foreach ($typeIds as $tid) {
                // ：偏好里的分类当前会员没有列表权限时跳过，不让整个合集 403。
                if (!$this->vods->canListType($tid, $identity)) {
                    continue;
                }
                $result = $this->vods->list(['type_id' => $tid, 'per_page' => 6, 'page' => 1, 'order' => 'hits'], $lang, $identity);
                foreach ($result['items'] as $row) {
                    $items[] = $row;
                }
            }
        }
        if (count($items) < $limit) {
            $hot = $this->vods->list(['per_page' => $limit, 'page' => 1, 'order' => 'hits'], $lang, $identity);
            foreach ($hot['items'] as $row) {
                $items[] = $row;
            }
        }
        $seen = [];
        $out  = [];
        foreach ($items as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[]     = $row;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param list<array{id: int|string, label: string}> $labels
     *
     * @return list<int>
     */
    private function typeIdsFromLabels(array $labels): array
    {
        $names = [];
        foreach ($labels as $lab) {
            $n = trim($lab['label']);
            if ($n !== '') {
                $names[] = $n;
            }
        }
        if ($names === []) {
            return [];
        }
        $rows = Db::name('type')->where('mid', 1)->whereIn('name', $names)->column('id');

        return array_values(array_map(static fn ($id): int => (int) $id, $rows));
    }
}
