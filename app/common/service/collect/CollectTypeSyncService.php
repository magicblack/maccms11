<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\TypeMatchService;
use app\common\service\TypeService;
use app\common\util\FormatCharGuard;
use app\common\util\Pinyin;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 采集分类「一键同步分类」与「自动绑定」（v10 `ResourceHub::syncTypes()`/
 * `autoBind()`/`autoBindSilent()` 的 v11 对应物，详见
 * ）。
 *
 * 与 v10 的差异都登记在计划文档的偏离表里，这里只列代码里能看到的几处：
 * - 本站候选分类与「已存在」判定限定与资源站相同的 `mid`（`bindMany()` 强制
 *   绑定目标 `mid` 与资源站一致，跨 `mid` 绑定必被拒）；
 * - 新建分类走 `TypeService::create()`（`en` 唯一、缓存域 bump 都在里面），
 *   `en` 重名时追加数字后缀；
 * - 绑定写 `collect.binding` 列（行级事务），不是 v10 的全局 `extra/bind.php`。
 */
final class CollectTypeSyncService
{
    /** v10 `mb_strlen($name) > 30` 的名称长度上限。 */
    public const NAME_MAX_LENGTH = 30;

    private const EN_MAX_LENGTH      = 60;
    private const EN_SUFFIX_ATTEMPTS = 50;

    public function __construct(
        private readonly CollectService $collectService,
        private readonly CollectSourceClient $sourceClient,
        private readonly TypeService $typeService,
        private readonly TypeMatchService $typeMatchService,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 一键同步分类：把远端分类名（或调用方给的 `$names`）按 v10 `syncTypes` 语义建到本站。
     *
     * @param array<int, string>|null $names 只同步这些名称；null 表示服务端自己拉远端全部分类
     * @param int                     $pid   新建分类的父分类 id（0=顶级）
     *
     * @return array{added: int, skipped: int, message: string}
     */
    public function syncTypes(int $collectId, ?array $names, int $pid): array
    {
        $collect = $this->collectService->findRaw($collectId);
        $mid     = (int) $collect['mid'];
        if ($mid === 9) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // v11 分类树最多两级（`TypeService::assertParentValid()`）：父分类必须是同 mid 的顶级分类。
        // 在拉远端、建分类之前先验，避免批量中途才失败。
        if ($pid !== 0) {
            $parent = Db::name('type')->where('id', $pid)->field(['pid', 'mid'])->find();
            if ($parent === null || (int) $parent['pid'] !== 0 || (int) $parent['mid'] !== $mid) {
                throw new ApiException(ErrorCode::TypeParentInvalid);
            }
        }

        if ($names === null) {
            $remote = $this->fetchRemote($collect);
            if ($remote === []) {
                throw new ApiException(ErrorCode::CollectNoRemoteTypes);
            }
            $names = array_values($remote);
        }

        // 已存在判定：同 mid 下名称精确相等；新建的随即并入，同批重名第二次出现即算跳过。
        $existing = [];
        foreach (Db::name('type')->where('mid', $mid)->column('id', 'name') as $name => $id) {
            $existing[(string) $name] = (int) $id;
        }

        $added   = 0;
        $skipped = 0;
        foreach ($names as $raw) {
            $name = $this->sanitizeName($raw);
            if ($name === null) {
                continue;
            }

            if (isset($existing[$name])) {
                $skipped++;

                continue;
            }

            $existing[$name] = $this->createType($name, $mid, $pid);
            $added++;
        }

        return [
            'added'   => $added,
            'skipped' => $skipped,
            'message' => (string) lang('collect.sync_types_ok', ['added' => $added, 'skipped' => $skipped]),
        ];
    }

    /**
     * 自动绑定：对未绑定的远端分类依次做 精确 -> 自定义规则 -> 模糊 三级匹配，
     * 已绑定的一律不覆盖（照 v10 `autoBind`）。
     *
     * @return array{bound: int, total: int, message: string}
     */
    public function autoBind(int $collectId): array
    {
        $collect = $this->collectService->findRaw($collectId);
        if ((int) $collect['mid'] === 9) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $remote = $this->fetchRemote($collect);
        if ($remote === []) {
            throw new ApiException(ErrorCode::CollectNoRemoteTypes);
        }

        $result = $this->matchUnbound($collect, $remote, true);
        $this->collectService->bindMissing($collectId, $result['new']);

        return [
            'bound'   => $result['bound'],
            'total'   => count($remote),
            'message' => (string) lang('collect.auto_bind_ok', ['bound' => $result['bound'], 'total' => count($remote)]),
        ];
    }

    /**
     * 采集前静默自动绑定（v10 `autoBindSilent`：只做 精确 + 模糊，不含自定义规则）。
     * 任何失败都不外抛（不阻塞采集），只记日志——日志只写异常类名，
     * 异常 message 可能带资源站 URL/appkey，不写。
     */
    public function autoBindSilently(int $collectId): void
    {
        try {
            $collect = $this->collectService->findRaw($collectId);
            if ((int) $collect['mid'] === 9) {
                return;
            }
            $remote = $this->fetchRemote($collect);
            if ($remote === []) {
                return;
            }

            $result = $this->matchUnbound($collect, $remote, false);
            $this->collectService->bindMissing($collectId, $result['new']);
        } catch (Throwable $e) {
            Log::record(sprintf('采集前静默自动绑定失败已忽略 collect_id=%d：%s', $collectId, $e::class), 'warning');
        }
    }

    /**
     * @param array<string, mixed>                        $collect
     * @param array<string, string>                       $remote 远端分类 id => 名称
     *
     * @return array{new: array<string, int>, bound: int}
     */
    private function matchUnbound(array $collect, array $remote, bool $useCustomRules): array
    {
        $mid = (int) $collect['mid'];

        // 本站候选分类（同 mid）：名称 -> id 表按 v10 的写法后出现者覆盖先出现者；
        // 模糊匹配按 id 升序取最先命中。
        $localList = [];
        $localMap  = [];
        foreach (Db::name('type')->where('mid', $mid)->order('id', 'asc')->field(['id', 'name'])->select()->toArray() as $row) {
            $localList[]                     = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            $localMap[(string) $row['name']] = (int) $row['id'];
        }

        $customRules = $useCustomRules ? $this->customRules() : [];
        $binding     = (array) json_decode((string) $collect['binding'], true);

        $new   = [];
        $bound = 0;
        foreach ($remote as $remoteId => $remoteName) {
            $remoteId = (string) $remoteId;

            if ((int) ($binding[$remoteId] ?? 0) > 0) {
                $bound++;

                continue;
            }

            // 1. 精确匹配
            if (isset($localMap[$remoteName])) {
                $new[$remoteId] = $localMap[$remoteName];
                $bound++;

                continue;
            }

            // 2. 自定义规则（`本站名=远端名`）
            if (isset($customRules[$remoteName]) && isset($localMap[$customRules[$remoteName]])) {
                $new[$remoteId] = $localMap[$customRules[$remoteName]];
                $bound++;

                continue;
            }

            // 3. 模糊匹配
            $matched = $this->typeMatchService->fuzzyMatch($remoteName, $localList);
            if ($matched > 0) {
                $new[$remoteId] = $matched;
                $bound++;
            }
        }

        return ['new' => $new, 'bound' => $bound];
    }

    /**
     * `collect.vod_type_map`：每行 `本站名=远端名`，返回 远端名 => 本站名（v10 解析规则）。
     *
     * @return array<string, string>
     */
    private function customRules(): array
    {
        $raw = (string) $this->configService->get('collect')['vod_type_map'];

        $rules = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }
            [$localName, $remoteName] = explode('=', $line, 2);
            $rules[trim($remoteName)] = trim($localName);
        }

        return $rules;
    }

    /**
     * 拉远端分类，返回 远端分类 id => 名称（同 id 后者覆盖前者，同 v10；空 id 丢弃）。
     * 网络/解析/出站拦截失败统一映射 `collect_source_unreachable`，同
     * `Collect::categories()`。
     *
     * @param array<string, mixed> $collect
     *
     * @return array<string, string>
     */
    private function fetchRemote(array $collect): array
    {
        try {
            $items = $this->sourceClient->fetchCategories($collect);
        } catch (CollectParseException $e) {
            throw new ApiException(ErrorCode::CollectSourceUnreachable, $e->getMessage());
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException) {
            throw new ApiException(ErrorCode::CollectSourceUnreachable);
        }

        $remote = [];
        foreach ($items as $item) {
            if ($item['id'] === '') {
                continue;
            }
            $remote[$item['id']] = $item['name'];
        }

        return $remote;
    }

    /**
     * v10：`mac_filter_xss(trim($name))` 后为空或超过 30 个字符则跳过。v11 入库存原文
     * （输出处转义），这里只去标签，不做 HTML 实体转义；额外拦控制/格式字符（同 `type.name`
     * 的单行文本规则）。
     */
    private function sanitizeName(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        $name = trim(strip_tags(trim($raw)));
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($name)) {
            return null;
        }

        return $name;
    }

    private function createType(string $name, int $mid, int $pid): int
    {
        // 照 v10 `ResourceHub.php:474` `'type_en' => Pinyin::get($name)`：无分隔拼音，保留大小写。
        $base = Pinyin::get($name, self::EN_MAX_LENGTH - 4);
        if ($base === '') {
            $base = 'type';
        }

        for ($attempt = 0; $attempt <= self::EN_SUFFIX_ATTEMPTS; $attempt++) {
            // v10 不判重（同名拼音直接重复），v11 `en` 唯一（类 1 架构强制），重名时追加序号；
            // 序号直接拼接、不加 `-`，与 v10 自动生成的 en 只含字母数字的风格一致。
            $en = $attempt === 0 ? $base : $base . ($attempt + 1);
            if (Db::name('type')->where('en', $en)->find() !== null) {
                continue;
            }

            try {
                $created = $this->typeService->create([
                    'name'   => $name,
                    'en'     => $en,
                    'mid'    => $mid,
                    'pid'    => $pid,
                    'status' => 1,
                    'sort'   => 0,
                ], true);
            } catch (ApiException $e) {
                // 并发下 `en` 刚被别处占走：换下一个后缀重试。
                if ($e->code() === ErrorCode::TypeEnDuplicate) {
                    continue;
                }

                throw $e;
            }

            return (int) $created['id'];
        }

        throw new ApiException(ErrorCode::TypeEnDuplicate);
    }
}
