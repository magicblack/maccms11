<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\mail\MailService;
use app\common\service\seo\LegacyRewriteTemplateService;
use app\common\service\sms\SmsService;
use app\common\service\template\TemplateCacheInvalidationService;
use app\common\service\TemplateService;
use app\common\util\ApiResponse;
use app\common\validate\MailAdminTestValidate;
use app\common\validate\SmsAdminTestValidate;
use think\App;
use think\Response;

/**
 * 后台站点配置读写（docs/contracts/openapi.yaml admin-config 标签，
 * 阶段 1「配置入库」计划）。
 *
 * 只做入参校验 → 调用 app\common\service\ConfigService → ApiResponse；
 * scope 白名单、类型校验、跨字段一致性校验一律在 Service（scope 结构随
 * scope 变化，走静态 Validate 类反而要为每个 scope 各写一份，见计划
 * 「实施修订」第 1 条）。
 */
final class Config extends BaseController
{
    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly MailService $mailService,
        private readonly SmsService $smsService,
        private readonly DomainResolver $domainResolver,
        private readonly TemplateCacheInvalidationService $templateCacheInvalidationService,
        private readonly LegacyRewriteTemplateService $legacyRewriteTemplateService,
        private readonly TemplateService $templateService,
    ) {
        parent::__construct($app);
    }

    public function show(string $scope): Response
    {
        // 阶段 8「采集与数据交换」计划任务包 8C：敏感字段（`provide` 组的
        // token）经 `getForAdmin()` 掩码后再回显，见该方法文档。
        $data = $this->configService->getForAdmin($scope);

        // 阶段 19「微信公众号对接」计划：`weixin.duijie`（对接域名提示）
        // 在 v10 是一个可写但从不被任何代码读取的展示字段（设计 §1.7 已
        // 逐行核实），v11 改为只读派生值，不进 `ConfigService::SCOPES`
        // （避免站长填的值与真实回调地址脱节，见设计 §7.1）：由本控制器
        // 现算 `{站点主域名}/api/wechat` 附加进响应体，站点未绑定任何
        // 域名（`canonicalDomain()` 返回 `null`）时给空串，不报错——这
        // 只是一个供后台展示的提示字段，不影响 `weixin` scope 其余字段的
        // 读写。
        if ($scope === 'weixin') {
            $domain         = $this->domainResolver->canonicalAuthority();
            $data['duijie'] = $domain !== null && $domain !== '' ? $domain . '/api/wechat' : '';
        }

        // 网站参数等页只有 `config.read`，下拉需要可用模板名；完整模板管理仍走
        // `GET /admin/templates`（`template.read`）。
        if ($scope === 'template') {
            $data['available_templates'] = $this->templateService->list();
        }

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function update(string $scope): Response
    {
        $data = (array) $this->request->put();

        // 阶段 19L「v10 旧入口兼容」计划批次二（设计 §3.2.1、验收方决定
        // 6）：`legacy.datafilter_<type>` 改的是"直接参与查询构造"的过滤
        // 条件，风险级别对齐"系统级配置"而不是"内容管理"——只有超级管理员
        // （`auth` 含通配符 `*`）能改，普通管理员即使拿到了通用的
        // `config.update` 权限点也不行。改动本身会被
        // `app\admin\middleware\AdminAuditLogger`（全局中间件，对全部
        // PUT/POST/PATCH/DELETE 请求生效）自动记入管理员操作审计日志，
        // 不需要在这里另外埋点。
        if ($scope === 'legacy') {
            foreach (array_keys($data) as $key) {
                if (is_string($key) && str_starts_with($key, 'datafilter_')) {
                    /** @var Admin $admin */
                    $admin = $this->request->authUser;
                    if (!$admin->hasPermission('*')) {
                        throw new ApiException(ErrorCode::Forbidden);
                    }

                    break;
                }
            }
        }

        // ：v10 伪静态开关与规则改动后要重新派生 `url_rule` 模板（失败时整体还原），见 LegacyRewriteTemplateService。
        $updated = $scope === 'legacy'
            ? $this->legacyRewriteTemplateService->updateLegacy($data)
            : $this->configService->update($scope, $data);

        // 阶段 19「模板/主题管理」计划任务包 TPL-1（设计文档第 3.1 节，
        // 「验收方决定」第 2 条）：`active`/`mobile_active`/`html_dir`
        // 任一变化都会改变默认站点全部页面的渲染结果，需要整域失效页面
        // 缓存。放在控制器而不是 `ConfigService::update()` 内部——
        // `TemplateCacheInvalidationService` 依赖 `PageCacheInvalidator`
        // → `PageCacheService` → `ConfigService`，若反向注入进
        // `ConfigService` 会构成循环依赖；`ConfigService` 本身不需要
        // 知道"页面缓存"这个概念，交给调用方按 scope 编排更干净。
        if ($scope === 'template') {
            $this->templateCacheInvalidationService->invalidateDefaultSite();
            if (array_key_exists('ads_dir', $data)) {
                $this->templateCacheInvalidationService->invalidateAdsDirectory();
            }
            if (array_intersect(['mobile_active', 'mobile_html_dir', 'mobile_ads_dir'], array_keys($data)) !== []) {
                $this->templateCacheInvalidationService->invalidateGlobalMobileFallback();
            }
        }

        // 评论/留言开关、验证码等会改变详情页 HTML（`comments_section.twig`），
        // 须整域失效页面缓存，否则 `page_cache.enabled=true` 时仍会命中关
        // 闭评论前缓存的旧页面（含 `#pinglun`）。
        if ($scope === 'comment' || $scope === 'gbook') {
            $this->templateCacheInvalidationService->invalidateDefaultSite();
        }

        return ApiResponse::ok($updated, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/config/mail/test`（阶段 10「通知体系」计划任务包 10B
     * 「邮件通道」）：连通性测试，同步发送一封测试邮件到 `to`（没给时用
     * `config.mail.test_to`，）。限频/SSRF
     * 复检/失败原因分类全部在 `MailService::testConnection()`，本方法只做
     * 「校验形状 → 调用 Service → 出参」——不回显任何凭据（响应体只有
     * `ok`/`reason`）。
     */
    public function testMail(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, MailAdminTestValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        // 没给或给了空串都用保存的 `mail.test_to`。
        $to = isset($data['to']) && (string) $data['to'] !== '' ? (string) $data['to'] : null;

        $result = $this->mailService->testConnection((int) $admin->id, $to);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/config/sms/test`（阶段 13「系统设置与外部整合」任务包
     * 13C）：连通性测试，同步发送一条测试短信到 `to`，用 `template_code`/
     * `params` 指定服务商已报备的模板与变量。限频/驱动解析/失败原因分类
     * 全部在 `SmsService::testConnection()`，本方法只做「校验形状 → 调用
     * Service → 出参」——不回显任何凭据（响应体只有 `ok`/`reason`）。
     */
    public function testSms(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, SmsAdminTestValidate::class);

        if (array_diff_key($data, ['to' => true, 'template_code' => true, 'params' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        /** @var array<int|string, string> $params */
        $params = (array) ($data['params'] ?? []);

        $result = $this->smsService->testConnection((int) $admin->id, (string) $data['to'], (string) $data['template_code'], $params);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
