<?php
// issue #1500：框架异常页（`config/app.php` 的 `exception_tmpl`，由 think\exception\Handle::renderExceptionContent() include，
// `$this` 是异常处理器）。web/admin/api/openapi 的异常由 app\ExceptionHandle 接管，走到这里的只有调试模式的开发者页与
// 不在这几个应用里的请求：调试模式照旧用框架模板；否则输出前台零依赖兜底页，不出现框架名与版本号。
/** @var \think\exception\Handle $this */
if ($this->app->isDebug()) {
    include $this->app->getThinkPath() . 'tpl/think_exception.tpl';

    return;
}

echo \app\common\util\StatusPage::fallback(500, \app\common\service\StatusPageService::traceId($this->app->request), (string) $this->app->request->pathinfo());
