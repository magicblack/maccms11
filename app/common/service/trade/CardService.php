<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\social\SocialRateLimiter;
use app\common\service\user\AdminUserDisplay;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 充值卡密（阶段 11「会员变现」计划任务包 11C，v11 取舍 7）。
 *
 * - **哈希存储**：`card.password` 只存 `hash('sha256', $password)`
 *   （同 10B 验证码口径，列宽 `char(64)` 装满整条 sha256 十六进制哈希），
 *   生成时返回的明文口令**只在生成响应里出现这一次**，此后任何读取
 *   接口都不会、也不能还原明文。明文口令是 `randomToken(24)`——24 个
 *   十六进制字符 = 96 位熵（独立审核 11C 返工 P1-2 裁定：不改哈希算法，
 *   只把熵从 48 位提到 ≥96 位，抵御"库泄露后一个候选口令批量碰撞全部
 *   未使用卡哈希"的多目标离线爆破）。
 *    起另存一份密文 `encrypted_password`（{@see CardSecretCipher}，AES-256-GCM，密钥不在 `config`、不经后台），
 *   只用于商城 `card_mode=assign` 把卡过户给会员时交出口令（v10 兑换记录页一直能看到卡密）；核销仍只比对哈希，
 *   后台列表与导出仍不回显口令。
 * - **条件更新核销**：`UPDATE card SET use_status=1 ... WHERE no=? AND
 *   use_status=0`，受影响 0 行即"已被使用"（含并发下两个请求同时核销
 *   同一张卡的情形，只有一个能把 0 行改成受影响 1 行）。
 * - 卡号不存在与口令错误合并成同一个错误码 `card_invalid`，不给探测卡号
 *   留可乘之机（同登录失败不区分账号/密码的既定安全口径）；`redeem()`
 *   同时按 `user_id` 限频（`config.pay.card_redeem_rate_max`/
 *   `card_redeem_rate_window`，复用 `SocialRateLimiter`），堵住"错误码
 *   不泄露信息，但可以无限次在线枚举"这条路（独立审核 11C 返工 P2-3）。
 */
final class CardService
{
    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CardSecretCipher $cipher,
    ) {
    }

    /**
     * `no_charset=letter`/`number` 取值 -> 卡号候选字符集，见
     * `batchCreate()` 文档；`mixed`（默认，不传等价）不在这张表里，走
     * 原有 `randomToken()`，保持与本包之前**唯一实现**逐字节一致的默认
     * 行为，不因为新增可选参数而改变默认输出格式。
     */
    private const NO_CHARSETS = [
        'letter' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
        'number' => '0123456789',
    ];

    /**
     * `pwd_charset`-> [字符集, 长度]。长度按字符集取，使口令熵都
     * 不低于 96 位（独立审核 11C 返工 P1-2 裁定的安全属性，不因照 v10 的 8 位口令而降低）：letter 26^21 ≈ 2^98.7，
     * number 10^29 ≈ 2^96.3。`mixed`（默认，不传等价）不在表里，沿用 `randomToken(24)`（24 位大写十六进制 = 96 位），
     * 与本 issue 之前的默认输出逐字节同一算法。
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const PWD_CHARSETS = [
        'letter' => ['ABCDEFGHIJKLMNOPQRSTUVWXYZ', 21],
        'number' => ['0123456789', 29],
    ];

    /**
     * `POST /admin/cards/batch`：批量生成卡密，返回**仅此一次**的明文口令。
     *
     * `$noCharset`（阶段 19W「后台运营补齐（二）」计划新增，v10
     * `Card::info()` 的 `role_no` 单选照抄：mixing/letter/number 三档）
     * **只改变卡号 `no` 的候选字符集**。口令字符集由 `$pwdCharset`
     * 决定。`mixed`（默认，不传等价）沿用原有 `randomToken()`（大写十六
     * 进制），字符集表见 `NO_CHARSETS`。
     *
     * @return array<int, array{no: string, password: string, money: string, points: int}>
     */
    public function batchCreate(int $count, string $money, int $points, string $noCharset = 'mixed', string $pwdCharset = 'mixed'): array
    {
        $charset    = self::NO_CHARSETS[$noCharset]   ?? null;
        $pwdCharset = self::PWD_CHARSETS[$pwdCharset] ?? null;
        $now        = date('Y-m-d H:i:s');
        $cards      = [];

        for ($i = 0; $i < $count; $i++) {
            $no = $charset !== null ? self::randomCode($charset, 16) : self::randomToken(16);
            // 独立审核 11C 返工 P1-2 裁定：口令熵提到 ≥96 位（24 个十六进制
            // 字符 = 96 位），不改哈希算法（仍是 sha256——批量生成/单次核销
            // 都只做一次哈希，不是需要慢哈希的场景；熵不够才是真正的风险：
            // 库泄露后，未使用卡是"一个候选口令 × 全部未使用卡哈希"批量碰撞，
            // 12 字符=48 位在数据库量级下已经在离线爆破可及范围）。
            if ($pwdCharset === null) {
                $password = self::randomToken(24);
            } else {
                $password = self::randomCode($pwdCharset[0], $pwdCharset[1]);
                // v10 `mac_get_rndstr()`（`common.php:749-752`）：开头为 0 换成 1-9，导出到表格时不丢前导零
                // （只有 number 会以 0 开头；默认十六进制口令保持原算法不动）。
                if ($password[0] === '0') {
                    $password = (string) random_int(1, 9) . substr($password, 1);
                }
            }

            Db::name('card')->insert([
                'no'       => $no,
                'password' => hash('sha256', $password),
                // ：另存可解密的口令，商城 `card_mode=assign` 把这张卡过户给会员时要交出口令。
                'encrypted_password' => $this->cipher->encrypt($password),
                'money'              => $money,
                'points'             => $points,
                'use_status'         => 0,
                'sale_status'        => 0,
                'user_id'            => 0,
                'created_at'         => $now,
            ]);

            $cards[] = ['no' => $no, 'password' => $password, 'money' => $money, 'points' => $points];
        }

        return $cards;
    }

    /**
     * `POST /admin/cards/batch`（`format=csv`，阶段 19W 返工第 3 项，
     * 作者 2026-09-25 裁定）：把 `batchCreate()` 刚生成、仍带明文口令的
     * 结果格式化成 CSV——这是全流程里**唯一**一次能拿到明文口令的窗口
     * （`card.password` 只存哈希，见类文档「哈希存储」），此后任何接口
     * （含 `GET /admin/cards/export`）都读不到明文。列/转义写法照抄 v10
     * `Card::index()?export=1`：`no`/`password` 都用 `="..."` 包一层
     * （Excel CSV 惯用法，防止形似数字的字符串被自动转成科学计数法/
     * 丢前导 0）。首行说明文字不经 `lang()`，同 `exportCsv()` 既定写法
     * （CSV 文件内容不是后台界面文案，本仓库未把这类导出文件首行纳入
     * i18n 范围）。
     *
     * @param array<int, array{no: string, password: string, money: string, points: int}> $cards `batchCreate()` 的返回值
     */
    public static function formatBatchCsv(array $cards): string
    {
        $lines   = [];
        $lines[] = '卡号导入格式：卡号,口令,面值,积分（本文件含明文口令，仅本次生成响应可下载一次，此后任何接口都读不到明文，请妥善保存）';
        foreach ($cards as $card) {
            $lines[] = '="' . $card['no'] . '",="' . $card['password'] . '",' . $card['money'] . ',' . $card['points'];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * `POST /api/trade/cards/redeem`：核销卡密并把面值积分记入台账。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException card_invalid / card_already_used / too_many_requests
     */
    public function redeem(int $userId, string $no, string $password): array
    {
        // 独立审核 11C 返工 P2-3：`card_invalid` 合并了"卡号不存在"与"口令
        // 错误"两种情形（防探测卡号），但如果不限频，同一账号可以无限次
        // 在线枚举卡密——按 `user_id` 限频（不是按来源 IP，换 IP 不该绕开）。
        $cfg = $this->configService->get('pay');
        $this->rateLimiter->assert('card_redeem', (string) $userId, (int) $cfg['card_redeem_rate_max'], (int) $cfg['card_redeem_rate_window']);

        // 大小写：v10 按库的不区分大小写排序规则比对卡号和口令，手输小写也能核销。卡号列同样是 `_ci` 排序规则，
        // 查询本身就不分大小写；口令存的是哈希，只能比对两次——先按原样（迁移来的 v10 卡可能就是小写口令），再按大写
        // （v11 各字符集与 v10 `mac_get_rndstr()` 只出大写字母和数字）。只按「十六进制形状」才转大写会漏掉 `letter` 字符集的卡。
        $no       = trim($no);
        $password = trim($password);

        /** @var array<string, mixed>|null $card */
        $card = Db::name('card')->where('no', $no)->find();

        $stored = $card === null ? '' : (string) $card['password'];
        if ($card === null || !(hash_equals($stored, hash('sha256', $password)) || hash_equals($stored, hash('sha256', strtoupper($password))))) {
            throw new ApiException(ErrorCode::CardInvalid);
        }
        // 后续核销与台账幂等键用库里的卡号，不随输入的大小写变化
        $no = (string) $card['no'];

        if ((int) $card['use_status'] === 1) {
            throw new ApiException(ErrorCode::CardAlreadyUsed);
        }

        $points = (int) $card['points'];

        Db::transaction(function () use ($userId, $no, $points): void {
            $affected = Db::name('card')
                ->where('no', $no)
                ->where('use_status', 0)
                // ：照 v10 `Card::useData()` 核销时同时置已售出（`card_sale_status=1`），后台不再出现「未售出但已使用」。
                ->update(['use_status' => 1, 'sale_status' => 1, 'user_id' => $userId, 'used_at' => date('Y-m-d H:i:s')]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::CardAlreadyUsed);
            }

            if ($points > 0) {
                $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::CARD_REDEEM,
                    'card:' . $no,
                    $points,
                    $no,
                    '卡密充值',
                );
            }
        });

        return ['no' => $no, 'points' => $points];
    }

    /**
     * `GET /admin/cards`：卡密列表，不回显口令哈希（无实际用途，回显只会
     * 徒增泄露面）。阶段 18R「列表筛选参数与批量操作」计划新增
     * `sale_status`/`use_status`/`wd` 筛选，阶段 19W「后台运营补齐
     * （二）」计划补 `time`，写法照抄
     * `PaymentAdminService::adminListOrders()`。
     *
     * `user_id` 筛选（阶段 19U「前台会员中心」计划新增）：`AdminCardListValidate`
     * 允许键集合里没有它，后台入口不会传，行为不变；专供
     * {@see self::listOwn()} 复用同一份查询，不新起一份重复逻辑。
     *
     * @param array<string, mixed> $filters 已经过 `CardListValidate` 校验（或 {@see self::listOwn()} 传入的 `user_id`）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('card');
        self::applyFilter($builder, $filters);

        $total = (clone $builder)->count();
        $rows  = $builder->field(['id', 'no', 'money', 'points', 'use_status', 'sale_status', 'user_id', 'used_at', 'created_at'])
            ->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => $rows, 'total' => $total];
    }

    /**
     * `GET /admin/cards`：同 {@see self::list()}，另带使用者名字（，v10 `admin/view_new/card/index.html:72` 的
     * `{$vo.user.user_name}`；v11 统一昵称优先）。未使用的卡 `user_id=0`，名字为空串。
     *
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $result = $this->list($filters, $page, $perPage);

        return ['items' => AdminUserDisplay::attach($result['items'], 'user_id', 'user_name'), 'total' => $result['total']];
    }

    /**
     * `GET /admin/cards/export`（阶段 19W「后台运营补齐（二）」计划）：
     * 与 `list()` 同一套筛选，不分页，导出全部命中行。CSV 列**只有**
     * `no`/`money`/`points`/`created_at`——v10 的导出还含 `card_pwd`
     * 明文列，但 v11 `card.password` 只存哈希（见类文档「哈希存储」），
     * 明文口令只在生成响应里出现一次、之后任何接口都读不到，导出自然
     * 也不能读到，这是与 v10 的刻意偏离（写进计划文档「偏离」小节）。
     * 首行沿用 v10 的说明行，`no` 用 `="..."` 包一层（Excel CSV 惯用法，
     * 防止形似数字的卡号被自动转成科学计数法/丢前导 0），照抄 v10
     * `Card::index()` 的导出写法。
     *
     * @param array<string, mixed> $filters 已经过 `CardListValidate` 校验
     */
    public function exportCsv(array $filters): string
    {
        $builder = Db::name('card');
        self::applyFilter($builder, $filters);

        $rows = $builder->field(['no', 'money', 'points', 'created_at'])
            ->order('id', 'desc')->select()->toArray();

        $lines   = [];
        $lines[] = '卡号导入格式：卡号,面值,积分,生成时间（本文件不含口令，明文口令只在生成时返回一次）';
        foreach ($rows as $row) {
            $lines[] = '="' . $row['no'] . '",' . $row['money'] . ',' . $row['points'] . ',' . $row['created_at'];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * `DELETE /admin/cards`（`ids` 形态，阶段 19W「后台运营补齐（二）」
     * 计划）：按 id 批量物理删除，不存在的 id 忽略，只返回实际影响的
     * 行数。写法照抄 `LinkService::deleteMany()`。`all=true` 全量删除
     * 走 `deleteAll()`，两者是 `Card::destroyBatch()` 里互斥的两条分支，
     * 见该方法类文档。
     *
     * @param array<int, int> $ids
     */
    public function deleteMany(array $ids): int
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
        if ($uniqueIds === []) {
            return 0;
        }

        /** @var array<int, int> $existingIds */
        $existingIds = array_map('intval', Db::name('card')->whereIn('id', $uniqueIds)->column('id'));
        if ($existingIds === []) {
            return 0;
        }

        Db::name('card')->whereIn('id', $existingIds)->delete();

        return count($existingIds);
    }

    /**
     * `DELETE /admin/cards`（`all=true`，阶段 19W 返工第 1 项）：照抄
     * v10 `Card::del()` 的 `all=1` 分支——`card_id > 0` 无条件匹配整张
     * 表，不看当前列表筛选条件（`sale_status`/`use_status`/`time`/`wd`
     * 均不生效），也不区分已售（`sale_status=1`）/已用
     * （`use_status=1`）的卡，一律删除，同 v10 源码实际范围（v10 前端
     * "清空数据" 按钮传的 `ids=1` 只是绕过 `!empty($ids)` 校验的占位符，
     * 真正生效的删除条件只有 `all=1` 这一支，v10 源码只读参考，路径不
     * 写入仓库）。危险操作的确认字段（`confirm`）与审计日志由调用方
     * `Card::destroyBatch()` 负责，本方法本身不重复校验。
     */
    public function deleteAll(): int
    {
        return Db::name('card')->where('id', '>', 0)->delete();
    }

    /**
     * `list()`/`exportCsv()` 共用的筛选构建，直接在 `$builder` 上追加
     * where 条件（同 `VodService::applyFilter()` 等既定写法，不返回新
     * 对象）。
     *
     * @param array<string, mixed> $filters
     */
    private static function applyFilter(BaseQuery $builder, array $filters): void
    {
        if (array_key_exists('sale_status', $filters)) {
            $builder->where('sale_status', (int) $filters['sale_status']);
        }
        if (array_key_exists('use_status', $filters)) {
            $builder->where('use_status', (int) $filters['use_status']);
        }
        if (array_key_exists('time', $filters)) {
            $builder->where('created_at', '>=', self::timeThreshold((string) $filters['time']));
        }
        if (array_key_exists('wd', $filters) && (string) $filters['wd'] !== '') {
            $builder->whereLike('no', '%' . self::escapeLike((string) $filters['wd']) . '%');
        }
        if (array_key_exists('user_id', $filters)) {
            $builder->where('user_id', (int) $filters['user_id']);
        }
    }

    /**
     * `time` 筛选枚举 -> 阈值时间点，语义照抄 v10 `Card::index()`
     * 的 `time` 下拉（见 `CardListValidate` 类文档）。
     */
    private static function timeThreshold(string $time): string
    {
        if ($time === 'latest') {
            // `max()` 第二参数默认 `$force=true` 会把结果强转成数字类型
            // （`think-orm` AggregateQuery::max()），对 DATETIME 列取
            // 数字转换毫无意义（实测直接抛 TypeError：Return value must
            // be of type string, float returned）——传 `false` 关掉强转，
            // 拿原始字符串。
            /** @var string|null $max */
            $max = Db::name('card')->max('created_at', false);

            // 表为空时任何真实 created_at 都不可能满足，用一个未来时刻
            // 确保筛选结果为空集，而不是误判成"不限"。
            return $max ?? '9999-12-31 23:59:59';
        }

        $days = match ($time) {
            'today' => 0,
            'week'  => 7,
            'month' => 30,
            default => 0,
        };

        return date('Y-m-d 00:00:00', strtotime('-' . $days . ' day'));
    }

    /**
     * 会员中心「我的卡密记录」（阶段 19「运维支撑与合规收尾」计划任务包
     * 19U 顺手补， P2-14——
     * `list()` 本身早已支持按 `user_id` 过滤，缺的只是前台入口）：本人
     * 已核销的卡密记录（`user_id` 恒等于当前会员，未核销的卡密
     * `user_id=0` 不属于任何人，天然不会出现在这里）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listOwn(int $userId, int $page, int $perPage): array
    {
        return $this->list(['user_id' => $userId], $page, $perPage);
    }

    /**
     * v10 兼容入口（`api.php/payment/get_cards`）专用：本人已核销的卡密**原始行**（`id` 倒序）。`password` 是 `encrypted_password`
     * 解密后的口令；没有密文的卡（本列出现前生成的）为空串。
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function legacyListOwn(int $userId, int $page, int $limit): array
    {
        $builder = Db::name('card')->where('user_id', $userId)->where('use_status', 1);

        $total = (clone $builder)->count();
        $rows  = $builder->field(['id', 'no', 'encrypted_password', 'money', 'points', 'use_status', 'sale_status', 'user_id', 'used_at', 'created_at'])
            ->order('id', 'desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) {
            $row['password'] = $this->cipher->decrypt((string) ($row['encrypted_password'] ?? ''));
            unset($row['encrypted_password']);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句），同 `AdminUserService::escapeLike()`。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * `no_charset=letter`/`number` 专用：从固定候选字符集里等概率取
     * `$length` 个字符拼接。用 `random_int()`（CSPRNG）而不是 v10
     * `mt_rand()`——卡号本身不是密钥（真正的密钥是 `password`），但
     * 本类其余随机数全走 CSPRNG，没有理由单独给这条留一个更弱的实现。
     */
    public static function randomCode(string $charset, int $length): string
    {
        $max  = strlen($charset) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $charset[random_int(0, $max)];
        }

        return $code;
    }

    private static function randomToken(int $length): string
    {
        return strtoupper(substr(bin2hex(random_bytes(max(1, (int) ceil($length / 2)))), 0, $length));
    }
}
