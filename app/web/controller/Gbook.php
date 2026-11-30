<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PageCacheService;
use app\common\service\social\GbookService;
use app\common\service\UserAuthService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 前台留言板（`/gbook`）。
 *
 * **原版对应物**：`application/index/controller/Gbook.php::index()` 配
 * `template/default/html/gbook/index.html`——列表由 `{maccms:gbook num="10"
 * paging="yes"}` 服务端渲染（条目模板 `gbook/ajax.html`），提交走同控制器的
 * POST 分支，交互（字数统计、验证码、提交）由 `public-home-stack.js` 里的
 * `MAC.Gbook.Init()` 驱动。
 *
 * **v11 只补"页面"这一层**：读写两端早在阶段 9「互动与社交」任务包 9C 就有了
 * ——`app\common\service\social\GbookService`（`list()`/`store()`）与
 * `GET|POST /api/gbook`。本控制器：
 *   - 首屏列表调同一个 `GbookService::list()`（不新写查询、不复制业务规则），
 *     与 `GET /api/gbook` 同源；
 *   - 提交**不在服务端另开一条路径**，由 `public/theme/default/js/gbook.js`
 *     打既有的 `POST /api/gbook`——校验/限流/审核/验证码判定全在 Service 里，
 *     页面只负责把服务端的 message 显示出来。
 *
 * **与 `user/gbook`（会员中心「我的留言」）的区别**：那条路由落在
 * `UserSocialPage::gbook()`，查的是"本人发过的全部留言"、跨 `rid` 混排；
 * 本页是公开留言板，按 `rid` 分区查、只出 `status=1`。
 *
 * **配置**：`config.gbook` 的 7 个键在 `ConfigService` 里全部标了
 * `'public' => false`（不经公开配置接口暴露），但**服务端可以直接读**——原版也是
 * `$this->assign('gbook', $GLOBALS['config']['gbook'])`。所以这里读全量配置传给
 * 模板：`verify` 决定要不要渲染验证码块，`content_max_len` 决定字数上限，
 * `login`/`audit`/`timespan` 给前端脚本用（与原版 `MAC.Gbook.Login/Verify` 同义）。
 *
 * **留言板关闭时**：`GbookService::list()` 会抛 `gbook_disabled`（HTTP 403，
 * `ErrorCode` 里的既定映射），本控制器照其它页面口径转成 `HttpException`。
 * 原版是直接 `echo 'gbook is close'` 并 200 返回，v11 取"语义正确的状态码"这一
 * 支，不复制那句裸字符串。
 */
final class Gbook extends BaseController
{
    /** 页面缓存 key 与 canonical 共用的查询参数白名单。 */
    private const QUERY_KEYS = ['rid', 'page'];

    public function __construct(
        App $app,
        private readonly GbookService $gbookService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(string $lang = ''): Response
    {
        $gbookCfg     = $this->configService->get('gbook');
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;

        // 身份在闭包外解析：`GbookService::list()` 对登录用户会额外放行自己的
        // 待审留言（`status=1 whereOr user_id=本人`），结果随身份变化，必须进
        // 缓存 key 的判定，同 `Type::show()` 既有写法。
        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = $this->request->get();

        $path      = $activeLang === $defaultLang ? '/gbook' : '/' . $activeLang . '/gbook';
        $queryTail = $this->buildQueryTail($rawQuery);
        $canonical = $queryTail === '' ? $path : $path . '?' . $queryTail;

        $alternates = [];
        foreach ($enabledLangs as $altLang) {
            $alternates[] = [
                'lang' => $altLang,
                'href' => ($altLang === $defaultLang ? $path : '/' . $altLang . $path)
                    . ($queryTail === '' ? '' : '?' . $queryTail),
            ];
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/gbook',
            'category',
            self::QUERY_KEYS,
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($rawQuery, $user, $activeLang, $defaultLang, $enabledLangs, $gbookCfg, $canonical, $alternates): array {
                $query = [];
                if (array_key_exists('rid', $rawQuery) && $rawQuery['rid'] !== '' && $rawQuery['rid'] !== null) {
                    $query['rid'] = (int) $rawQuery['rid'];
                }
                if (array_key_exists('page', $rawQuery) && $rawQuery['page'] !== '' && $rawQuery['page'] !== null) {
                    $query['page'] = max(1, (int) $rawQuery['page']);
                }

                try {
                    $result = $this->gbookService->list($user, $query);
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => $enabledLangs,
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical'  => $canonical,
                        'alternates' => $alternates,
                    ],
                    'trace_id' => (string) $this->request->traceId,
                    // 模板与前端脚本都要用：verify 决定验证码块，content_max_len
                    // 决定字数上限，login/audit/timespan 给提交脚本做前置提示。
                    'gbook' => [
                        'status'          => (bool) $gbookCfg['status'],
                        'audit'           => (bool) $gbookCfg['audit'],
                        'login'           => (bool) $gbookCfg['login'],
                        'verify'          => (bool) $gbookCfg['verify'],
                        'timespan'        => (int) $gbookCfg['timespan'],
                        'content_max_len' => (int) $gbookCfg['content_max_len'],
                    ],
                    'gbook_rid'  => $query['rid'] ?? 0,
                    'items'      => $result['items'],
                    'pagination' => [
                        'page'        => $result['page'],
                        'per_page'    => $result['per_page'],
                        'total'       => $result['total'],
                        'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
                    ],
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'gbook/index', $data),
                    'tags'     => [],
                ];
            },
        );
    }

    /**
     * 把白名单里的查询参数拼成稳定的尾串（键排序，供 canonical 与 alternates 共用）。
     *
     * @param array<string, mixed> $query
     */
    private function buildQueryTail(array $query): string
    {
        $filtered = [];
        foreach (self::QUERY_KEYS as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== '' && $query[$key] !== null) {
                $filtered[$key] = $query[$key];
            }
        }
        ksort($filtered);

        return http_build_query($filtered);
    }
}
