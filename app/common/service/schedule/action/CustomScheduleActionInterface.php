<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

/**
 * 自定义定时任务动作处理类的统一接口（阶段 19「自定义定时任务」设计
 * 文档第 5 节）。每种 `action_type` 对应一个实现类，登记进
 * `app\common\service\schedule\CustomScheduleActionRegistry`。
 *
 * 校验逻辑与执行逻辑同属一个处理类，不强行拆成两个类——写法参照
 * `app\common\service\ext\ExtSyncJobService::assertParam()` 的既有先例。
 */
interface CustomScheduleActionInterface
{
    /**
     * 校验并规范化 `param`（CRUD 时调用，创建/更新自定义任务的入参
     * 落库前必须先经过这一步）。校验失败抛
     * `ApiException(ErrorCode::ValidationFailed)`（或该动作专属的错误码，
     * 若某种动作类型的形状校验需要区分出比"参数不合法"更具体的失败
     * 原因）。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed> 规范化后、可以直接 json_encode 落库的数组
     */
    public function assertParam(array $raw): array;

    /**
     * 真正执行。任何异常均视为本次执行失败，由调用方
     * （`app\common\job\CustomSchedule\RunJob`）统一捕获并写
     * `last_error`，处理类内部不需要自己 try/catch 兜底。
     *
     * @param array<string, mixed> $param `assertParam()` 校验后的规范化参数
     *
     * @return array<string, mixed> 执行摘要（供日志/命令行打印，当前版本不落库）
     */
    public function execute(array $param): array;
}
