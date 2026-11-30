<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 影片审核与定时发布规则的纯函数集合（阶段 2B「影片核心」计划做法第 1 条，
 * v10 对照：`common/util/VodAuditService.php::applyOnSave()`、
 * `common/util/VodPublishService.php::normalizeOnSave()`）。
 *
 * 不碰数据库、不抛业务异常——入参已经是调用方（`VodService`）解析好的标量，
 * 出参是下一步要落库的值，方便单测直接喂各种组合而不需要起数据库。
 */
final class VodAuditService
{
    /** `vod.audit_remark` 列宽，默认驳回文案也按这个上限截断。 */
    private const REMARK_MAX_LENGTH = 255;

    /**
     * = v10 `normalizeOnSave()`：根据 `status`／`published_at` 互相校正。
     * 调用方必须先做过两项前置校验（显式 status=2 无 remark → 422；显式
     * status=4 缺 published_at 或 published_at 不在未来 → 422），这里只做
     * 校正，不再重复报错。
     *
     * @param int         $status      调用方解析出的原始 status（未提供时：
     *                                 新增按 0 待审、编辑按现有行 status 取值）
     * @param string|null $publishedAt `Y-m-d H:i:s`，null／空串表示未提供
     * @param string      $now         `Y-m-d H:i:s`，注入当前时间，避免纯函数
     *                                 内部调用 `date()`
     *
     * @return array{status: int, published_at: string|null}
     */
    public static function normalizePublish(int $status, ?string $publishedAt, string $now): array
    {
        if (in_array($status, [1, 2, 3], true)) {
            return ['status' => $status, 'published_at' => null];
        }

        $publishedAt = $publishedAt === '' ? null : $publishedAt;

        if ($publishedAt !== null && $publishedAt > $now) {
            return ['status' => 4, 'published_at' => $publishedAt];
        }

        if ($status === 4) {
            return $publishedAt === null
                ? ['status' => 3, 'published_at' => null]
                : ['status' => 4, 'published_at' => $publishedAt];
        }

        return ['status' => $status, 'published_at' => null];
    }

    /**
     * = v10 `applyOnSave()`：按启用的自动审核规则决定最终 `status`／`audit_remark`。
     * 必须在 `normalizePublish()` 之后调用——这里假定传入的 `$status` 已经是
     * 校正后的值。
     *
     * 阶段 17 任务包 17F「审核规则命中可观测性」：返回值新增 `rule_id`——
     * 命中了哪一条规则（未命中/被跳过时为 `null`），供 `VodService::save()`
     * 落一条 `vod_audit_rule_hit` 命中记录。这里只是把循环里已经拿到手的
     * `$rule['id']` 顺带带出去，不改变规则匹配本身的任何语义。
     *
     * @param int                                                                                        $status    `normalizePublish()` 之后的 status
     * @param string                                                                                     $remark    调用方此次提交/沿用的 `audit_remark`（新增默认 `''`，
     *                                                                                                               编辑未提供 status 时沿用现有行的值）
     * @param bool                                                                                       $isNew     是否新增（v10 `applyOnSave($isNew)`）
     * @param array<int, array{id: int, type: string, pattern: string, action: int, remark: string}> $rules 启用规则，调用方必须已按 `sort ASC, id ASC` 排好序
     * @param bool                                                                                       $skipRules 调用方显式跳过（内部参数，供采集/迁移复用同一套落库
     *                                                                                                               逻辑但不经过审核规则；HTTP 端点不暴露、恒为 false）
     *
     * @return array{status: int, remark: string, rule_id: int|null}
     */
    public static function applyAudit(
        int $status,
        string $remark,
        bool $isNew,
        array $rules,
        string $name,
        string $sub,
        string $pic,
        string $picThumb,
        bool $skipRules = false,
    ): array {
        if ($skipRules) {
            return self::finalize($status, $remark, null);
        }

        if (in_array($status, [1, 3, 4], true)) {
            return self::finalize($status, $remark, null);
        }

        if (!$isNew && $status === 2) {
            return self::finalize($status, $remark, null);
        }

        foreach ($rules as $rule) {
            if (!self::evaluate($rule, $name, $sub, $pic, $picThumb)) {
                continue;
            }

            $ruleRemark = (string) $rule['remark'];
            $ruleId     = (int) $rule['id'];

            return match ((int) $rule['action']) {
                2       => self::finalize(2, self::defaultRejectRemark($ruleRemark), $ruleId),
                1       => self::finalize(1, $remark, $ruleId),
                default => self::finalize(0, $ruleRemark !== '' ? $ruleRemark : $remark, $ruleId),
            };
        }

        // 无规则命中：状态不变——新增未提供 status 时，$status 在此之前已经是
        // 调用方按「新增默认 0」解析出来的值，这里保持不变即天然等价于
        // 「新增且未提供 status → 待审」；编辑无命中同样保持调用方传入的值。
        return self::finalize($status, $remark, null);
    }

    /**
     * 单条规则是否命中。`type=title_keyword`：`pattern` 按
     * `[\r\n|,，;；]+` 拆出的任一非空关键词，在 `mb_strtolower(name.' '.sub)`
     * 中作为子串出现即命中；`type=pic_empty`：`pic`／`pic_thumb` trim 后都为
     * 空；`type=pic_invalid`：`pic` 非空且（含 `nopic`/`no_pic`，或不以
     * `http(s)://`／`/`／`upload/` 开头且不以图片扩展名结尾）。
     *
     * @param array{type: string, pattern: string, action: int, remark: string} $rule
     */
    public static function evaluate(array $rule, string $name, string $sub, string $pic, string $picThumb): bool
    {
        return match ($rule['type']) {
            'title_keyword' => self::matchTitleKeyword((string) $rule['pattern'], $name, $sub),
            'pic_empty'     => trim($pic) === '' && trim($picThumb) === '',
            'pic_invalid'   => self::isPicInvalid($pic),
            default         => false,
        };
    }

    private static function matchTitleKeyword(string $pattern, string $name, string $sub): bool
    {
        $haystack = mb_strtolower(trim($name . ' ' . $sub));

        $keywords = preg_split('/[\r\n|,，;；]+/u', $pattern) ?: [];
        foreach ($keywords as $keyword) {
            $keyword = mb_strtolower(trim($keyword));
            if ($keyword !== '' && str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private static function isPicInvalid(string $pic): bool
    {
        $pic = trim($pic);
        if ($pic === '') {
            return false;
        }

        $lower = mb_strtolower($pic);
        if (str_contains($lower, 'nopic') || str_contains($lower, 'no_pic')) {
            return true;
        }

        $hasValidPrefix = preg_match('#^(https?://|/|upload/)#i', $pic)      === 1;
        $hasImageSuffix = preg_match('/\.(jpe?g|png|gif|webp|bmp)$/i', $pic) === 1;

        return !$hasValidPrefix && !$hasImageSuffix;
    }

    private static function defaultRejectRemark(string $ruleRemark): string
    {
        $remark = $ruleRemark !== '' ? $ruleRemark : lang('vod.auto_reject');

        return mb_substr($remark, 0, self::REMARK_MAX_LENGTH);
    }

    /**
     * @return array{status: int, remark: string, rule_id: int|null}
     */
    private static function finalize(int $status, string $remark, ?int $ruleId): array
    {
        // v10「已审清空 remark 与定时」：审核通过一律清空驳回备注；
        // published_at 的清空由调用方（VodService，本身已经在
        // normalizePublish() 阶段对 status=1 归零）负责，这里只管 remark。
        if ($status === 1) {
            $remark = '';
        }

        return ['status' => $status, 'remark' => $remark, 'rule_id' => $ruleId];
    }
}
