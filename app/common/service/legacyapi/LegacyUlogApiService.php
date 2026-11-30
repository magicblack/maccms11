<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\playfail\PlayFailReportService;
use app\common\service\UserRecordService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `api.php/ulog/<action>`（`application/api/controller/Ulog.php`，）：续播进度与线路失败上报，v10 默认模板的
 * 「继续观看」轨道（`index-continue-watch.js`）与播放器自动换线（`vod-play-failover.js`）直接调用。
 *
 * 进度存在 v11 `user_record`（`mid=1`、`type=4`，与原生 `/api/user/records` 同一张表同一类行，v10 `mac_ulog` 迁移过来的
 * 播放历史也在这里），读写全部经 {@see UserRecordService} 的四个 v10 进度方法；`point` → `position`，`ulog_time` → `created_at`。
 * 线路失败经 {@see PlayFailReportService::reportLegacy()}，与原生上报共用限流与线路校验。会员只认 v10 凭证。
 *
 * 信封与文案照 v10 字面量：游客 `{"code":1401,"msg":"未登录，请先登录"}`，参数错 `{"code":1001,"msg":"参数错误"}`。
 */
final class LegacyUlogApiService extends AbstractLegacyThemeAjaxService
{
    private const MSG_LOGIN = 'api/please_login_first';
    private const MSG_PARAM = 'param_err';
    private const MSG_SAVED = 'save_ok';

    public function __construct(
        LegacyApiSupport $support,
        private readonly UserRecordService $userRecordService,
        private readonly PlayFailReportService $playFailReportService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'           => self::emptyIndex(),
            'progress'        => $this->progress($request),
            'get_progress'    => $this->getProgress($request),
            'merge'           => $this->merge($request),
            'continue_list'   => $this->continueList($request),
            'delete_progress' => $this->deleteProgress($request),
            'report_fail'     => $this->reportFail($request),
            default           => null,
        };
    }

    /**
     * v10 `Ulog::progress()`（`Ulog.php:33-82`）：非 POST → 游客 → `vod_id` 依次判；`point` 钳到 `[0, duration]`（duration 为 0 时不钳上界）。
     */
    private function progress(Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t(self::MSG_LOGIN));
        }

        $item = self::progressItem((array) $request->post());
        if ($item === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $this->userRecordService->saveLegacyVodProgress($user, $item['vod_id'], $item['sid'], $item['nid'], $item['point'], $item['duration'], false);

        return LegacyApiEnvelope::ok($item, LegacyLang::t(self::MSG_SAVED));
    }

    /**
     * v10 `Ulog::get_progress()`（`Ulog.php:90-144`）：没有记录时 `info` 为 `null`（键仍在）。
     */
    private function getProgress(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t(self::MSG_LOGIN));
        }
        $params = self::params($request);
        $vodId  = self::intParam($params, 'vod_id', 0);
        if ($vodId < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $nid = isset($params['nid']) && $params['nid'] !== '' ? self::intParam($params, 'nid', 0) : null;

        $row = $this->userRecordService->legacyVodProgress($user, $vodId, $nid);
        if ($row === null) {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('obtain_ok'), 'info' => null]);
        }

        return LegacyApiEnvelope::ok([
            'vod_id'   => $vodId,
            'sid'      => $row['sid'],
            'nid'      => $row['nid'],
            'point'    => $row['position'],
            'duration' => $row['duration'],
            'time'     => (int) strtotime($row['created_at']),
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `Ulog::merge()`（`Ulog.php:153-215`）：`list` 可以是 JSON 串或数组，只处理前 50 条；每条仅在本地进度更靠后时覆盖，
     * `vod_id` 不合法或不是数组的项跳过。`total` 是截断后的条数，`success` 是写入成功（含「不比库里新、跳过」）的条数。
     */
    private function merge(Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t(self::MSG_LOGIN));
        }

        $list = $request->post('list', '');
        if (is_string($list)) {
            $list = json_decode($list, true);
        }
        if (!is_array($list) || $list === []) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $list = array_slice($list, 0, 50);

        $success = 0;
        foreach ($list as $raw) {
            $item = is_array($raw) ? self::progressItem($raw) : null;
            if ($item === null) {
                continue;
            }
            $this->userRecordService->saveLegacyVodProgress($user, $item['vod_id'], $item['sid'], $item['nid'], $item['point'], $item['duration'], true);
            $success++;
        }

        return LegacyApiEnvelope::ok(['total' => count($list), 'success' => $success], LegacyLang::t(self::MSG_SAVED));
    }

    /**
     * v10 `Ulog::continue_list()` + `model/Ulog.php::continueWatchData()`（`:162-291`）：`page` 小于 1 按 1，`limit` 小于 1 按 12、
     * 大于 30 按 30；信封是 v10 `listData` 方言 `{code,msg,page,pagecount,limit,total,list}`。每行补影片名、封面、备注、分类
     * （`type` 为 `{type_id,type_name,link}`，分类不存在时为空数组）、集名（`sid`、`nid` 都大于 0 时从播放地址取）、续播链接
     * （`sid`、`nid` 都大于 0 时是播放页，否则详情页）、详情链接；影片已删除或进了回收站的行不输出（`total` 照 v10 不扣除）。
     */
    private function continueList(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t(self::MSG_LOGIN));
        }
        $params = self::params($request);
        $page   = max(1, self::intParam($params, 'page', 1));
        $limit  = self::intParam($params, 'limit', 12);
        $limit  = $limit < 1 ? 12 : min(30, $limit);

        $data = $this->userRecordService->legacyContinueList($user, $page, $limit, self::intParam($params, 'hide_finished', 0) === 1);

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($data['total'] / $limit),
            'limit'     => $limit,
            'total'     => $data['total'],
            'list'      => $this->continueRows($data['rows']),
        ]);
    }

    /**
     * @param array<int, array{id: int, rid: int, sid: int, nid: int, position: int, duration: int, created_at: string}> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function continueRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $vodIds = array_values(array_unique(array_column($rows, 'rid')));
        /** @var array<int, array<string, mixed>> $vods */
        $vods = array_column(Db::name('vod')->whereIn('id', $vodIds)->whereNull('recycled_at')->field('id,type_id,name,en,pic,remarks')->select()->toArray(), null, 'id');

        $episodeNames = [];
        foreach (Db::name('vod_play_url')->whereIn('vod_id', $vodIds)->whereIn('nid', array_values(array_unique(array_column($rows, 'nid'))))->field('vod_id,sid,nid,name')->select()->toArray() as $u) {
            $episodeNames[$u['vod_id'] . ':' . $u['sid'] . ':' . $u['nid']] = trim((string) $u['name']);
        }
        $types = $this->support->rawTypes();

        $list = [];
        foreach ($rows as $r) {
            $vod = $vods[$r['rid']] ?? null;
            if ($vod === null) {
                continue;
            }
            $vodId    = (int) $vod['id'];
            $typeId   = (int) $vod['type_id'];
            $en       = (string) $vod['en'];
            $percent  = $r['duration'] > 0 ? min(100, intdiv($r['position'] * 100, $r['duration'])) : 0;
            $type     = isset($types[$typeId]) ? ['type_id' => $typeId, 'type_name' => (string) $types[$typeId]['type_name'], 'link' => $this->support->typeLink($types[$typeId])] : [];
            $detail   = $this->support->contentLink('vod', $vodId, $en, $typeId);
            $hasPoint = $r['sid'] > 0 && $r['nid'] > 0;

            $list[] = [
                'ulog_id'      => $r['id'],
                'vod_id'       => $vodId,
                'vod_name'     => (string) $vod['name'],
                'vod_pic'      => LegacyApiSupport::imageUrl($vod['pic']),
                'vod_remarks'  => (string) $vod['remarks'],
                'type'         => $type,
                'sid'          => $r['sid'],
                'nid'          => $r['nid'],
                'point'        => $r['position'],
                'duration'     => $r['duration'],
                'percent'      => $percent,
                'finished'     => $r['duration'] > 0 && $percent >= 95 ? 1 : 0,
                'episode_name' => $hasPoint ? ($episodeNames[$vodId . ':' . $r['sid'] . ':' . $r['nid']] ?? '') : '',
                'link_play'    => $hasPoint ? $this->support->episodeLink('play', $vodId, $en, $typeId, $r['sid'], $r['nid']) : $detail,
                'link_detail'  => $detail,
                'time'         => (int) strtotime($r['created_at']),
            ];
        }

        return $list;
    }

    /**
     * v10 `Ulog::delete_progress()`（`Ulog.php:264-301`）：只删当前会员自己的记录。
     */
    private function deleteProgress(Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t(self::MSG_LOGIN));
        }
        $post  = (array) $request->post();
        $vodId = self::intParam($post, 'vod_id', 0);
        if ($vodId < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $nid = isset($post['nid']) && $post['nid'] !== '' ? self::intParam($post, 'nid', 0) : null;

        return LegacyApiEnvelope::ok(['deleted' => $this->userRecordService->deleteLegacyVodProgress($user, $vodId, $nid)], LegacyLang::t('del_ok'));
    }

    /**
     * v10 `Ulog::report_fail()`（`Ulog.php:312-348`）：无需登录。v10 用 Cookie 在 30 秒内节流同一线路同一集，这里换成
     * 服务端限流（偏离第 7 条，类别 2），命中时照 v10 回 `info.throttled=1`；线路不存在 `1001`。
     */
    private function reportFail(Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }
        $post  = (array) $request->post();
        $vodId = self::intParam($post, 'vod_id', 0);
        if ($vodId < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM));
        }

        try {
            $this->playFailReportService->reportLegacy(
                ClientIp::resolve($request),
                $vodId,
                self::intParam($post, 'sid', 0),
                self::intParam($post, 'nid', 0),
                self::intParam($post, 'switched', 0) !== 0,
                is_string($post['reason'] ?? null) ? $post['reason'] : null,
            );
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests  => LegacyApiEnvelope::ok(['throttled' => 1], LegacyLang::t(self::MSG_SAVED)),
                ErrorCode::ValidationFailed => LegacyApiEnvelope::fail(1001, LegacyLang::t(self::MSG_PARAM)),
                default                     => throw $e,
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t(self::MSG_SAVED));
    }

    /**
     * 一条 v10 进度（`progress` 的请求体或 `merge` 的一项）：`vod_id` 小于 1 返回 `null`；`point`/`duration` 负数归 0，
     * `duration` 大于 0 时 `point` 不超过它。
     *
     * @param array<int|string, mixed> $src
     *
     * @return array{vod_id: int, sid: int, nid: int, point: int, duration: int}|null
     */
    private static function progressItem(array $src): ?array
    {
        $int   = static fn (string $k): int => is_scalar($src[$k] ?? null) ? (int) $src[$k] : 0;
        $vodId = $int('vod_id');
        if ($vodId < 1) {
            return null;
        }
        $point    = max(0, $int('point'));
        $duration = max(0, $int('duration'));
        if ($duration > 0 && $point > $duration) {
            $point = $duration;
        }

        return ['vod_id' => $vodId, 'sid' => max(0, $int('sid')), 'nid' => max(0, $int('nid')), 'point' => $point, 'duration' => $duration];
    }

}
