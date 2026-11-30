<?php

declare(strict_types=1);

namespace app\web\controller\concern;

use app\common\service\UserAccessService;
use app\common\util\ClientIdentity;
use app\common\util\LegacyJumpPage;
use think\exception\HttpResponseException;

/**
 * 前台会员组列表/详情权限（，v10 `label_type()`/`label_<模块>_detail()` 里的
 * `check_user_popedom($type_id, 1|2)`，`All.php:383`/`All.php:415`/`All.php:488`/`All.php:671`）：
 * 不放行时照 v10 `$this->error(lang('controller/no_popedom'), mac_url('user/index'))` 输出跳转页
 * （AJAX 为 JSON `code=0`），目标会员中心。
 *
 * 以异常抛出：在 `PageCacheGate` 闭包里调用时拒绝页（HTTP 200）不会被写进页面缓存。
 * 使用方需有 `$this->app` 与 `$this->request`。
 */
trait AssertsPopedom
{
    /**
     * @param 'list'|'detail' $action
     */
    private function assertPopedom(string $identity, int $typeId, string $action): void
    {
        if ($this->app->make(UserAccessService::class)->isAllowed(ClientIdentity::parseUserId($identity), $typeId, $action)) {
            return;
        }

        throw new HttpResponseException(LegacyJumpPage::error($this->request, lang('legacy.no_popedom'), '/user/index'));
    }
}
