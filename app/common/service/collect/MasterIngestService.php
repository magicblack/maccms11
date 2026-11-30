<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ActorService;
use app\common\service\ConfigService;
use app\common\service\content\ContentI18nSnapshot;
use app\common\service\RoleService;
use app\common\service\WebsiteService;
use app\common\util\HtmlSanitizer;
use think\facade\Db;

/**
 * 演员（actor）、角色（role）、网址（website）的外部入库：照 v10
 * `application/common/model/Collect.php` 的 `actor_data()`（`:1762-1931`）、`role_data()`（`:2037-2231`）、
 * `website_data()`（`:2359-2530`）。目前唯一的调用方是旧入口 `api.php/receive/{actor|role|website}`
 * （`LegacyReceiveService`）；#51（采集范围扩展）将来复用这里的入库核心，不另写一套。
 *
 * 返回 `{code, msg}`，`msg` 是 `<名称> <提示>`（v10 `:1928,2230,2528`），`code` 成功 1、跳过或失败 1001，
 * 提示文案取 v10 `application/lang/zh-cn.php:721-734`（外部机器解析的协议常量，不进 v11 多语言包）。
 *
 * 顺序照 v10：分类（actor、website）→ 名称过滤词 → 去重 → 新增 / 命中后 `uprule` 为空、锁定、逐字母更新。
 * 规则取 `provide.ingest_inrule/uprule/status_<t>`、过滤词取 `collect.filter_<t>`，字母含义见
 * `CollectRuleLetters` 与 `docs/contracts/admin-collect.md`。要点：
 *
 * - 新入库的 `status` 取配置，**请求里的 status 被忽略**（v10 `:1807,2077,2404`）。
 * - 除 `content` 外所有请求字段先过 `mac_strip_tags`（解码 `&lt; &gt; &nbsp; &amp;` 后 `strip_tags`）；
 *   空的 `blurb` 取 `content` 去标签后的前 100 个字（actor、website，`:1850,2447`）。
 * - 更新：每个字母只管自己的字段，新值非空且与旧值不同才改（封面还要求旧封面为空或 `http` 开头，
 *   且新旧不同或旧封面带 `#err`）；一项都没改 -> 「无需更新。」。没被改的 `tags`/`classes`/译文原样保留
 *   （`update()` 对未提交的数组键是整体清空语义，所以显式带回 / 更新后还原）。
 * - 入库加工：正文先经 {@see ExtendedContentProcessor::content()}
 *   （随机词、同义词）再算默认简介；新增成功后按 `collect.hits_*_<t>` 等写随机初始计数，更新不动计数。
 *   新增时请求里带的计数先写入、再按配置随机覆盖。
 * - 图片同步：新增、或封面被 uprule 更新后，按全站 `collect.sync_pic_<类型>` 投递封面下载（{@see CollectImageDispatcher}）。
 */
final class MasterIngestService
{
    private const MID_ACTOR   = 8;
    private const MID_ROLE    = 9;
    private const MID_WEBSITE = 11;

    /** 新增时照 v10 取请求值的计数列（`Collect.php:1813-1823` 等，`intval/floatval`），网址另有来路计数。 */
    private const REQUEST_COUNTERS         = ['hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'score_all', 'score_num'];
    private const WEBSITE_REQUEST_COUNTERS = ['referer', 'referer_day', 'referer_week', 'referer_month'];

    private const MSG_ADD_OK          = '新加入库，成功ok。';
    private const MSG_UPRULE_EMPTY    = '没有设置任何二次更新项目，跳过。';
    private const MSG_DATA_LOCK       = '数据已经锁定，跳过。';
    private const MSG_NOT_NEED_UPDATE = '无需更新。';
    private const MSG_TYPE_ERR        = '分类未绑定，跳过err';
    private const MSG_IN_FILTER       = '数据在过滤单中，跳过err';
    private const MSG_ROLE_REQUIRE    = '数据不完整role_name,role_actor,vod_name必须，跳过err。';
    private const MSG_ACTOR_REQUIRE   = '数据不完整actor_name,actor_sex必须，跳过err。';
    private const MSG_NAME_ERR        = '数据不完整，跳过err';
    private const MSG_REL_VOD_MISSING = '未找到相关视频无法关联，跳过。';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly ActorService $actorService,
        private readonly RoleService $roleService,
        private readonly WebsiteService $websiteService,
        private readonly ExtendedContentProcessor $processor,
        private readonly CollectImageDispatcher $imageDispatcher,
    ) {
    }

    /**
     * @param array<string, mixed> $raw    请求参数（`actor_*` 前缀）
     * @param int                  $typeId 已解析的本站分类 id；0 = 未绑定 / 不存在 / 不属于演员模块
     *
     * @return array{code: int, msg: string}
     */
    public function ingestActor(array $raw, int $typeId): array
    {
        $name = trim($this->scalarString($raw['actor_name'] ?? null));
        if ($typeId === 0) {
            return $this->fail($name, self::MSG_TYPE_ERR);
        }
        if ($this->isEmpty($name) || $this->isEmpty($this->scalarString($raw['actor_sex'] ?? null))) {
            return $this->fail($name, self::MSG_ACTOR_REQUIRE);
        }
        if ($this->inFilter('actor', $name)) {
            return $this->fail($name, self::MSG_IN_FILTER);
        }

        $v                = $this->stripFields($raw, 'actor_');
        $name             = trim($v['actor_name']);
        $config           = $this->configService->get('collect');
        $content          = $this->processor->content('actor', $this->scalarString($raw['actor_content'] ?? null), $config);
        $v['actor_blurb'] = $this->defaultBlurb($v['actor_blurb'] ?? '', $content);

        $inrule = $this->letters('actor', 'inrule');
        $query  = Db::name('actor')->whereNull('recycled_at')->where('name', $name);
        if (in_array('b', $inrule, true)) {
            $query->where('sex', $v['actor_sex']);
        }
        if (in_array('c', $inrule, true)) {
            $query->where('type_id', $typeId);
        }
        $info = $query->order('id', 'asc')->find();

        if ($info === null) {
            $payload = [
                'type_id'   => $typeId,
                'name'      => $name,
                'sex'       => $v['actor_sex'],
                'status'    => $this->status('actor'),
                'is_locked' => $this->lockFlag($raw['actor_lock'] ?? 0),
                'level'     => (int) ($raw['actor_level'] ?? 0),
                'content'   => $content,
                'blurb'     => $v['actor_blurb'],
                'tags'      => $this->splitNames($v['actor_tag'] ?? ''),
                'classes'   => $this->splitNames($v['actor_class'] ?? ''),
            ];
            foreach (['alias', 'color', 'pic', 'remarks', 'area', 'height', 'weight', 'birthday', 'birth_area', 'blood', 'starsign', 'school', 'works', 'tpl'] as $field) {
                if (isset($v['actor_' . $field])) {
                    $payload[$field] = $v['actor_' . $field];
                }
            }
            if (isset($v['actor_jumpurl'])) {
                $payload['jump_url'] = $v['actor_jumpurl'];
            }
            $id = (int) $this->actorService->create($payload)['id'];
            $this->processor->applyInitialCounters('actor', $id, $config, $this->requestedCounters('actor', $raw));
            $this->imageDispatcher->dispatch(0, self::MID_ACTOR, $id, (string) ($payload['pic'] ?? ''));

            return $this->ok($name, self::MSG_ADD_OK);
        }

        $blocked = $this->updateBlocker('actor', $info);
        if ($blocked !== null) {
            return $this->fail($name, $blocked);
        }

        $detail  = $this->actorService->detail((int) $info['id']);
        $letters = $this->letters('actor', 'uprule');
        $update  = [];
        $this->changedText($update, 'content', $letters, 'a', $content, (string) $detail['content'], true);
        $this->changedText($update, 'blurb', $letters, 'b', $v['actor_blurb'], (string) $detail['blurb']);
        $this->changedText($update, 'remarks', $letters, 'c', $v['actor_remarks'] ?? '', (string) $detail['remarks']);
        $this->changedText($update, 'works', $letters, 'd', $v['actor_works'] ?? '', (string) $detail['works']);
        $this->changedPic($update, $letters, 'e', $v['actor_pic'] ?? '', (string) $detail['pic']);

        if ($update === []) {
            return $this->fail($name, self::MSG_NOT_NEED_UPDATE);
        }

        $update['tags']    = $detail['tags'];
        $update['classes'] = $detail['classes'];
        $this->updatePreservingI18n('actor', (int) $info['id'], fn () => $this->actorService->update((int) $info['id'], $update));
        if (isset($update['pic'])) {
            $this->imageDispatcher->dispatch(0, self::MID_ACTOR, (int) $info['id'], (string) $update['pic']);
        }

        return $this->ok($name, '');
    }

    /**
     * @param array<string, mixed> $raw 请求参数（`role_*` 前缀 + `vod_name`/`douban_id`）
     *
     * @return array{code: int, msg: string}
     */
    public function ingestRole(array $raw): array
    {
        $name      = trim($this->scalarString($raw['role_name'] ?? null));
        $actorName = trim($this->scalarString($raw['role_actor'] ?? null));
        $vodName   = trim($this->scalarString($raw['vod_name'] ?? null));
        if ($this->isEmpty($name) || $this->isEmpty($actorName) || $this->isEmpty($vodName)) {
            return $this->fail($name, self::MSG_ROLE_REQUIRE);
        }
        if ($this->inFilter('role', $name)) {
            return $this->fail($name, self::MSG_IN_FILTER);
        }

        $v         = $this->stripFields($raw, 'role_');
        $actorName = $v['role_actor'];
        $name      = trim($v['role_name']);
        $config    = $this->configService->get('collect');
        $content   = $this->processor->content('role', $this->scalarString($raw['role_content'] ?? null), $config);

        $vodId = $this->findRelatedVod($raw, $vodName, $actorName);
        if ($vodId === null) {
            return $this->fail($name, self::MSG_REL_VOD_MISSING);
        }

        $info = Db::name('role')->whereNull('recycled_at')
            ->where('name', $name)->where('actor_name', $actorName)->where('vod_id', $vodId)
            ->order('id', 'asc')->find();

        if ($info === null) {
            $payload = [
                'vod_id'     => $vodId,
                'actor_name' => $actorName,
                'name'       => $name,
                'status'     => $this->status('role'),
                'is_locked'  => $this->lockFlag($raw['role_lock'] ?? 0),
                'level'      => (int) ($raw['role_level'] ?? 0),
                'content'    => $content,
            ];
            foreach (['color', 'remarks', 'pic', 'tpl'] as $field) {
                if (isset($v['role_' . $field])) {
                    $payload[$field] = $v['role_' . $field];
                }
            }
            if (isset($v['role_sort'])) {
                $payload['sort'] = (int) $v['role_sort'];
            }
            if (isset($v['role_jumpurl'])) {
                $payload['jump_url'] = $v['role_jumpurl'];
            }
            $id = (int) $this->roleService->create($payload)['id'];
            $this->processor->applyInitialCounters('role', $id, $config, $this->requestedCounters('role', $raw));
            $this->imageDispatcher->dispatch(0, self::MID_ROLE, $id, (string) ($payload['pic'] ?? ''));

            return $this->ok($name, self::MSG_ADD_OK);
        }

        $blocked = $this->updateBlocker('role', $info);
        if ($blocked !== null) {
            return $this->fail($name, $blocked);
        }

        $detail  = $this->roleService->detail((int) $info['id']);
        $letters = $this->letters('role', 'uprule');
        $update  = [];
        $this->changedText($update, 'content', $letters, 'a', $content, (string) $detail['content'], true);
        $this->changedText($update, 'remarks', $letters, 'b', $v['role_remarks'] ?? '', (string) $detail['remarks']);
        $this->changedPic($update, $letters, 'c', $v['role_pic'] ?? '', (string) $detail['pic']);

        if ($update === []) {
            return $this->fail($name, self::MSG_NOT_NEED_UPDATE);
        }

        $this->updatePreservingI18n('role', (int) $info['id'], fn () => $this->roleService->update((int) $info['id'], $update));
        if (isset($update['pic'])) {
            $this->imageDispatcher->dispatch(0, self::MID_ROLE, (int) $info['id'], (string) $update['pic']);
        }

        return $this->ok($name, '');
    }

    /**
     * @param array<string, mixed> $raw    请求参数（`website_*` 前缀）
     * @param int                  $typeId 已解析的本站分类 id；0 = 未绑定 / 不存在 / 不属于网址模块
     *
     * @return array{code: int, msg: string}
     */
    public function ingestWebsite(array $raw, int $typeId): array
    {
        $name = trim($this->scalarString($raw['website_name'] ?? null));
        if ($typeId === 0) {
            return $this->fail($name, self::MSG_TYPE_ERR);
        }
        if ($this->isEmpty($name)) {
            return $this->fail($name, self::MSG_NAME_ERR);
        }
        if ($this->inFilter('website', $name)) {
            return $this->fail($name, self::MSG_IN_FILTER);
        }

        $v                  = $this->stripFields($raw, 'website_');
        $name               = trim($v['website_name']);
        $config             = $this->configService->get('collect');
        $content            = $this->processor->content('website', $this->scalarString($raw['website_content'] ?? null), $config);
        $v['website_blurb'] = $this->defaultBlurb($v['website_blurb'] ?? '', $content);

        $inrule = $this->letters('website', 'inrule');
        $query  = Db::name('website')->whereNull('recycled_at')->where('name', $name);
        if (in_array('b', $inrule, true)) {
            $query->where('type_id', $typeId);
        }
        if (in_array('c', $inrule, true)) {
            $query->where('jump_url', $v['website_jumpurl'] ?? '');
        }
        $info = $query->order('id', 'asc')->find();

        if ($info === null) {
            $payload = [
                'type_id'   => $typeId,
                'name'      => $name,
                'status'    => $this->status('website'),
                'is_locked' => $this->lockFlag($raw['website_lock'] ?? 0),
                'level'     => (int) ($raw['website_level'] ?? 0),
                'content'   => $content,
                'blurb'     => $v['website_blurb'],
                'tags'      => $this->splitNames($v['website_tag'] ?? ''),
                'classes'   => $this->splitNames($v['website_class'] ?? ''),
            ];
            foreach (['sub', 'color', 'pic', 'logo', 'area', 'lang', 'remarks', 'tpl'] as $field) {
                if (isset($v['website_' . $field])) {
                    $payload[$field] = $v['website_' . $field];
                }
            }
            if (isset($v['website_sort'])) {
                $payload['sort'] = (int) $v['website_sort'];
            }
            if (isset($v['website_jumpurl'])) {
                $payload['jump_url'] = $v['website_jumpurl'];
            }
            $id = (int) $this->websiteService->create($payload)['id'];
            $this->processor->applyInitialCounters('website', $id, $config, $this->requestedCounters('website', $raw));
            $this->imageDispatcher->dispatch(0, self::MID_WEBSITE, $id, (string) ($payload['pic'] ?? ''));

            return $this->ok($name, self::MSG_ADD_OK);
        }

        $blocked = $this->updateBlocker('website', $info);
        if ($blocked !== null) {
            return $this->fail($name, $blocked);
        }

        $detail  = $this->websiteService->detail((int) $info['id']);
        $letters = $this->letters('website', 'uprule');
        $update  = [];
        $this->changedText($update, 'content', $letters, 'a', $content, (string) $detail['content'], true);
        $this->changedText($update, 'blurb', $letters, 'b', $v['website_blurb'], (string) $detail['blurb']);
        $this->changedText($update, 'remarks', $letters, 'c', $v['website_remarks'] ?? '', (string) $detail['remarks']);
        $this->changedText($update, 'jump_url', $letters, 'd', $v['website_jumpurl'] ?? '', (string) $detail['jump_url']);
        $this->changedPic($update, $letters, 'e', $v['website_pic'] ?? '', (string) $detail['pic']);

        if ($update === []) {
            return $this->fail($name, self::MSG_NOT_NEED_UPDATE);
        }

        $update['tags']    = $detail['tags'];
        $update['classes'] = $detail['classes'];
        $this->updatePreservingI18n('website', (int) $info['id'], fn () => $this->websiteService->update((int) $info['id'], $update));
        if (isset($update['pic'])) {
            $this->imageDispatcher->dispatch(0, self::MID_WEBSITE, (int) $info['id'], (string) $update['pic']);
        }

        return $this->ok($name, '');
    }

    // ---------------------------------------------------------------------

    /**
     * 请求里带的计数：v10 新增时 `insert($v)` 整行写入请求值，再由配置的随机区间覆盖（见
     * {@see ExtendedContentProcessor::applyInitialCounters()}）。只取请求里出现的列；负数按 0、评分夹到列范围 0..10
     * （v11 列是无符号、`decimal(3,1)`，v10 宽松模式下 MySQL 同样会截成这个范围）。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, int|float>
     */
    private function requestedCounters(string $type, array $raw): array
    {
        $columns = $type === 'website' ? [...self::REQUEST_COUNTERS, ...self::WEBSITE_REQUEST_COUNTERS] : self::REQUEST_COUNTERS;
        $out     = [];
        foreach ($columns as $column) {
            $value = $raw[$type . '_' . $column] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $out[$column] = max(0, (int) $value);
            }
        }
        $score = $raw[$type . '_score'] ?? null;
        if (is_scalar($score) && (string) $score !== '') {
            $out['score'] = min(10.0, max(0.0, round((float) $score, 1)));
        }

        return $out;
    }


    /**
     * 命中已有记录后，`uprule` 为空 / 数据锁定 -> 跳过文案；可以继续更新则返回 null（v10 `:1876-1881` 等）。
     *
     * @param array<string, mixed> $info
     */
    private function updateBlocker(string $type, array $info): ?string
    {
        if ($this->letters($type, 'uprule') === []) {
            return self::MSG_UPRULE_EMPTY;
        }
        if ((int) $info['is_locked'] === 1) {
            return self::MSG_DATA_LOCK;
        }

        return null;
    }

    /**
     * role 关联影片（v10 `:2120-2161`）：`douban_id` 非空按豆瓣 ID，否则按 `vod_name`；`inrule` 含 `c`
     * 追加「影片演员含 role_actor」，含 `d` 追加「影片导演含 role_actor」，两者同选时导演或演员任一命中。
     * v10 的 `vod_actor`/`vod_director` LIKE 换成 `vod_person` 表按人名 LIKE（偏离类别 1：数据模型不同）。
     *
     * @param array<string, mixed> $raw
     */
    private function findRelatedVod(array $raw, string $vodName, string $actorName): ?int
    {
        $query    = Db::name('vod')->whereNull('recycled_at');
        $doubanId = $this->scalarString($raw['douban_id'] ?? null);
        if (!$this->isEmpty($doubanId)) {
            $query->where('douban_id', (int) $doubanId);
        } else {
            $query->where('name', $vodName);
        }

        $inrule     = $this->letters('role', 'inrule');
        $names      = $this->splitNames($actorName);
        $byActor    = in_array('c', $inrule, true);
        $byDirector = in_array('d', $inrule, true);
        if ($byActor && $byDirector) {
            $ids = array_values(array_unique(array_merge($this->vodIdsByPersonLike(1, $names), $this->vodIdsByPersonLike(2, $names))));
            $query->whereIn('id', $ids === [] ? [0] : $ids);
        } elseif ($byActor) {
            $ids = $this->vodIdsByPersonLike(1, $names);
            $query->whereIn('id', $ids === [] ? [0] : $ids);
        } elseif ($byDirector) {
            $ids = $this->vodIdsByPersonLike(2, $names);
            $query->whereIn('id', $ids === [] ? [0] : $ids);
        }

        $id = $query->order('id', 'asc')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param array<int, string> $names
     *
     * @return array<int, int>
     */
    private function vodIdsByPersonLike(int $role, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $query = Db::name('vod_person')->where('role', $role)->where(function ($q) use ($names): void {
            foreach ($names as $name) {
                $q->whereOr('name', 'like', '%' . addcslashes($name, '%_\\') . '%');
            }
        });

        return array_values(array_unique(array_map('intval', $query->column('vod_id'))));
    }

    /**
     * 文本字段更新（v10 `!empty(新值) && 新值 != 旧值`）。`$html` 为真时新值先过富文本净化再比较
     * （库里存的是净化后的值，不净化直接比会让每次重复提交都被判成「有变化」）。
     *
     * @param array<string, mixed> $update
     * @param array<int, string>   $letters
     */
    private function changedText(array &$update, string $key, array $letters, string $letter, string $new, string $old, bool $html = false): void
    {
        if (!in_array($letter, $letters, true) || $this->isEmpty($new)) {
            return;
        }

        $compare = $html ? HtmlSanitizer::purify($new) : $new;
        if ($compare !== $old) {
            $update[$key] = $new;
        }
    }

    /**
     * 封面更新（v10 `:1900,2200,2500`）：旧封面为空或以 `http` 开头（还没被本地化），且新值非空、与旧值不同
     * 或旧封面带 `#err` 失败标记。新值为空不替换（v10 会清空封面，偏离类别 3：明显 bug）。
     *
     * @param array<string, mixed> $update
     * @param array<int, string>   $letters
     */
    private function changedPic(array &$update, array $letters, string $letter, string $new, string $old): void
    {
        if (!in_array($letter, $letters, true) || $new === '') {
            return;
        }
        if ($old !== '' && !str_starts_with($old, 'http')) {
            return;
        }
        if ($new !== $old || str_contains($old, '#err')) {
            $update['pic'] = $new;
        }
    }

    private function updatePreservingI18n(string $table, int $id, callable $update): void
    {
        $snapshot = ContentI18nSnapshot::take($table, $id);
        $update();
        ContentI18nSnapshot::restore($table, $id, $snapshot);
    }

    /**
     * 除 `content` 外的请求字段过 `mac_strip_tags`（v10 `:1796-1800` 等）；标量以外的值丢弃。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, string>
     */
    private function stripFields(array $raw, string $prefix): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            if (!is_scalar($value) || str_contains($key, '_content')) {
                continue;
            }
            if (str_starts_with($key, $prefix)) {
                $out[$key] = $this->stripTags((string) $value);
            }
        }

        return $out;
    }

    /** v10 `mac_strip_tags()`（`common.php:4478`）：先解码 `&lt; &gt; &nbsp; &amp;` 再 `strip_tags`。 */
    private function stripTags(string $value): string
    {
        $decoded = preg_replace_callback('/&([a-zA-Z0-9#]+);/', static function (array $m): string {
            return match ($m[0]) {
                '&lt;'   => '<',
                '&gt;'   => '>',
                '&nbsp;' => ' ',
                '&amp;'  => '&',
                default  => $m[0],
            };
        }, $value);

        return strip_tags((string) $decoded);
    }

    /** v10 `:1850-1852`：摘要为空时取简介正文去标签后的前 100 个字。 */
    private function defaultBlurb(mixed $blurb, mixed $content): string
    {
        $blurb = trim((string) $blurb);
        if ($blurb !== '') {
            return $blurb;
        }

        return mb_substr(trim(strip_tags((string) $content)), 0, 100);
    }

    /** v10 `mac_array_filter()`（`common.php:1240`）：名称包含任一非空过滤词（区分大小写的子串）即命中。 */
    private function inFilter(string $type, string $name): bool
    {
        /** @var array<int, string> $words */
        $words = (array) $this->configService->get('collect')['filter_' . $type];
        foreach ($words as $word) {
            if ($word !== '' && str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function letters(string $type, string $rule): array
    {
        $mid     = ['actor' => CollectIngestService::MID_ACTOR, 'role' => CollectIngestService::MID_ROLE, 'website' => CollectIngestService::MID_WEBSITE][$type];
        $allowed = $rule === 'inrule' ? CollectRuleLetters::inrule($mid) : CollectRuleLetters::uprule($mid);

        return array_values(array_intersect((array) $this->configService->get('provide')['ingest_' . $rule . '_' . $type], $allowed));
    }

    private function status(string $type): int
    {
        return (int) $this->configService->get('provide')['ingest_status_' . $type] === 1 ? 1 : 0;
    }

    private function lockFlag(mixed $value): int
    {
        return is_scalar($value) && (int) $value === 1 ? 1 : 0;
    }

    /** PHP `empty()` 在字符串上的语义：空串与 `'0'` 都算空。 */
    private function isEmpty(string $value): bool
    {
        $value = trim($value);

        return $value === '' || $value === '0';
    }

    /**
     * 请求参数按字符串安全读取：非标量（数组/对象）一律视为未提供（空串），
     * 避免 `(string) $array` 触发 "Array to string conversion"。
     */
    private function scalarString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * v10 `mac_format_text()` 的分隔符（`/ ， | 、 ,`）。
     *
     * @return array<int, string>
     */
    private function splitNames(string $raw): array
    {
        $names = [];
        foreach (preg_split('/[\/，|、,]/u', $raw) ?: [] as $name) {
            $name = trim($name);
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{code: int, msg: string}
     */
    private function ok(string $name, string $tip): array
    {
        return ['code' => 1, 'msg' => $name . ' ' . $tip];
    }

    /**
     * @return array{code: int, msg: string}
     */
    private function fail(string $name, string $tip): array
    {
        return ['code' => 1001, 'msg' => $name . ' ' . $tip];
    }
}
