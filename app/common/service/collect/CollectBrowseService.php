<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 浏览资源站远端条目：按 `pg`/`t`/`wd` 拉远端一页，
 * 给远端分类与条目标出本站绑定，并附上与资源站同 `mid` 的本站分类（就地绑定下拉只列本模块分类，同 v10
 * `index/select?tab=<mid>`）。采集本身仍走 `CollectRunService`。
 *
 * 出站失败（拦截、网络、超限、解析）原样抛出，由控制器统一映射成 `collect_source_unreachable`。
 */
final class CollectBrowseService
{
    use ConcernsStrictIntegers;

    /** 同 `CollectRunOverrides` 的 `wd` 上限。 */
    private const MAX_WD_LENGTH = 100;

    public function __construct(
        private readonly CollectService $collectService,
        private readonly CollectSourceClient $sourceClient,
    ) {
    }

    /**
     * @param array<string, mixed> $query `pg`、`t`、`wd`
     *
     * @return array{pagination: array{page: int, pagecount: int, total: int}, categories: list<array{id: string, name: string, type_id: ?int}>,
     *     items: list<array<string, mixed>>, local_types: list<array{id: int, name: string, pid: int}>}
     */
    public function remoteItems(int $collectId, array $query): array
    {
        $collect = $this->collectService->findRaw($collectId);

        $page = 1;
        if (($query['pg'] ?? '') !== '') {
            if (!$this->strictPosInt($query['pg'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $page = (int) $query['pg'];
        }
        $params = [];
        if (($query['t'] ?? '') !== '') {
            if (!$this->strictPosInt($query['t'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $params['t'] = (int) $query['t'];
        }
        if (($query['wd'] ?? '') !== '') {
            $wd = $query['wd'];
            if (!is_string($wd) || mb_strlen($wd) > self::MAX_WD_LENGTH || preg_match('/\p{Cc}/u', $wd) === 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (trim($wd) !== '') {
                $params['wd'] = trim($wd);
            }
        }

        $remote  = $this->sourceClient->fetchBrowsePage($collect, $params, $page);
        $binding = (array) json_decode((string) $collect['binding'], true);
        $bound   = static fn (string $remoteTypeId): ?int => isset($binding[$remoteTypeId]) ? (int) $binding[$remoteTypeId] : null;

        return [
            'pagination'  => ['page' => $remote['page'], 'pagecount' => $remote['pagecount'], 'total' => $remote['total']],
            'categories'  => array_map(static fn (array $c): array => $c + ['type_id' => $bound($c['id'])], $remote['categories']),
            'items'       => array_map(static fn (array $i): array => $i + ['bound_type_id' => $bound($i['remote_type_id'])], $remote['items']),
            'local_types' => array_values(array_map(
                static fn (array $t): array => ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'pid' => (int) $t['pid']],
                Db::name('type')->where('mid', (int) $collect['mid'])->order(['sort' => 'asc', 'id' => 'asc'])->field('id, name, pid')->select()->toArray()
            )),
        ];
    }
}
