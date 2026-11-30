<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\buffer\CounterBuffer;
use app\common\model\Admin;
use app\common\service\ConfigService;
use app\common\util\ClientIp;
use app\common\util\IpTruncator;
use app\common\util\RandomPercent;
use app\Request;
use Closure;
use think\Response;

/**
 * 抽样后的访问日志采集（阶段 17「监控与安全」计划任务包 17E，取舍 7）。
 *
 * 注册为全局中间件（`app/middleware.php`），覆盖 web/api/admin 三个
 * 应用——与 `app\common\util\TraceId` 同一执行层级：`think\Pipeline` 给
 * 每一层中间件各自包了一层 try/catch，内层（含更深层的 `MultiApp`/路由/
 * 控制器）抛出的异常都会在离它最近的外层转成 `Response` 再正常往外传
 * （见 `TraceId` 类文档），所以本中间件调用 `$next($request)` 拿到的
 * 始终是一个已经完成异常转换的 `Response`，不需要自己再包 try/catch
 * 就能读到最终状态码，与是否排在 `MultiApp` 前后无关。
 *
 * **同时挂在各应用中间件分组最外层**：`MultiApp` 是全局队列第一个，它先跑应用分组
 * （`app/<app>/middleware.php`）、再 `$next` 进本文件所在的其余全局中间件。应用分组里短路返回或抛出的响应
 * （`LegacyApiPhpDispatch` 处理的全部 `api.php/*`、`AntiScrape`/`LegacyEntryIpGuard` 的 429、维护模式等）
 * 到不了全局这一层，原先一条都没记。分组里那次在请求上置 `accessLogged`，全局这次看到就直接放行，同一请求只记一条；
 * 不经过 `MultiApp` 应用分组的请求仍由全局这次负责。
 *
 * **判定顺序（取舍 7）**：
 * 1. 响应状态码 &gt;= 500（错误响应）：全量记录；
 * 2. 请求路径命中 `admin/` 前缀（管理后台请求）：全量记录；
 * 3. 状态码 4xx 且 `config.security.anomaly_track_enabled` 开启：全量记录（：`AnomalyDetector` 的
 *    4xx 判定照 v10 是全量次数，v10 按抽样倍率放大；开关关闭时不读这项配置，行为不变）；
 * 4. 否则按 `config.access_log.sample_rate`（百分比整数 0-100）抽样。
 *
 * **管理后台请求的判定用 `REQUEST_URI` 而不是 `$request->pathinfo()`**：
 * 本中间件在全局中间件层执行，`think-multi-app` 的 `MultiApp` 中间件
 * 尚未（或不一定已经）解析出应用名并重写路径，`REQUEST_URI` 是浏览器/
 * 客户端发出的原始请求行、不受 `MultiApp` 内部处理影响，与验收标准
 * 10 的原文表述（"`/admin/` 请求"）直接对应，同 `TraceId` 使用
 * `REQUEST_URI` 而非 `pathinfo()` 的理由一致（请求方可控内容，
 * `json_encode`/写库前都要注意截断，不适用日志注入）。
 *
 * **写入失败不影响主流程**：`CounterBuffer::incr()` 内部已经把 Valkey
 * 连接/命令异常吞掉并记 warning（见该类类文档「降级」），本类不需要
 * 再包一层 try/catch。
 *
 * **抽样判定走可注入的 `RandomPercent`**（阶段 17 独立审核 P1 返工）：
 * 生产实现 `SystemRandomPercent` 转调 `random_int(1, 100)`，均匀分布，
 * 抽样决策不是安全相关的地方，没有理由用弱随机数，但也不需要密码学
 * 安全，所以没有跟 `RandomSource`（`app_key`/`app_secret` 用的 CSPRNG）
 * 合并成一个接口。改成可注入的原因：`sample_rate` 语义是否正确（而不
 * 只是"完全不抽样"/"全量记录"这两个极端）无法用统计区间断言稳定测出
 * ——区间为了不偶发假红必须取足够宽的 Z 值，取宽之后 `sample_rate` 读错
 * 个 ±50% 仍然落在同一个区间内，断言测不出来。测试改绑脚本化的假实现，
 * 把断言换成精确值，见 `RandomPercent` 类文档。
 */
final class AccessLogSampler
{
    private const ADMIN_PREFIX = 'admin/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly CounterBuffer $counterBuffer,
        private readonly RandomPercent $randomPercent,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->accessLogged) {
            return $next($request);
        }
        $request->accessLogged = true;

        $response = $next($request);

        $statusCode = $response->getCode();
        $path       = self::normalizePath($request);
        $isAdmin    = str_starts_with($path, self::ADMIN_PREFIX) || $path === 'admin';

        if ($statusCode < 500 && !$isAdmin && !$this->trackedErr4($statusCode) && !$this->sampledIn($this->sampleRatePercent())) {
            return $response;
        }

        $ip = IpTruncator::truncate(ClientIp::resolve($request));

        // ：后台 token 校验通过的请求（`AdminAuth` 写入 `authUser`）记 `2`，异常检测不把站长自己的后台操作算进去。
        // 依据是 token 而不是路径：未登录的 `/admin/*`（登录爆破、扫描）照旧记 `1`、照旧计入检测。
        $adminFlag = $isAdmin ? ($request->authUser instanceof Admin ? '2' : '1') : '0';

        $member = implode('|', [
            mb_substr($request->method(), 0, 10),
            (string) $statusCode,
            $adminFlag,
            $ip,
            base64_encode($path),
        ]);

        $this->counterBuffer->incr('access_log', $member, 'count', 1);

        return $response;
    }

    private function trackedErr4(int $statusCode): bool
    {
        return $statusCode >= 400 && $statusCode < 500 && ($this->configService->get('security')['anomaly_track_enabled'] ?? false) === true;
    }

    private function sampleRatePercent(): int
    {
        /** @var array{sample_rate: int} $config */
        $config = $this->configService->get('access_log');

        return $config['sample_rate'];
    }

    private function sampledIn(int $ratePercent): bool
    {
        if ($ratePercent <= 0) {
            return false;
        }

        if ($ratePercent >= 100) {
            return true;
        }

        return $this->randomPercent->roll() <= $ratePercent;
    }

    /**
     * 请求路径（不含查询串、不含前导 `/`），取自原始 `REQUEST_URI`（理由见
     * 类文档），解析失败（理论不可达，`REQUEST_URI` 由 Web 服务器保证存在）
     * 兜底回 `pathinfo()`。
     */
    private static function normalizePath(Request $request): string
    {
        $uri = $request->server('REQUEST_URI');
        $raw = is_string($uri) && $uri !== '' ? $uri : $request->pathinfo();

        $path = explode('?', $raw, 2)[0];

        return ltrim($path, '/');
    }
}
