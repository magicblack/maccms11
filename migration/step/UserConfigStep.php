<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `user`、`gbook`、`comment` 段 → v11 `user`、`invite`、`gbook`、`comment` scope
 * 。不迁的话升级后注册开关、注册积分、扣费口径、分佣比例、留言与评论的审核和登录要求全部回到出厂值。
 *
 * **逐键映射**（v10 值一律是字符串；换算口径取自 v10 读取点的比较方式）：
 *
 * | v10 键 | v11 键 | 换算 | v10 读取点 |
 * |---|---|---|---|
 * | `user.status` | `user.status` | `== 0` 为关，其余为开 | `common/model/User.php:219,539`、`All.php:1075` |
 * | `user.reg_open` | `user.reg_open` | `== 0` 为关 | `User.php:219` |
 * | `user.reg_status` | `user.reg_status` | `intval() != 0` 为开（v10 直接写进 `user_status`） | `User.php:269,582` |
 * | `user.reg_phone_sms` / `reg_email_sms` | 同名 | `== '1'` 为开 | `User.php:277,296` |
 * | `user.reg_verify` / `login_verify` | 同名 | `== 1` 为开 | `User.php:225,678` |
 * | `user.reg_points` | `user.reg_points` | 整数，≥ 0 | `User.php:268,581`（`intval`） |
 * | `user.reg_num` | `user.reg_num` | 整数；v10 只在 `> 0` 时限制，负数写 0 | `User.php:254,560` |
 * | `user.trysee` | `user.trysee` | 整数（分钟），0–1440；v10 只在 `> 0` 时试看，负数写 0 | `All.php:738`、`All.php:1091` |
 * | `user.vod_points_type` / `art_points_type` | 同名 | `== '1'` 为开 | `All.php:749,785`、`index/User.php:190,203` |
 * | `user.portrait_status` | `user.portrait_status` | `== 0` 为关 | `index/User.php:536` |
 * | `user.portrait_size` | `user.portrait_size` | 原样字符串 | `Upload.php:195`（`explode('x', …)`） |
 * | `user.filter_words` | `user.filter_words` | 逗号切开，去掉空项 | `User.php:244-246,549`（`explode(',')`） |
 * | `user.invite_reg_points` | `invite.invite_reg_points` | 整数；v10 只在 `> 0` 时奖励，负数写 0 | `User.php:350,617` |
 * | `user.invite_visit_points` | `invite.invite_visit_points` | 整数，≥ 0 | `User.php:1511`（`intval`） |
 * | `user.invite_visit_num` | `invite.invite_visit_daily_limit` | 整数；v10 `empty()` 时按 1，0 写 1 | `User.php:1486-1489` |
 * | `user.reward_status` | `invite.reward_status` | `== '1'` 为开 | `User.php:1537` |
 * | `user.reward_ratio` / `_2` / `_3` | `invite.reward_ratio` / `_2` / `_3` | 整数百分比 0–100（不换算成小数）；v10 `floor(fee / 100 * ratio)`、`<= 0` 不发，负数写 0 | `User.php:1544-1550` |
 * | `user.email_white_hosts` / `email_black_hosts` | 同名 | 换行当逗号、逗号切开、逐项 `trim`、去空项、去重（v10 存的是一段文本，v11 是字符串数组） | `common/validate/User.php:27-56` |
 * | `user.manga_points_type` | `user.manga_points_type` | `== '1'` 为开（整部计价） | `common.php:4215`、`index/User.php:177` |
 * | `user.invite_reward_status` | `invite.milestone_status` | `empty()` 为关，其余为开 | `User.php:1649` |
 * | `user.invite_reward`（数组） | `invite.milestone_tiers`（JSON） | 见 {@see self::milestoneTiers()} | `User.php:1653-1735` |
 * | `gbook.status` / `comment.status` | 同名 | `== 0` 为关 | `index/Gbook.php:11`、`index/Comment.php:12` |
 * | `gbook.audit` / `comment.audit` | 同名 | `== 1` 为开 | `index/Gbook.php:93`、`index/Comment.php:118`、`api/Comment.php:169` |
 * | `gbook.login` / `comment.login` | 同名 | `== 1` 为开 | `index/Gbook.php:53`、`index/Comment.php:76`、`api/Comment.php:149` |
 * | `gbook.verify` / `comment.verify` | 同名 | `== 1` 为开 | `index/Gbook.php:47`、`index/Comment.php:70` |
 * | `gbook.timespan` / `comment.timespan` | 同名 | 整数秒，0–86400；负数写 0（v10 cookie 立即过期，等于不限） | `index/Gbook.php:105`、`index/Comment.php:148` |
 *
 * 「`== 0` 为关」「`== 1` 为开」按 PHP 8 的比较语义：数字串按数值比，非数字串既不等于 0 也不等于 1。
 *
 * **不迁**：`user.cash_*` 已由 `LegacyConfigStep` 迁移；`gbook.pagesize`、`comment.pagesize` 是 v10 死键（只在后台表单回显，
 * 前台与 API 没有读取点，v10 分页条数与它无关），迁过来反而会改变 v11 的分页，所以保持 v11 出厂值。
 *
 * **值不合法**：整数键不是整数串时，或超出 v11 范围且 v10 运行时也没有可等价的钳制规则（如注册送负积分、分佣比例超过 100、
 * 发帖间隔为 0：v10 的 cookie 有效期为 0 表示「关闭浏览器前都不能再发」，v11 表达不了），该键不写、保留出厂值，报 warn；
 * 按上表规则换算过的值照写，报 warn（`user_config_adjusted`）。v10 段里没有的键不写。
 *
 * 以 v10 为准覆盖（v11 尚未发布，作者 2026-10-08）。文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。
 * 写入经 `ConfigService::update()`（含校验与缓存失效），一个 scope 一次；校验失败时逐键重写，只跳过不合法的键。幂等。
 */
final class UserConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v10 键（段.键）=> v11 键（scope.键）。 */
    public const KEY_MAP = [
        'user.status'               => 'user.status',
        'user.reg_open'             => 'user.reg_open',
        'user.reg_status'           => 'user.reg_status',
        'user.reg_phone_sms'        => 'user.reg_phone_sms',
        'user.reg_email_sms'        => 'user.reg_email_sms',
        'user.reg_verify'           => 'user.reg_verify',
        'user.login_verify'         => 'user.login_verify',
        'user.reg_points'           => 'user.reg_points',
        'user.reg_num'              => 'user.reg_num',
        'user.trysee'               => 'user.trysee',
        'user.vod_points_type'      => 'user.vod_points_type',
        'user.art_points_type'      => 'user.art_points_type',
        'user.portrait_status'      => 'user.portrait_status',
        'user.portrait_size'        => 'user.portrait_size',
        'user.filter_words'         => 'user.filter_words',
        'user.invite_reg_points'    => 'invite.invite_reg_points',
        'user.invite_visit_points'  => 'invite.invite_visit_points',
        'user.invite_visit_num'     => 'invite.invite_visit_daily_limit',
        'user.reward_status'        => 'invite.reward_status',
        'user.reward_ratio'         => 'invite.reward_ratio',
        'user.reward_ratio_2'       => 'invite.reward_ratio_2',
        'user.reward_ratio_3'       => 'invite.reward_ratio_3',
        'user.email_white_hosts'    => 'user.email_white_hosts',
        'user.email_black_hosts'    => 'user.email_black_hosts',
        'user.manga_points_type'    => 'user.manga_points_type',
        'user.invite_reward_status' => 'invite.milestone_status',
        'gbook.status'              => 'gbook.status',
        'gbook.audit'               => 'gbook.audit',
        'gbook.login'               => 'gbook.login',
        'gbook.verify'              => 'gbook.verify',
        'gbook.timespan'            => 'gbook.timespan',
        'comment.status'            => 'comment.status',
        'comment.audit'             => 'comment.audit',
        'comment.login'             => 'comment.login',
        'comment.verify'            => 'comment.verify',
        'comment.timespan'          => 'comment.timespan',
    ];

    /** `== 0` 为关的布尔键。 */
    private const OFF_WHEN_ZERO = ['user.status', 'user.reg_open', 'user.portrait_status', 'gbook.status', 'comment.status'];

    /**
     * 整数键 => [可写入的最小值, 最大值（null 不限）, 负数在 v10 运行时的等价值（null 表示 v11 表达不了）]。
     * 发帖间隔的最小值取 1：v10 写 0 时 cookie 有效期为 0（会话 cookie，关闭浏览器前都不能再发），v11 的 0 是「不限」，不等价。
     *
     * @var array<string, array{0: int, 1: int|null, 2: int|null}>
     */
    private const INT_KEYS = [
        'user.reg_points'          => [0, null, null],
        'user.reg_num'             => [0, null, 0],
        'user.trysee'              => [0, 1440, 0],
        'user.invite_reg_points'   => [0, null, 0],
        'user.invite_visit_points' => [0, null, null],
        'user.invite_visit_num'    => [1, null, null],
        'user.reward_ratio'        => [0, 100, 0],
        'user.reward_ratio_2'      => [0, 100, 0],
        'user.reward_ratio_3'      => [0, 100, 0],
        'gbook.timespan'           => [1, 86400, 0],
        'comment.timespan'         => [1, 86400, 0],
    ];

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'user_config';
    }

    public function precheck(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans !== null) {
            $report->info($this->name(), ReportCode::USER_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 scope：' . implode(',', array_keys($plans)) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans === null) {
            return;
        }

        foreach ($plans as $scope => $values) {
            $written = $this->write($scope, $values, $report);
            $report->info($this->name(), ReportCode::USER_CONFIG_MIGRATED, self::CONFIG_FILE, $scope, "已写入 {$scope} 的键：" . implode(',', $written));
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string> 实际写入的键
     */
    private function write(string $scope, array $values, Report $report): array
    {
        try {
            $this->configService->update($scope, $values, true);

            return array_keys($values);
        } catch (ApiException) {
        }

        $written = [];
        foreach ($values as $key => $value) {
            try {
                $this->configService->update($scope, [$key => $value], true);
                $written[] = $key;
            } catch (ApiException) {
                $report->warn($this->name(), ReportCode::USER_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "{$scope}.{$key}", "v10 值不符合 v11 {$scope}.{$key} 的要求，未写入，保留出厂值；请在后台重填");
            }
        }

        return $written;
    }

    /**
     * @return array<string, array<string, mixed>>|null scope => 要写入的键值；null 表示什么都不写（已写报告）
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::USER_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无会员、留言、评论配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $plans = [];
        foreach (self::KEY_MAP as $v10Key => $target) {
            [$group, $field] = explode('.', $v10Key, 2);
            if (!is_array($raw[$group] ?? null) || !array_key_exists($field, $raw[$group])) {
                continue;
            }
            $value = $raw[$group][$field];
            if (!is_scalar($value)) {
                $report->warn($this->name(), ReportCode::USER_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, "v10 {$v10Key} 不是标量，未写入，保留出厂值");

                continue;
            }

            $converted = $this->convert($v10Key, $target, $value, $report);
            if ($converted !== null) {
                [$scope, $key]       = explode('.', $target, 2);
                $plans[$scope][$key] = $converted;
            }
        }

        if (is_array($raw['user'] ?? null) && array_key_exists('invite_reward', $raw['user'])) {
            $tiers = $this->milestoneTiers($raw['user']['invite_reward'], $report);
            if ($tiers !== null) {
                $plans['invite']['milestone_tiers'] = $tiers;
            }
        }

        if ($plans === []) {
            $report->info($this->name(), ReportCode::USER_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 user、gbook、comment 段，保持出厂值');

            return null;
        }

        return $plans;
    }

    /**
     * 按上面的映射表换算；返回 null 表示该键不写（已写报告）。
     *
     * @return bool|int|string|list<string>|null
     */
    private function convert(string $v10Key, string $target, bool|float|int|string $value, Report $report): bool|int|string|array|null
    {
        // v10 用 `==` 与数字比较：数字串按数值比，非数字串既不等于 0 也不等于 1（PHP 8）。
        $number = is_bool($value) ? (float) $value : (is_numeric($value) ? (float) $value : null);

        if (in_array($v10Key, self::OFF_WHEN_ZERO, true)) {
            return $number !== 0.0;
        }
        if ($v10Key === 'user.reg_status') {
            return (int) $value !== 0;
        }
        if ($v10Key === 'user.portrait_size') {
            return (string) $value;
        }
        if ($v10Key === 'user.invite_reward_status') {
            // v10 `if (empty($config['invite_reward_status'])) return;`
            return !empty($value);
        }
        if ($v10Key === 'user.email_white_hosts' || $v10Key === 'user.email_black_hosts') {
            // v10 `formatEmailHostSets()`：`explode(',', str_replace("\n", ',', $config))`，逐项 trim、跳过空项，按集合去重。
            $hosts = array_map('trim', explode(',', str_replace("\n", ',', (string) $value)));

            return array_values(array_unique(array_filter($hosts, static fn (string $host): bool => $host !== '')));
        }
        if ($v10Key === 'user.filter_words') {
            return array_values(array_filter(explode(',', (string) $value), static fn (string $word): bool => $word !== ''));
        }
        if (isset(self::INT_KEYS[$v10Key])) {
            return $this->convertInt($v10Key, $target, (string) $value, $report);
        }

        // 其余都是 `== 1`（或 `== '1'`）为开的布尔键。
        return $number === 1.0;
    }

    /**
     * v10 `user.invite_reward`（后台 `System.php:442-453` 存成 `[人数 => [group_id, long, points]]`）→ v11 `milestone_tiers` JSON。
     * 逐档照 v10 `processInviteReward()` 的发放口径：
     * - 人数 `intval() > 0` 才算一档（`User.php:1660`）；
     * - 提权只在 `group_id >= 2` 且 `long` 是 day/week/month/year 之一时发生（`:1695-1698`），否则该档只发积分——v11 用
     *   `group_id = 0` 表达「不提权」，`duration` 此时不被读取，写 `month` 占位；
     * - 积分只在 `> 0` 时发（`:1724`），负数写 0。
     * 返回 null 表示该键不写（已写报告）；没有任何有效档位时写 `[]`（v10 同样不发放）。
     */
    private function milestoneTiers(mixed $value, Report $report): ?string
    {
        $target = 'invite.milestone_tiers';
        if (!is_array($value)) {
            if ($value === '' || $value === null) {
                return '[]';
            }
            $report->warn($this->name(), ReportCode::USER_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, 'v10 user.invite_reward 不是数组，未写入，保留出厂值');

            return null;
        }

        $tiers = [];
        foreach ($value as $count => $reward) {
            $count = (int) $count;
            if ($count <= 0) {
                continue;
            }
            if (!is_array($reward)) {
                $report->warn($this->name(), ReportCode::USER_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, "v10 user.invite_reward 的 {$count} 人档不是数组，v10 运行时读不出奖励，跳过该档");

                continue;
            }

            $groupId  = (int) ($reward['group_id'] ?? 0);
            $duration = is_string($reward['long'] ?? null) ? $reward['long'] : '';
            $points   = max(0, (int) ($reward['points'] ?? 0));
            $upgrade  = $groupId >= 2 && in_array($duration, ['day', 'week', 'month', 'year'], true);
            if ($groupId > 0 && !$upgrade) {
                $report->warn($this->name(), ReportCode::USER_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, "v10 user.invite_reward 的 {$count} 人档 group_id={$groupId}、long={$duration}，v10 运行时不提权，写成只发积分");
            }

            $tiers[$count] = [
                'count'    => $count,
                'group_id' => $upgrade ? $groupId : 0,
                'duration' => $upgrade ? $duration : 'month',
                'points'   => $points,
            ];
        }
        ksort($tiers);

        return (string) json_encode(array_values($tiers), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function convertInt(string $v10Key, string $target, string $value, Report $report): ?int
    {
        if (preg_match('/^\s*-?\d{1,9}\s*$/', $value) !== 1) {
            $report->warn($this->name(), ReportCode::USER_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, "v10 {$v10Key} 不是整数，未写入，保留出厂值");

            return null;
        }

        [$min, $max, $belowMin] = self::INT_KEYS[$v10Key];
        $int                    = (int) $value;
        if ($v10Key === 'user.invite_visit_num' && $int === 0) {
            // v10 `if (empty($max_cc)) $max_cc = 1;`
            $report->warn($this->name(), ReportCode::USER_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, "v10 {$v10Key} 为 0，v10 运行时按 1 计，写入 1");

            return 1;
        }
        if ($int < 0 && $belowMin !== null) {
            $report->warn($this->name(), ReportCode::USER_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, "v10 {$v10Key} 为负数 {$int}，v10 运行时与 {$belowMin} 等价，写入 {$belowMin}");

            return $belowMin;
        }
        if ($int < $min || ($max !== null && $int > $max)) {
            $report->warn($this->name(), ReportCode::USER_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, "v10 {$v10Key} 为 {$int}，超出 v11 范围且 v11 表达不了 v10 的效果，未写入，保留出厂值");

            return null;
        }

        return $int;
    }
}
