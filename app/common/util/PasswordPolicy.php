<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 前台注册口令强度规则（阶段 6 前置批次「前台会员鉴权」计划：全仓库未找到
 * 任何既有此类逻辑，本类是全新工作，规则由实现者提案、审核时定）。
 *
 * 提案口径（写在这里而不是 think\Validate 规则里，是因为要单独给一个可读的
 * 业务错误码 `password_too_weak`，而不是笼统的 `validation_failed`）：
 * - 长度 8-72：下限 8 是常见最低强度线；上限 72 是因为
 *   `password_hash($password, PASSWORD_DEFAULT)`（bcrypt）只取前 72 字节，
 *   超出部分静默丢弃——允许更长的口令会给用户"我设了更长口令更安全"的
 *   错觉，实际末尾字节完全不参与校验，不如在入口就拒绝。
 * - 必须同时包含至少一个字母和至少一个数字：挡掉纯数字（如生日、手机号）、
 *   纯字母（如姓名拼音）这类最容易被字典攻击命中的弱口令，同时不强制要求
 *   符号——对消费级前台账号，强制符号的边际安全收益低但会显著推高放弃注册率。
 */
final class PasswordPolicy
{
    private const MIN_LENGTH = 8;
    private const MAX_LENGTH = 72;

    /**
     * @throws ApiException password_too_weak
     */
    public static function validate(string $password): void
    {
        $length = strlen($password);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new ApiException(ErrorCode::PasswordTooWeak);
        }

        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            throw new ApiException(ErrorCode::PasswordTooWeak);
        }
    }
}
