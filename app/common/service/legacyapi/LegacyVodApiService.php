<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\TypeVisibilityService;
use app\common\service\VodPublicService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\db\Query;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Vod.php`（挂 `PublicApi` trait，18 个公开
 * 方法：`index` 空壳 + 17 个数据动作）兼容层（阶段 19L「v10 旧入口兼容」计划
 * 批次五，设计文档第 4.3/16 节）。全部动作游客可访问（v10 没有任何
 * `checkLogin()`）；登录态影响 `get_detail`/`get_banner` 的收藏标记，以及
 * `get_detail`/`get_play_info`/`get_down_info` 是否给出真实播放/下载地址。
 *
 * **过滤条件逐动作照抄 v10，不统一成 v11 的"可见性"口径**（第 16 节列表）：
 * - `get_list`/`get_banner`/`get_hot`/`get_latest_by_type`/`get_rank`：
 *   只有 `vod_status=1`——v10 走 `getListByCond()`/`Db::table()`，**不经过
 *   回收站过滤**，已进回收站但 `status=1` 的影片照样出现在结果里。
 * - `get_detail`：v10 `Db::table('mac_vod')->find()` 既不看 `status` 也不看
 *   回收站；**作者裁定（验收返工 A1）**：过滤回收站（查不到 1001 数据不存在），
 *   未审核照 v10 可见；`vod_pwd`/`vod_pwd_play`/`vod_pwd_down` 改为 0/1。
 * - **作者裁定（验收返工 A2）**：`get_play_info`/`get_down_info`（以及
 *   `get_detail` 的 `vod_play_list`/`vod_down_list`）先过 v11 播放/下载解锁
 *   判定（`VodPublicService::mediaLockState()`），锁定时地址置空串、结构不变。
 * - `get_year`/`get_class`/`get_area`：同样不看 `status`/回收站。
 * - `get_play_info`/`get_down_info`：`infoData()` + `vod_status=1`（回收站
 *   与未审核都查不到 → `{"code":1002,"msg":"获取失败"}`）。
 * - `update_hits`/`digg`/`update_score`/`verify_pwd`：见
 *   `LegacyContentInteraction`。
 */
final class LegacyVodApiService extends AbstractLegacyApiService
{
    private const MAX = '9223372036854775807';

    /** v10 `application/api/validate/Vod.php` 的 `$rule`（定义顺序）。 */
    private const RULES = [
        'vod_id'     => 'require|number|between:0,' . self::MAX,
        'id'         => 'number|between:0,' . self::MAX,
        'offset'     => 'number|between:0,' . self::MAX,
        'limit'      => 'number|between:1,500',
        'orderby'    => 'in:hits,up,pubdate,hits_week,hits_month,hits_day,score',
        'type_id'    => 'number|between:0,' . self::MAX,
        'vod_letter' => 'max:10',
        'vod_name'   => 'max:50',
        'vod_tag'    => 'max:20',
        'vod_blurb'  => 'max:20',
        'vod_class'  => 'max:10',
        'vod_area'   => 'max:20',
        'vod_year'   => 'max:10',
        'vod_lang'   => 'max:20',
        'vod_level'  => 'max:50',
        'vod_state'  => 'max:20',
        'vod_isend'  => 'number|in:0,1',
        'vod_actor'  => 'max:128',
        'type_id_1'  => 'require|number|between:0,' . self::MAX,
    ];

    private const SCENE_LIST = [
        'id', 'offset', 'limit', 'orderby', 'type_id', 'vod_letter', 'vod_name', 'vod_tag', 'vod_blurb', 'vod_class',
        'vod_area', 'vod_year', 'vod_lang', 'vod_level', 'vod_state', 'vod_isend', 'vod_actor',
    ];

    private const LIST_FIELDS = [
        'vod_id', 'vod_en', 'vod_name', 'vod_sub', 'vod_pic', 'vod_actor', 'vod_hits', 'vod_hits_day', 'vod_hits_week', 'vod_hits_month',
        'vod_time', 'vod_remarks', 'vod_duration', 'vod_score', 'vod_area', 'vod_year', 'vod_class', 'vod_lang', 'vod_version',
        'vod_state', 'vod_blurb', 'vod_points_play', 'vod_isend', 'type_id', 'type_id_1',
    ];

    private const BANNER_FIELDS = [
        'vod_id', 'vod_name', 'vod_sub', 'vod_pic', 'vod_pic_slide', 'vod_actor', 'vod_director', 'vod_score', 'vod_content', 'vod_blurb',
        'vod_remarks', 'vod_duration', 'vod_year', 'vod_area', 'vod_class', 'vod_lang', 'vod_version', 'vod_state', 'vod_points_play',
        'type_id', 'type_id_1',
    ];

    private const HOT_FIELDS = [
        'vod_id', 'vod_name', 'vod_sub', 'vod_pic', 'vod_actor', 'vod_director', 'vod_score', 'vod_remarks', 'vod_duration', 'vod_year',
        'vod_area', 'vod_class', 'vod_lang', 'vod_version', 'vod_state', 'vod_blurb', 'vod_time', 'vod_hits_month', 'type_id', 'type_id_1',
    ];

    private const LATEST_FIELDS = [
        'vod_id', 'vod_name', 'vod_sub', 'vod_pic', 'vod_actor', 'vod_score', 'vod_remarks', 'vod_duration', 'vod_year', 'vod_area',
        'vod_class', 'vod_lang', 'vod_version', 'vod_state', 'vod_blurb', 'vod_time', 'vod_isend', 'vod_points_play', 'type_id', 'type_id_1',
    ];

    private const RANK_FIELDS = [
        'vod_id', 'vod_name', 'vod_pic', 'vod_score', 'vod_remarks', 'vod_duration', 'vod_hits', 'vod_hits_day', 'vod_hits_week',
        'vod_hits_month', 'vod_year', 'vod_area', 'vod_class', 'vod_lang', 'vod_version', 'vod_state', 'vod_isend', 'vod_points_play',
        'type_id', 'type_id_1',
    ];

    /** v10 `get_hot`/`get_rank` 的 `by` 白名单。 */
    private const ALLOW_BY = ['hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'time'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly LegacyContentInteraction $interaction,
        private readonly LegacyPlayList $playList,
        private readonly LegacySuggest $suggest,
        private readonly VodPublicService $vodPublic,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'              => self::emptyIndex(),
            'get_list'           => $this->getList($request),
            'get_detail'         => $this->getDetail($request),
            'get_year'           => $this->getDistinct($request, 'year'),
            'get_class'          => $this->getDistinct($request, 'class'),
            'get_area'           => $this->getDistinct($request, 'area'),
            'get_banner'         => $this->getBanner($request),
            'get_hot'            => $this->getHot($request),
            'get_latest_by_type' => $this->getLatestByType($request),
            'get_rank'           => $this->getRank($request),
            'update_hits'        => $this->interaction->updateHits('vod', self::params($request)),
            'digg'               => $this->interaction->digg('vod', self::params($request), $request),
            'update_score'       => $this->interaction->updateScore('vod', self::params($request), $request),
            'suggest'            => $this->suggest->handle('vod', $request),
            'verify_pwd'         => $this->interaction->verifyPwd(self::params($request), $request),
            'get_play_info'      => $this->getEpisodeInfo($request, 'play'),
            'get_down_info'      => $this->getEpisodeInfo($request, 'down'),
            default              => null,
        };
    }

    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1));
        if (isset($params['type_id'])) {
            $tid = self::intParam($params, 'type_id', 0);
            if ($tid > 0) {
                $query->where(static fn (Query $q) => $q->where('type_id', $tid)->whereOr('type_id_1', $tid));
            }
        }
        if (isset($params['id'])) {
            $query->where('id', self::intParam($params, 'id', 0));
        }
        if (!empty($params['vod_letter'])) {
            $query->where('letter', is_scalar($params['vod_letter']) ? (string) $params['vod_letter'] : '');
        }
        if (self::hasText($params, 'vod_tag')) {
            LegacyContentFilter::dictLike($query, 'content_tag', 'tag', 'tag_id', 1, LegacyApiSupport::formatSqlString($params['vod_tag']));
        }
        if (self::hasText($params, 'vod_name')) {
            $query->whereLike('name', '%' . LegacyApiSupport::formatSqlString($params['vod_name']) . '%');
        }
        if (self::hasText($params, 'vod_blurb')) {
            $query->whereLike('blurb', '%' . LegacyApiSupport::formatSqlString($params['vod_blurb']) . '%');
        }
        if (self::hasText($params, 'vod_class')) {
            LegacyContentFilter::dictLike($query, 'content_class', 'class', 'class_id', 1, LegacyApiSupport::formatSqlString($params['vod_class']));
        }
        if (self::hasText($params, 'vod_area')) {
            $query->where('area', LegacyApiSupport::formatSqlString($params['vod_area']));
        }
        if (self::hasText($params, 'vod_year')) {
            LegacyContentFilter::yearEquals($query, LegacyApiSupport::formatSqlString($params['vod_year']));
        }
        if (self::hasText($params, 'vod_lang')) {
            $query->where('lang', LegacyApiSupport::formatSqlString($params['vod_lang']));
        }
        if (self::hasText($params, 'vod_level')) {
            $query->whereIn('level', self::inList(LegacyApiSupport::formatSqlString($params['vod_level'])));
        }
        if (self::hasText($params, 'vod_state')) {
            $query->where('state', LegacyApiSupport::formatSqlString($params['vod_state']));
        }
        if (self::hasText($params, 'vod_isend')) {
            $query->where('is_end', self::intParam($params, 'vod_isend', 0));
        }
        if (self::hasText($params, 'vod_actor')) {
            $actor = LegacyApiSupport::formatSqlString($params['vod_actor']);
            if (strlen($actor) > 0) {
                LegacyContentFilter::personLike($query, 1, explode(',', $actor));
            }
        }

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = is_scalar($params['orderby'] ?? null) ? (string) $params['orderby'] : '';
            $column  = !empty($orderby) ? (LegacyContentRows::column('vod', 'vod_' . $orderby) ?? 'updated_at') : 'updated_at';

            $rows = $query->order($column, 'desc')->order('id', 'desc')->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->rows->rows('vod', $rows, self::LIST_FIELDS);

            $playlinkOn = $this->support->playlinkOn();
            foreach ($list as $i => $v) {
                $list[$i]['vod_pic']       = LegacyApiSupport::imageUrl($v['vod_pic']);
                $list[$i]['vod_link']      = $this->detailLink($v);
                $list[$i]['vod_play_link'] = $playlinkOn
                    ? $this->support->episodeLink('play', (int) $v['vod_id'], (string) $v['vod_en'], (int) $v['type_id'], 1, 1)
                    : '';
            }
            $list = $this->support->appendVipExclusive($list);
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['vod_id'], $params)) !== null) {
            return $fail;
        }

        // 作者裁定（验收返工 A1）：过滤回收站；未审核仍可见（照 v10）。
        /** @var array<string, mixed>|null $row */
        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $row = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('id', self::intParam($params, 'vod_id', 0))->whereNull('recycled_at'))->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/data_not_found'));
        }

        $res = $this->rows->row('vod', $row);
        // 作者裁定（验收返工 A1）：三个访问密码不再返回明文，改成 v10
        // `get_play_info` 的写法（非空为 1、否则 0），键名与位置不变。
        foreach (['vod_pwd', 'vod_pwd_play', 'vod_pwd_down'] as $pwdKey) {
            $res[$pwdKey] = self::flag($res[$pwdKey]);
        }
        $res['vod_pic']       = LegacyApiSupport::imageUrl($res['vod_pic']);
        $res['vod_pic_thumb'] = LegacyApiSupport::imageUrl($res['vod_pic_thumb']);
        $res['vod_pic_slide'] = LegacyApiSupport::imageUrl($res['vod_pic_slide']);
        $res['vod_link']      = $this->detailLink($res);

        $locks                = $this->lockState((int) $res['vod_id'], $request);
        $res['vod_play_list'] = self::parseSourceList((string) $res['vod_play_from'], (string) $res['vod_play_url'], true, $locks['play'], $locks['play_episodes']);
        $res['vod_down_list'] = self::parseSourceList((string) $res['vod_down_from'], (string) $res['vod_down_url'], false, $locks['down'], $locks['down_episodes']);

        unset($res['vod_play_url'], $res['vod_play_server'], $res['vod_play_note']);
        unset($res['vod_down_url'], $res['vod_down_server'], $res['vod_down_note']);

        $res['type_is_vip_exclusive'] = $this->support->isVipExclusive((int) $res['type_id']);

        $fav                = $this->support->favState($this->support->currentUserId($request), 1, (int) $res['vod_id']);
        $res['is_fav']      = $fav['is_fav'];
        $res['fav_ulog_id'] = $fav['fav_ulog_id'];
        $res['user_has_up'] = LegacyApiSupport::hasDigg($request, 1, (int) $res['vod_id']);

        return LegacyApiEnvelope::ok($res, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `get_detail` 自己解析的 `vod_play_list`/`vod_down_list`（不是
     * `mac_play_list()`）：`$$$` 分组、`#` 分集、`$` 分名称与地址；播放列表
     * 每组带 `player_info:{show,from}`——v10 取 `config('maccms.player')[$from]
     * ['show']`，而 `maccms.php` 根本没有 `player` 这个键（播放器配置在
     * `vodplayer.php`），因此 `show` 恒等于 `from`，照抄这个结果。
     *
     * `$unlockedEpisodes`非 `null` 时逐集置空：未购集（坐标 `sid:nid` 不在集合里）地址置空串，
     * `sid` 取分组下标 + 1、`nid` 取分组内集序号（从 1 起，与 `VodStep` 保留的 v10 序号同口径）。
     *
     * @param array<string, true>|null $unlockedEpisodes
     *
     * @return array<int, array<string, mixed>>
     */
    private static function parseSourceList(string $fromRaw, string $urlRaw, bool $withPlayer, bool $locked, ?array $unlockedEpisodes = null): array
    {
        if ($fromRaw === '' || $fromRaw === '0' || $urlRaw === '' || $urlRaw === '0') {
            return [];
        }

        $froms = explode('$$$', $fromRaw);
        $urls  = explode('$$$', $urlRaw);

        $list = [];
        foreach ($froms as $k => $from) {
            $from = trim($from);
            if ($from === '' || $from === '0') {
                continue;
            }

            $episodes = [];
            $urlStr   = $urls[$k] ?? '';
            if ($urlStr !== '' && $urlStr !== '0') {
                foreach (explode('#', $urlStr) as $part) {
                    $part = trim($part);
                    if ($part === '' || $part === '0') {
                        continue;
                    }
                    $arr           = explode('$', $part);
                    $episodeLocked = $locked || ($unlockedEpisodes !== null && !isset($unlockedEpisodes[($k + 1) . ':' . (count($episodes) + 1)]));
                    $episodes[]    = ['name' => $arr[0], 'url' => $episodeLocked ? '' : ($arr[1] ?? $arr[0])];
                }
            }

            $list[] = $withPlayer
                ? ['from' => $from, 'player_info' => ['show' => $from, 'from' => $from], 'urls' => $episodes]
                : ['from' => $from, 'urls' => $episodes];
        }

        return $list;
    }

    /**
     * `get_year`/`get_class`/`get_area`：`type_id_1` 必填，按一级分类取去重
     * 后的非空取值，**不看 `status`/回收站**（v10 `Db::table('mac_vod')->
     * distinct(true)->field(...)->where(['type_id_1'=>...])`）。
     */
    private function getDistinct(Request $request, string $what): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['type_id_1'], $params)) !== null) {
            return $fail;
        }

        $typeId1 = self::intParam($params, 'type_id_1', 0);

        if ($what === 'class') {
            $values = LegacyContentFilter::distinctDictStrings('vod', 1, 'content_class', 'class', 'class_id', $typeId1);
        } else {
            $values = Db::name('vod')->where('type_id_1', $typeId1)->order('id', 'asc')->column($what);
            $values = array_map(static fn (mixed $v): string => $what === 'year' ? ((int) $v === 0 ? '' : (string) $v) : (string) $v, $values);
        }

        $return = [];
        foreach (array_unique($values) as $value) {
            if ($value !== '' && $value !== '0') {
                $return[] = $value;
            }
        }

        return LegacyApiEnvelope::ok(['total' => count($return), 'rows' => $return], LegacyLang::t('obtain_ok'));
    }

    private function getBanner(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 5);
        $start  = max(0, self::intParam($params, 'start', 0));
        $level  = self::strParam($params, 'level', '9');

        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1))->whereIn('level', self::inList($level))->order('updated_at', 'desc')->order('id', 'desc');
        $rows  = self::tp5Limited($query, $start, $num);
        $list  = $this->rows->rows('vod', $rows, self::BANNER_FIELDS);

        $userId = $this->support->currentUserId($request);
        $favMap = [];
        if ($userId > 0 && $list !== []) {
            $favMap = Db::name('user_record')->where('user_id', $userId)->where('type', 2)
                ->whereIn('rid', array_values(array_unique(array_map(static fn (array $v): int => (int) $v['vod_id'], $list))))
                ->order('id', 'asc')->column('id', 'rid');
        }

        foreach ($list as $i => $v) {
            $list[$i]['vod_pic']       = LegacyApiSupport::imageUrl($v['vod_pic']);
            $list[$i]['vod_pic_slide'] = LegacyApiSupport::imageUrl($v['vod_pic_slide']);
            $list[$i]['vod_link']      = $this->detailLink($v);
            $favUid                    = (int) ($favMap[(int) $v['vod_id']] ?? 0);
            $list[$i]['is_fav']        = $favUid > 0 ? 1 : 0;
            $list[$i]['fav_uid']       = $favUid;
            $content                   = strip_tags((string) $v['vod_content']);
            $list[$i]['vod_content']   = mb_strlen($content) > 100 ? mb_substr($content, 0, 100) . '...' : $content;
        }
        $list = $this->support->appendVipExclusive($list);

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private function getHot(Request $request): Response
    {
        $params = self::params($request);
        $num    = self::cappedNum($params, 'num', 6);
        $start  = self::intParam($params, 'start', 0);
        $typeId = self::intParam($params, 'type_id', 0);
        $level  = self::strParam($params, 'level');
        $by     = self::strParam($params, 'by', 'hits_month');
        if (!in_array($by, self::ALLOW_BY, true)) {
            $by = 'hits_month';
        }

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1));
        if ($typeId > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId));
        }
        if ($level !== '' && $level !== '0') {
            $query->whereIn('level', self::inList($level));
        }

        $list = $this->rows->rows('vod', $this->ordered($query, $by, $start, $num), self::HOT_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['vod_pic']       = LegacyApiSupport::imageUrl($v['vod_pic']);
            $list[$i]['vod_time_text'] = LegacyApiSupport::monthDay((int) $v['vod_time']);
            $list[$i]['vod_link']      = $this->detailLink($v);
        }
        $list = $this->support->appendVipExclusive($list);

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private function getLatestByType(Request $request): Response
    {
        $params = self::params($request);
        if (empty($params['type_id'])) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_type_id_required'));
        }

        $typeId = self::intParam($params, 'type_id', 0);
        $num    = self::cappedNum($params, 'num', 24);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;

        $typeIds = $this->support->typeFilterIds($typeId);
        if ($typeIds === []) {
            return LegacyApiEnvelope::ok(['total' => 0, 'today_new_count' => 0, 'rows' => []], LegacyLang::t('obtain_ok'));
        }

        $rows = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1))->whereIn('type_id', $typeIds)
            ->order('updated_at', 'desc')->order('id', 'desc')->limit($start, $num)->select()->toArray();
        $list = $this->rows->rows('vod', $rows, self::LATEST_FIELDS);
        foreach ($list as $i => $v) {
            $list[$i]['vod_pic']       = LegacyApiSupport::imageUrl($v['vod_pic']);
            $list[$i]['vod_time_text'] = LegacyApiSupport::monthDay((int) $v['vod_time']);
            $list[$i]['vod_link']      = $this->detailLink($v);
        }
        $list = $this->support->appendVipExclusive($list);

        $dayStart = date('Y-m-d 00:00:00');
        $dayEnd   = date('Y-m-d 00:00:00', (int) strtotime('tomorrow'));
        $today    = (int) $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1))->whereIn('type_id', $typeIds)
            ->where(static function (Query $q) use ($dayStart, $dayEnd): void {
                $q->where(static fn (Query $a) => $a->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayEnd))
                    ->whereOr(static fn (Query $b) => $b->where('updated_at', '>=', $dayStart)->where('updated_at', '<', $dayEnd));
            })
            ->count();

        return LegacyApiEnvelope::ok(['total' => count($list), 'today_new_count' => $today, 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    private function getRank(Request $request): Response
    {
        $params = self::params($request);
        $typeId = self::intParam($params, 'type_id', 0);
        $num    = self::cappedNum($params, 'num', 10);
        $start  = isset($params['start']) ? max(0, self::intParam($params, 'start', 0)) : 0;
        $by     = self::strParam($params, 'by', 'hits_month');
        if (!in_array($by, self::ALLOW_BY, true)) {
            $by = 'hits_month';
        }

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('status', 1));
        if ($typeId > 0) {
            $query->where(static fn (Query $q) => $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId));
        }

        $list = $this->rows->rows('vod', $this->ordered($query, $by, $start, $num), self::RANK_FIELDS);
        foreach ($list as $k => $v) {
            $list[$k]['vod_pic']  = LegacyApiSupport::imageUrl($v['vod_pic']);
            $list[$k]['rank']     = $k + 1;
            $list[$k]['vod_link'] = $this->detailLink($v);
        }
        $list = $this->support->appendVipExclusive($list);

        return LegacyApiEnvelope::ok(['total' => count($list), 'rows' => $list], LegacyLang::t('obtain_ok'));
    }

    /**
     * `get_play_info`/`get_down_info`：`id` 必填；`sid`/`nid` 默认 1；只取
     * `vod_status=1` 且未进回收站的影片（v10 `infoData()` + `vod_status`
     * 条件），查不到原样返回 `infoData()` 的 `{"code":1002,"msg":"获取失败"}`。
     */
    private function getEpisodeInfo(Request $request, string $flag): Response
    {
        $params = self::params($request);
        $id     = self::intParam($params, 'id', 0);
        $sid    = self::intParam($params, 'sid', 1);
        $nid    = self::intParam($params, 'nid', 1);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_id_required'));
        }

        /** @var array<string, mixed>|null $row */
        $row = $this->typeVisibility->excludeDisabled(LegacyContentFilter::table('vod')->where('id', $id)->where('status', 1)->whereNull('recycled_at'))->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $list = $this->playList->vod($id, $flag);
        // 作者裁定（验收返工 A2）：未通过 v11 播放/下载解锁判定（积分、mpt、
        // 会员组、访问密码，与 `VodPublicService` 给详情置空地址同一口径）时，
        // 结构不变、真实地址一律置空串（同 v11 `blankSourceUrls()`）。
        $lock = $this->lockState($id, $request, $sid, $nid);
        if ($lock[$flag]) {
            $list = self::blankPlayList($list);
        } elseif ($lock[$flag . '_episodes'] !== null) {
            // 按集计价：只置空未购的集。
            foreach ($list as $listSid => $group) {
                /** @var array<int, array<string, mixed>> $groupUrls */
                $groupUrls = $group['urls'];
                foreach ($groupUrls as $listNid => $episode) {
                    if (!isset($lock[$flag . '_episodes'][$listSid . ':' . $listNid])) {
                        $groupUrls[$listNid]['url'] = '';
                    }
                }
                $list[$listSid]['urls'] = $groupUrls;
                // 分组级 `url` 是 `名$地址#名$地址` 原串，必须随之重建，否则已锁集的地址仍在里面。
                $list[$listSid]['url'] = implode('#', array_map(static fn (array $e): string => $e['name'] . '$' . $e['url'], $groupUrls));
            }
        }
        $current = $list[$sid]['urls'][$nid] ?? null;
        $en      = (string) $row['en'];
        $typeId  = (int) $row['type_id'];

        if ($flag === 'play') {
            $info = [
                'vod_id'          => $id,
                'vod_name'        => (string) $row['name'],
                'vod_pic'         => LegacyApiSupport::imageUrl($row['pic']),
                'vod_remarks'     => (string) $row['remarks'],
                'vod_score'       => (string) $row['score'],
                'vod_copyright'   => (int) $row['copyright'],
                'vod_points_play' => (int) $row['points_play'],
                'vod_pwd_play'    => self::flag($row['pwd_play']),
                'type_id'         => $typeId,
                'play_list'       => $list,
                'current'         => $current,
                'sid'             => $sid,
                'nid'             => $nid,
                'play_url'        => $this->support->episodeLink('play', $id, $en, $typeId, $sid, $nid),
            ];
        } else {
            $info = [
                'vod_id'          => $id,
                'vod_name'        => (string) $row['name'],
                'vod_pic'         => LegacyApiSupport::imageUrl($row['pic']),
                'vod_points_down' => (int) $row['points_down'],
                'vod_pwd_down'    => self::flag($row['pwd_down']),
                'type_id'         => $typeId,
                'down_list'       => $list,
                'current'         => $current,
                'sid'             => $sid,
                'nid'             => $nid,
            ];
        }

        return LegacyApiEnvelope::ok($info, 'ok');
    }

    /**
     * 播放/下载是否锁定；影片对 v11 不可见（未审核等）时两者都视为锁定。
     *
     * ：按集计价时另带 `play_episodes`/`down_episodes`（已购坐标集合，`null` 表示整片粒度只看布尔），
     * 见 `VodPublicService::mediaLockState()`。
     *
     * @return array{play: bool, down: bool, play_episodes: array<string, true>|null, down_episodes: array<string, true>|null}
     */
    private function lockState(int $id, Request $request, ?int $sid = null, ?int $nid = null): array
    {
        return $this->vodPublic->mediaLockState($id, $this->support->identity($request), $sid, $nid)
            ?? ['play' => true, 'down' => true, 'play_episodes' => null, 'down_episodes' => null];
    }

    /**
     * `mac_play_list()` 分组形状不变，每组 `url`（`名$地址#...` 原串）与每集
     * `url` 置空串。
     *
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private static function blankPlayList(array $list): array
    {
        foreach ($list as $sid => $group) {
            $list[$sid]['url'] = '';
            /** @var array<int, array<string, mixed>> $urls */
            $urls = $group['urls'];
            foreach ($urls as $nid => $ep) {
                $urls[$nid]['url'] = '';
            }
            $list[$sid]['urls'] = $urls;
        }

        return $list;
    }

    private static function flag(mixed $value): int
    {
        $v = is_scalar($value) ? (string) $value : '';

        return ($v !== '' && $v !== '0') ? 1 : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ordered(Query $query, string $by, int $start, int $num): array
    {
        $column = LegacyContentRows::column('vod', 'vod_' . $by) ?? 'hits_month';

        return self::tp5Limited($query->order($column, 'desc')->order('id', 'desc'), $start, $num);
    }

    /**
     * @param array<string, mixed> $v
     */
    private function detailLink(array $v): string
    {
        return $this->support->contentLink('vod', (int) $v['vod_id'], (string) ($v['vod_en'] ?? ''), (int) ($v['type_id'] ?? 0));
    }
}
