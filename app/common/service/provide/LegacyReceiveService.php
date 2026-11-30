<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\service\collect\CollectImageDispatcher;
use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CommentIngestService;
use app\common\service\collect\MasterIngestService;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\ReceiveTypeMapper;
use app\Request;
use think\facade\Db;
use think\Response;
use Throwable;

/**
 * `api.php/receive/{vod|art|actor|role|website|manga}` 旧入口协议兼容
 * （阶段 19L「v10 旧入口兼容」计划批次三，设计文档
 *  §2.3/§3.3）。
 *
 * **协议形状**：单条、字段直接铺在请求顶层（`vod_name=...&type_id=...`，
 * `$request->param()` 合并 GET+POST，同 v10 `input('','','trim,urldecode')`
 * 读取方式）；`?pass=` 做全局共享密钥鉴权；成功 `{"code":1,"msg":""}`，
 * 失败按 v10 固定错误码（`3001`/`3002`/`3003` 鉴权类，`2001`~`2003` 各类型
 * 字段缺失，`1001` 入库过程中的其它失败，逐字照抄 v10
 * `application/api/controller/Receive.php` + `application/common/model/
 * Collect.php` 源码——这些数字是外部协议常量，不登记进 v11 `ErrorCode`
 * 枚举、不补 9 语言包（同批次二 `LegacyProvideService` 已有的先例：v10
 * 自己也是直接 `lang('api/xxx')` 取一份写死的中文文案，不是给人看的多语言
 * UI 文案，是给外部机器解析的协议常量）。
 *
 * **鉴权判断顺序照抄 v10**：`receive_status` 关闭 → 3001；`?pass=` 与
 * `legacy.receive_pass` 不匹配（`hash_equals()` 常量时间比较）→ 3002；
 * 密钥长度 <16 → 3003——顺序不能颠倒（v10 `Receive::__construct()` 先判
 * 相等再判长度：密钥未配置时相等判断用两个空串比较为真，落到长度判断
 * 拿到 3003，效果等价于"未配置＝拒绝"）。
 *
 * **入库管线**：`vod`/`art`/`manga` 复用既有 `CollectIngestService::
 * ingestItem()`（与 `IngestService`——`/api/ingest/*`——共用同一条管线，
 * 不重复实现过滤/去重/更新规则），入库规则配置沿用 `config.provide` 的
 * `ingest_opt_<type>`/`ingest_inrule_<type>`/`ingest_uprule_<type>`
 * 三组既有键（与 `IngestService` 完全同一份配置，不新增 `legacy` scope
 * 键——这三个键本来就是"入库时怎么去重/怎么更新"的规则，与"走哪个入口
 * 进来"无关）。漫画章节字段 manga_play_from/url 映射后复用同一管线，
 * 更新保留既有来源，仅在 uprule 含 a 时追加新来源。
 *
 * **`actor`/`role`/`website`**：入口校验（2001~2003）留在本类，其余交给
 * `MasterIngestService`——v10 `Collect::actor_data()`/`role_data()`/`website_data()` 的分类、过滤词、
 * 去重（`inrule`）、锁定、`uprule` 逐字母更新、返回 `{code, msg}`（`msg` 是 `<名称> <提示>`）。
 * 规则取 `provide.ingest_*_<t>`、过滤词取 `collect.filter_<t>`。`type_id` 给了但不存在于本站该模块分类
 * 时回 1001「分类未绑定，跳过err」（v10 会照写一个悬空分类，判据 4 保留 v11 收紧）。
 *
 * **入口校验与鉴权失败的 `msg`** 取 v10 中文（`application/lang/zh-cn.php:2925-2937`）。
 *
 * **vod/art/manga 的结果**：新增 `{1, 新加入库}`、更新 `{1, ''}`、
 * 各种跳过 `{1001, 原因}`；文案取语言包 `legacy.collect_<原因>`（九种语言，v10 `model/collect/*` 原文），art 前缀 `<名称> `。
 * `type_id`/`type_name` 解析不出本模块分类 → `{1001, 分类未绑定}`，不入库（v10 会照写悬空分类，同 actor/website 的收紧）。
 * 请求里的全部 `<t>_*` 字段经 {@see mapItem()} 交给入库管线；计数与时间（`*_hits*`、`*_up/down`、`*_score*`、`*_time_add`、
 * `*_time_update`）在新增成功后按请求值写回（v10 整行写入）。
 *
 * **`api.php/receive`、`receive/index`**：v10 `index()` 空动作，鉴权通过回 200 空体，常被当口令探针。
 */
final class LegacyReceiveService
{
    /** @var array<int, string> */
    private const TYPES = ['vod', 'art', 'actor', 'role', 'website', 'manga', 'comment', 'index'];

    /**
     * 入库后按请求值写回的计数/时间列：v10 字段后缀 => [v11 列, 类型]。
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const POST_INSERT_COLUMNS = [
        'hits'      => ['hits', 'int'], 'hits_day' => ['hits_day', 'int'], 'hits_week' => ['hits_week', 'int'], 'hits_month' => ['hits_month', 'int'],
        'up'        => ['up', 'int'], 'down' => ['down', 'int'], 'score' => ['score', 'dec'], 'score_all' => ['score_all', 'int'],
        'score_num' => ['score_num', 'int'], 'time_add' => ['created_at', 'ts'], 'time_update' => ['updated_at', 'ts'],
    ];

    /** 分类树 mid（用于 type_id/type_name 反查），role 没有分类树。 */
    private const MID = ['vod' => 1, 'art' => 2, 'actor' => 8, 'website' => 11, 'manga' => 12];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly CollectIngestService $collectIngestService,
        private readonly CollectImageDispatcher $imageDispatcher,
        private readonly MasterIngestService $masterIngestService,
        private readonly ReceiveTypeMapper $receiveTypeMapper,
        private readonly CommentIngestService $commentIngestService,
    ) {
    }

    public function handle(string $type, Request $request): Response
    {
        if (!in_array($type, self::TYPES, true)) {
            return $this->json(3001, LegacyLang::t('api/close_err'));
        }

        $query = (array) $request->param();
        $cfg   = $this->configService->get('legacy');

        if (!(bool) $cfg['receive_status']) {
            return $this->json(3001, LegacyLang::t('api/close_err'));
        }

        $providedPass = $query['pass'] ?? '';
        if (!is_scalar($providedPass)) {
            // ：`pass[]=…` / POST 数组体时 `$request->param()` 给 array，
            // `(string)` 触发 "Array to string conversion"（E_WARNING → ErrorException → 500）。
            // 照 v10 `Receive::__construct()` 的 `!=` 宽松比较：数组口令与配置不相等 → 3002。
            return $this->json(3002, LegacyLang::t('api/pass_err'));
        }
        $providedPass   = (string) $providedPass;
        $configuredPass = (string) $cfg['receive_pass'];
        if (!hash_equals($configuredPass, $providedPass)) {
            return $this->json(3002, LegacyLang::t('api/pass_err'));
        }
        if (strlen($configuredPass) < 16) {
            return $this->json(3003, LegacyLang::t('api/pass_safe_err'));
        }

        try {
            return match ($type) {
                'index'               => Response::create('', 'html'),
                'vod', 'art', 'manga' => $this->receiveViaCollectPipeline($type, $query),
                'actor'               => $this->receiveActor($query),
                'role'                => $this->receiveRole($query),
                'website'             => $this->receiveWebsite($query),
                'comment'             => $this->receiveComment($query),
            };
        } catch (Throwable $e) {
            return $this->json(1001, $e->getMessage());
        }
    }

    /**
     * `vod`/`art`/`manga`：复用 `CollectIngestService::ingestItem()`
     * （类文档已说明字段字典与 `IngestService::mapItem()` 的前缀约定一致，
     * 因为两者本来面向同一种 v10 字段命名）。
     *
     * @param array<string, mixed> $query
     */
    private function receiveViaCollectPipeline(string $type, array $query): Response
    {
        $prefix = $type . '_';
        $name   = $this->scalarValue($query[$prefix . 'name'] ?? '');
        if ($this->isEmpty($name)) {
            return $this->json(2001, LegacyLang::t('api/require_name'));
        }
        if ($this->isEmpty($query['type_id'] ?? null) && $this->isEmpty($query['type_name'] ?? null)) {
            return $this->json(2002, LegacyLang::t('api/require_type'));
        }

        $mid    = self::MID[$type];
        $typeId = $this->validTypeId($mid, $query);
        // v10 `Collect.php:646`：`type_id==0` → 分类未绑定；v11 另把「给了但本站不存在 / 不属于该模块」也归到这里。
        if ($typeId === 0) {
            return $this->collectResult($type, $name, 1001, CollectIngestService::SKIP_TYPE);
        }

        $cfg                   = $this->configService->get('provide');
        $collectRow            = $this->buildCollectRow($mid, $cfg, $type);
        $collectRow['binding'] = json_encode([(string) $typeId => $typeId]);

        $item    = $this->mapItem($type, $typeId, $query);
        $outcome = $this->collectIngestService->ingestItem($collectRow, $item);
        // ：照 v10 receive 按全站 `collect.sync_pic_<类型>` 下载封面（没有资源站行，跟随全站）。
        $this->imageDispatcher->dispatchIngestResult(0, $outcome);

        return match ($outcome['outcome']) {
            CollectIngestService::OUTCOME_FAILED   => $this->json(1001, (string) ($outcome['message'] ?? '')),
            CollectIngestService::OUTCOME_SKIPPED  => $this->collectResult($type, $name, 1001, $outcome['reason'] ?? CollectIngestService::SKIP_NOT_NEEDED),
            CollectIngestService::OUTCOME_INSERTED => $this->afterInsert($type, (int) $outcome['id'], $query, $name),
            default                                => $this->collectResult($type, $name, 1, null),
        };
    }

    /**
     * 新增成功：把请求里的计数与时间写回（v10 整行写入，`VodService::create()` 不接受这些列），再回 `add_ok`。
     *
     * @param array<string, mixed> $query
     */
    private function afterInsert(string $type, int $id, array $query, string $name): Response
    {
        $update = [];
        foreach (self::POST_INSERT_COLUMNS as $suffix => [$column, $kind]) {
            $raw = $query[$type . '_' . $suffix] ?? null;
            if (!is_scalar($raw) || trim((string) $raw) === '') {
                continue;
            }
            $value           = trim((string) $raw);
            $update[$column] = match ($kind) {
                'int'   => max(0, min((int) $value, 4294967295)),
                'dec'   => number_format(max(0.0, min((float) $value, 10.0)), 1, '.', ''),
                default => ctype_digit($value) && strlen($value) === 10 ? date('Y-m-d H:i:s', (int) $value) : null,
            };
            if ($update[$column] === null) {
                unset($update[$column]);
            }
        }
        if ($update !== [] && $id > 0) {
            Db::name($type)->where('id', $id)->update($update);
        }

        return $this->collectResult($type, $name, 1, 'add_ok');
    }

    /**
     * v10 `return ['code' => ..., 'msg' => $des]`：vod/manga 只有文案，art 是 `<名称> <文案>`（`Collect.php:1223,1633,3128`）。
     * `$key` 为 `null` 时文案为空串（更新成功）；`filter_year` 只有资源站采集会产生，receive 不会走到。
     */
    private function collectResult(string $type, string $name, int $code, ?string $key): Response
    {
        $text = $key === null ? '' : lang('legacy.collect_' . $key);

        return $this->json($code, $type === 'art' ? $name . ' ' . $text : $text);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function receiveActor(array $query): Response
    {
        if ($this->isEmpty($query['actor_name'] ?? null)) {
            return $this->json(2001, LegacyLang::t('api/require_actor_name'));
        }
        if ($this->isEmpty($query['actor_sex'] ?? null)) {
            return $this->json(2002, LegacyLang::t('api/require_sex'));
        }
        if ($this->isEmpty($query['type_id'] ?? null) && $this->isEmpty($query['type_name'] ?? null)) {
            return $this->json(2003, LegacyLang::t('api/require_type'));
        }

        $result = $this->masterIngestService->ingestActor($query, $this->validTypeId(self::MID['actor'], $query));

        return $this->json($result['code'], $result['msg']);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function receiveWebsite(array $query): Response
    {
        if ($this->isEmpty($query['website_name'] ?? null)) {
            return $this->json(2001, LegacyLang::t('api/require_name'));
        }
        if ($this->isEmpty($query['type_id'] ?? null) && $this->isEmpty($query['type_name'] ?? null)) {
            return $this->json(2002, LegacyLang::t('api/require_type'));
        }

        $result = $this->masterIngestService->ingestWebsite($query, $this->validTypeId(self::MID['website'], $query));

        return $this->json($result['code'], $result['msg']);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function receiveRole(array $query): Response
    {
        if ($this->isEmpty($query['role_name'] ?? null)) {
            return $this->json(2001, LegacyLang::t('api/require_role_name'));
        }
        if ($this->isEmpty($query['role_actor'] ?? null)) {
            return $this->json(2002, LegacyLang::t('api/require_actor_name'));
        }
        if ($this->isEmpty($query['vod_name'] ?? null) && $this->isEmpty($query['douban_id'] ?? null)) {
            return $this->json(2003, LegacyLang::t('api/require_rel_vod'));
        }

        $result = $this->masterIngestService->ingestRole($query);

        return $this->json($result['code'], $result['msg']);
    }

    /**
     * `receive/comment`：入口校验 2001/2002/2004/2003，其余交给 `CommentIngestService`。
     * v10 语言包里 `api/require_comment_name` 被定义了两次（`zh-cn.php:2940-2941`），后者生效，所以 2001 与 2002 的 `msg` 都是「评论内容必须err」。
     *
     * @param array<string, mixed> $query
     */
    private function receiveComment(array $query): Response
    {
        if ($this->isEmpty($query['comment_name'] ?? null)) {
            return $this->json(2001, LegacyLang::t('api/require_comment_name'));
        }
        if ($this->isEmpty($query['comment_content'] ?? null)) {
            return $this->json(2002, LegacyLang::t('api/require_comment_name'));
        }
        if ($this->isEmpty($query['comment_mid'] ?? null)) {
            return $this->json(2004, LegacyLang::t('api/require_mid'));
        }
        if ($this->isEmpty($query['rel_name'] ?? null) && $this->isEmpty($query['douban_id'] ?? null)) {
            return $this->json(2003, LegacyLang::t('api/require_rel_name'));
        }

        $result = $this->commentIngestService->ingest($query);

        return $this->json($result['code'], $result['msg']);
    }

    /** PHP `empty()` 在请求参数上的语义：缺失、空串、`'0'` 都算空（v10 入口校验用 `empty()`）。 */
    private function isEmpty(mixed $value): bool
    {
        if ($value === null || is_array($value)) {
            return $value === null || $value === [];
        }

        $value = trim((string) $value);

        return $value === '' || $value === '0';
    }

    /**
     * 请求参数按字符串安全读取：非标量（数组/对象）一律视为未提供（空串），
     * 避免 `(string) $array` 触发 "Array to string conversion"。
     */
    private function scalarValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * 请求给的分类解析成本站该模块下真实存在的分类 id；解析不出或不属于该模块返回 0（= 未绑定）。
     *
     * @param array<string, mixed> $query
     */
    private function validTypeId(int $mid, array $query): int
    {
        $typeId = $this->resolveTypeId($mid, $query);

        return $typeId !== null && $this->typeIdValid($typeId, $mid) ? $typeId : 0;
    }

    /**
     * 请求里的 `<t>_*` 字段转成入库管线的条目（：键名同 `CollectSourceClient::normalizeJsonItem()`，另加 v10 receive
     * 能写入、采集不产出的扩展键，见 `CollectIngestService::EXTENDED_STRING/EXTENDED_INT`）。缺的键是空串。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, string>
     */
    private function mapItem(string $type, int $typeId, array $raw): array
    {
        $prefix = $type . '_';
        $item   = ['remote_type_id' => (string) $typeId];
        foreach (CollectIngestService::ITEM_FIELDS[$type] as $field) {
            $value        = $raw[$prefix . $field] ?? '';
            $item[$field] = is_scalar($value) ? (string) $value : '';
        }
        // 漫画章节在 v10 receive 叫 `manga_play_from/url`（同既有协议）。
        foreach (['name', 'pic', 'remarks', 'content', 'year', 'area', 'lang', 'actor', 'director', 'play_from', 'play_url'] as $field) {
            $item[$field] ??= '';
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $cfg `config.provide` 的既有 `ingest_*` 键
     *
     * @return array<string, mixed>
     */
    private function buildCollectRow(int $mid, array $cfg, string $type): array
    {
        return [
            'id'          => 0,
            'mid'         => $mid,
            'filter'      => 0,
            'filter_from' => json_encode([]),
            'filter_year' => json_encode([]),
            'opt'         => (int) $cfg['ingest_opt_' . $type],
            'binding'     => json_encode([]),
            'inrule'      => json_encode((array) $cfg['ingest_inrule_' . $type]),
            'uprule'      => json_encode((array) $cfg['ingest_uprule_' . $type]),
            // ：v10 receive 走全站 `collect.vod.urlrole`（`Collect.php:1030`），v11 落在 `collect.urlrole`。
            'urlrole' => $mid === CollectIngestService::MID_VOD ? (int) $this->configService->get('collect')['urlrole'] : 0,
        ];
    }

    private function typeIdValid(int $typeId, int $mid): bool
    {
        $row = Db::name('type')->where('id', $typeId)->find();

        return $row !== null && (int) $row['mid'] === $mid;
    }

    /**
     * 只做"解析"，presence（是否提交了 `type_id`/`type_name` 其一）由各
     * `receive*()` 方法自行判断——两者是不同层次的失败（前者是 v10 的
     * `2002`/`2003` 类字段缺失错误，后者是深层的"类型不存在"，v10 对应
     * `model/collect/type_err` 走的是通用 `1001`，同类文档「入库管线」
     * 已说明的分层）。
     *
     * @param array<string, mixed> $query
     */
    private function resolveTypeId(int $mid, array $query): ?int
    {
        $typeId = $query['type_id'] ?? null;
        if (is_scalar($typeId) && !empty($typeId) && ctype_digit((string) $typeId)) {
            return (int) $typeId;
        }

        $typeName = $this->scalarValue($query['type_name'] ?? '');
        if ($typeName !== '') {
            $type = array_search($mid, self::MID, true);

            return $type !== false ? $this->receiveTypeMapper->resolve($type, $typeName) : null;
        }

        return null;
    }

    private function json(int $code, string $msg): Response
    {
        return Response::create(['code' => $code, 'msg' => $msg], 'json');
    }
}
