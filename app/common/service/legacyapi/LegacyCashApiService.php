<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\CashService;
use app\common\service\trade\YuanAmount;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/cash/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次七 G3，19l6）：
 * v10 源码 `application/api/controller/Cash.php` 五个动作 `get_list`/`get_detail`/
 * `create`/`del`/`get_config`。构造函数先过 `PublicApi::check_config()` 网关（由
 * {@see AbstractLegacyApiService::handle()} 完成）；`get_list`/`get_detail`/`create`/
 * `del` 各自调用 `_checkLogin()`（未登录 `1401 未登录，请先登录`），`get_config` **不要求
 * 登录**。**涉及真钱**：金额下限 / 开关 / 余额判断 / 冻结 / 撤销解冻全部复用
 * {@see CashService}（`apply()` 的同事务冻结 + 落库，`cancel()` 的 `status 0 -> 3` 条件更新
 * + 同事务解冻），本类只做参数形状与出参转换；v10 出参需要的原始行、金额换算、批量撤销是
 * Service 上新增的方法（`applyByMoney()`/`legacyConfig()`/`legacyListOwn()`/`legacyFindOwn()`/
 * `legacyCancelPending()`）。
 *
 * **`create` 与 v10 同序**：登录 `1401` -> CSRF（{@see LegacyCsrfGuard}，`1001 参数错误`；
 * v10 无 POST 方法限制）-> 校验（`1001 参数错误: <TP5 文案>`）-> 开关 `1005` -> 下限 `1006` ->
 * 余额 `1007` -> 冻结落库。成功 `{"code":1,"msg":"保存成功!"}`（无 `info`）。
 * **`del`**：`ids`（逗号分隔）/`all=1` 二选一；成功恒 `{"code":1,"msg":"删除成功"}`，命中 0 条同样成功。
 * **`get_list`** `info` 是 v10 `listData()` 整个返回值（含嵌套的 `code`/`msg`，v10 怪癖）：
 * `{code:1,msg:'数据列表',page,pagecount,limit,total,list}`，行 = `mac_cash` 10 列 + `user_name`。
 * **`get_detail`** `info` = `mac_cash` 10 列；不存在或不是本人的 `1002 获取失败`（不区分）。
 * **`get_config`** `info` 仅 `cash_status`/`cash_min`/`cash_ratio`。
 *
 * **偏离表**（接 Seckill 段 D66-D70）：
 *
 * - **D71**（类 1：配置列口径不同）：v10 `cash_min` 是**金额（元）**，v11 配置 `cash_min` 的单位是**积分数**（
 *   `config.cash` scope，站长在后台改的就是这个值）。`create` 按 v10 公式 `intval(money * cash_ratio)` 换成
 *   积分后交给 `apply()` 判下限；`get_config.cash_min` 输出换算成元（`cash_min / cash_ratio`），`1006` 文案里
 *   的下限同样用元。`cash_min` 恰为 `v10_cash_min * cash_ratio` 时，两边判定结果逐点一致（`money >= min` 等价
 *   `intval(money*ratio) >= min*ratio`）。**批次九（迁移 CLI legacy 配置）必须把 v10 `cash_min` 乘以
 *   `cash_ratio` 再写入 v11**，否则迁移后下限会变。另外 v10 落库的 `cash_money` 是会员填写的金额，本层同样
 *   按填写值落库（{@see CashService::apply()} 的 `$requestedMoney`），不按积分反算。
 * - **D72**（无偏离）：v10 提现只有「开关 / 下限 / 余额」三条规则，没有上限、倍数、手续费、每日次数，v11
 *   `CashService` 也没有，本层不新增。
 * - **D73**（已改回 v10，作者 2026-10-08 裁定）：`del` 逐字照 v10——对本人**任意状态**的记录物理删除，仅待审核的
 *   同时把冻结积分退回可用（{@see CashService::legacyDelete()}）。风险：会员可以自行抹掉已打款 / 已驳回的
 *   提现记录，资金不动，但站长的对账证据与审计线索被删；v11 原生 `POST /api/cash/{id}/cancel`（19U）
 *   则只允许撤销待审核并保留记录（状态 3）。建议：兼容入口改为「会员侧隐藏」而非删除。`get_list`/
 *   `get_detail` 不显示原生撤销产生的 `status=3` 记录（等价 v10 里已被删除）。
 * - **D74**（类 1：v11 状态机多一个取值）：v11 另有 `2` 已驳回（v10 靠管理员删除记录表达驳回并退款，v10 数据里
 *   没有 2）；`get_list`/`get_detail` 原样输出 0/1/2，`status` 筛选参数仍只接受 0/1（v10 校验器 `in:0,1`）；
 *   `cash_time_audit` 对应 `audited_at`，未审核为 `0`。迁移后 v10 数据只有 0/1，输出与 v10 一致。
 * - **D75**（类 1：v10 该分支同样不可达）：同 D61。
 * - **D76**（无偏离）：v10 `ceil()` 得 float，PHP `json_encode` 默认把 `1.0` 输出成 `1`，与 int 逐字节相同。
 * - **D77**（类 3 的收窄）：v10 `del` 退款用「读用户积分再写回」，与后台审核并发时会丢更新或重复入账；这里用
 *   条件更新 + 账本方法，同事务。非并发下结果与 v10 完全相同，只是把并发下的错误结果修掉。
 */
final class LegacyCashApiService extends AbstractLegacyApiService
{
    /** v10 `application/api/validate/Cash.php` 规则（保持定义顺序）。 */
    private const RULES = [
        'cash_id'         => 'require|number|between:1,9223372036854775807',
        'cash_money'      => 'require|float|gt:0',
        'cash_bank_name'  => 'require|max:60',
        'cash_bank_no'    => 'require|max:30',
        'cash_payee_name' => 'require|max:30',
        'page'            => 'number|between:1,9223372036854775807',
        'limit'           => 'number|between:1,100',
        'status'          => 'number|in:0,1',
        'ids'             => 'max:200',
    ];

    private const MESSAGES = [
        'cash_id.require'         => 'legacy/cash_id_require',
        'cash_money.require'      => 'legacy/cash_money_require',
        'cash_money.gt'           => 'legacy/cash_money_gt0',
        'cash_bank_name.require'  => 'legacy/cash_bank_name_require',
        'cash_bank_no.require'    => 'legacy/cash_bank_no_require',
        'cash_payee_name.require' => 'legacy/cash_payee_name_require',
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly CashService $cashService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'      => self::emptyIndex(),
            'get_list'   => $this->getList($request),
            'get_detail' => $this->getDetail($request),
            'create'     => $this->create($request),
            'del'        => $this->del($request),
            'get_config' => $this->getConfig(),
            default      => null,
        };
    }

    private function getList(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['page', 'limit', 'status'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $page   = max(1, self::intParam($params, 'page', 1));
        $limit  = max(1, min(100, self::intParam($params, 'limit', 20)));
        $status = isset($params['status']) && $params['status'] !== '' ? self::intParam($params, 'status', 0) : null;

        $result = $this->cashService->legacyListOwn($userId, $status, $page, $limit);

        return LegacyApiEnvelope::ok([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($result['total'] / $limit),
            'limit'     => $limit,
            'total'     => $result['total'],
            'list'      => array_map(static fn (array $row): array => self::cashRow($row) + ['user_name' => (string) $row['user_name']], $result['rows']),
        ], LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['cash_id'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $row = $this->cashService->legacyFindOwn($userId, self::intParam($params, 'cash_id', 0));
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        return LegacyApiEnvelope::ok(self::cashRow($row), LegacyLang::t('obtain_ok'));
    }

    private function create(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['cash_money', 'cash_bank_name', 'cash_bank_no', 'cash_payee_name'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        try {
            $this->cashService->applyByMoney(
                $userId,
                (float) self::strParam($params, 'cash_money', '0'),
                htmlspecialchars(urldecode(self::strParam($params, 'cash_bank_name'))),
                htmlspecialchars(urldecode(self::strParam($params, 'cash_bank_no'))),
                htmlspecialchars(urldecode(self::strParam($params, 'cash_payee_name'))),
            );
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CashDisabled              => LegacyApiEnvelope::fail(1005, LegacyLang::t('model/cash/not_open')),
                ErrorCode::CashAmountBelowMin        => LegacyApiEnvelope::fail(1006, LegacyLang::t('model/cash/min_money_err') . '：' . self::minMoneyText($this->cashService->legacyConfig())),
                ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1007, LegacyLang::t('model/cash/mush_money_err')),
                default                              => LegacyApiEnvelope::fail(1004, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    private function del(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['ids'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $ids = self::strParam($params, 'ids', '');
        $ids = htmlspecialchars(urldecode($ids));
        $all = $params['all'] ?? '';

        if (empty($ids) && $all != '1') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_ids_or_all_required'));
        }

        $targets = null;
        if ($all != '1') {
            $targets = array_values(array_filter(array_map('intval', explode(',', $ids))));
            if ($targets === []) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_ids_invalid'));
            }
        }

        $this->cashService->legacyDelete($userId, $targets);

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    private function getConfig(): Response
    {
        $cfg = $this->cashService->legacyConfig();

        return LegacyApiEnvelope::ok([
            'cash_status' => $cfg['status'] ? 1 : 0,
            'cash_min'    => self::minMoney($cfg),
            'cash_ratio'  => $cfg['ratio'],
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * @param array{status: bool, min_points: int|string, ratio: int} $cfg
     */
    private static function minMoney(array $cfg): float
    {
        if ($cfg['ratio'] <= 0) {
            return 0.0;
        }

        return YuanAmount::toCents($cfg['min_points']) / 100 / $cfg['ratio'];
    }

    /**
     * `1006` 文案后缀：提现下限折成元（v10 `cash_min` 原样拼接）。`index.php/user/cash` 同用。
     *
     * @param array{status: bool, min_points: int|string, ratio: int} $cfg
     */
    public static function minMoneyText(array $cfg): string
    {
        return (string) self::minMoney($cfg);
    }

    /**
     * v10 `mac_cash` 表行（install.sql 10 列，原列序）。
     *
     * @param array<string, mixed> $r
     *
     * @return array{cash_id: int, user_id: int, cash_status: int, cash_points: int, cash_money: string, cash_bank_name: string, cash_bank_no: string, cash_payee_name: string, cash_time: int, cash_time_audit: int}
     */
    private static function cashRow(array $r): array
    {
        return [
            'cash_id'         => (int) $r['id'],
            'user_id'         => (int) $r['user_id'],
            'cash_status'     => (int) $r['status'],
            'cash_points'     => (int) $r['points'],
            'cash_money'      => (string) $r['money'],
            'cash_bank_name'  => (string) $r['bank_name'],
            'cash_bank_no'    => (string) $r['bank_no'],
            'cash_payee_name' => (string) $r['payee_name'],
            'cash_time'       => LegacyContentRows::unixTs($r['created_at']),
            'cash_time_audit' => LegacyContentRows::unixTs($r['audited_at'] ?? null),
        ];
    }

    private function requireLogin(Request $request): int|Response
    {
        $userId = $this->support->currentUserId($request);

        return $userId > 0 ? $userId : LegacyApiEnvelope::fail(1401, LegacyLang::t('api/please_login_first'));
    }
}
