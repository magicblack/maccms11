<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\rss\RssFeedService;
use app\common\service\SitePresentationResolver;
use app\common\util\InstallDir;
use app\Request;
use Closure;
use think\Response;

/**
 * PC/WAP 服务器端切换（阶段 18W「多站（站群）能力」计划任务包 18W-3「请求
 * 识别与站点模板落地」，设计见
 *  第 0、4 节）。挂在
 * `app/web` 中间件栈，依赖 `DomainResolve` 已写入的
 * `$request->domainContext`，排在它之后。
 *
 * **不照抄 v10 的客户端 JS 字符串替换跳转**（v10 `MAC.Adaptive()`）：
 * PC 域名命中手机 UA 且站点已绑定独立 WAP 域名时，本类直接 302 跳转到该
 * WAP 域名（保留原始路径与查询串）；只配置了 `mob_template_dir` 未绑定
 * 独立 WAP 域名时，本类不跳转，只把最终生效的模板包名写进
 * `$request->activeTemplatePack`，交给同域名的后续渲染直接使用。两者都是
 * 服务器端、爬虫/curl 同样可见的行为。 起两者受全局手机端模式
 * `site.mob_status` 门控（0 都不做、1 只跳转且 PC UA 访问 WAP 域名跳回、2 只同域切模板），
 * 见 `SitePresentationResolver::decide()`。
 *
 * **302 响应从不写入页面缓存**：本类在中间件层直接 `return redirect(...)`
 * 短路后续中间件与控制器，请求根本不会走到任何控制器里的
 * `app\common\util\PageCacheGate::remember()` 调用，因此这条响应结构性地
 * 不可能被写入 `PageCacheService`——不需要在 `PageCacheGate`/
 * `PageCacheService` 里另外识别"这是一个跳转"再跳过写入。
 *
 * **`activeHtmlDir`（阶段 18W-5 新增）**：与 `activeTemplatePack` 同一次
 * `decide()` 调用产出，是模板包内的可选子目录（v10 `html_dir` 语义，
 * 见 `SitePresentationResolver` 类文档「`html_dir`」一节），一并写入
 * `$request`，`ThemeRenderer`/`PageCacheGate` 消费。
 *
 * **`activeTemplatePack` 是本次请求"实际会用哪个模板包"的唯一权威来源**：
 * 后续 `app\common\util\ThemeRenderer::render()` 与
 * `app\common\util\PageCacheGate::remember()`（页面缓存 key 的模板分量，
 * 见该两个类的类文档）都直接消费这个值，不重复判断一遍——保证"缓存 key
 * 里记的模板"与"实际渲染出的内容"严格对应，这正是阶段 18U 遗留问题
 * 「同一域名按 UA 切换手机模板后 PC 与手机会互相命中对方缓存」的修法
 * （设计文档第 12 节第 5 条）。
 *
 * `$request->domainContext` 为 `null`（理论不会发生，同 `PageCacheGate`
 * 的保守写法——除非应用未挂 `DomainResolve` 中间件）时直接放行，不做任何
 * 切换：`activeTemplatePack` 保持 `null`，`ThemeRenderer` 回退到读全局
 * `template.active`，与今天完全一致。
 */
final class PcWapSwitch
{
    public function __construct(private readonly SitePresentationResolver $resolver)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (RssFeedService::matchesPath($request->pathinfo())) {
            return $next($request);
        }

        $domainContext = $request->domainContext;
        if ($domainContext === null) {
            return $next($request);
        }

        // Request::header($name, ...) 声明返回 string|array|null——数组只在
        // 不传 $name 时返回，这里恒传具体名字不会命中，但 PHPStan 按方法的
        // 完整签名推导，不做条件收窄，同 ThemeRenderer::render() 处理
        // HX-Request 头的既定写法，显式用 is_string() 判断而不是直接强转。
        $rawUserAgent = $request->header('user-agent', '');
        $userAgent    = is_string($rawUserAgent) ? $rawUserAgent : '';
        $decision     = $this->resolver->decide($domainContext, $userAgent);

        if ($decision['redirect_to'] !== null) {
            return redirect($request->scheme() . '://' . $decision['redirect_to'] . InstallDir::prefix($request->url(), InstallDir::current()), 302);
        }

        $request->activeTemplatePack = $decision['template'];
        $request->activeHtmlDir      = $decision['html_dir'];
        $request->activeAdsDir       = $decision['ads_dir'];

        return $next($request);
    }
}
