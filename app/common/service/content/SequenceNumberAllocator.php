<?php

declare(strict_types=1);

namespace app\common\service\content;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 播放/下载线路、漫画章节来源与章节这类「保留下来的序号不能被重排」场景
 * 共用的 sid/nid 分配纯函数（阶段 2F「编辑与批量操作保留播放/下载线路的
 * sid/nid」计划的规则，阶段 3B「漫画」计划做法第 3 条在此落地并提取为
 * 通用命名，供 2F 实施时把 vod 的 `play_sources`/`down_sources` 一并迁移
 * 过来复用——本包不改 `VodService`）。
 *
 * 规则：
 * - 同一批条目内，显式给出的序号必须互不重复，否则 422 `validation_failed`。
 * - 未给出序号的条目，按数组顺序从「本批已占用的最大值 + 1」起依次分配，
 *   遇到已被占用的值则跳过；分配结果超过 `$max` 同样 422。
 * - 全部条目都未给出序号时，等价于 1..n（与现状完全一致）。
 * - 调用方负责在调用前校验每个显式值本身是「严格整数（不接受数字字符串）
 *   且落在 [1, $max] 范围内」；本类只负责“去重 + 为空位分配”这一纯逻辑，
 *   不做类型/范围校验（不同调用场景的错误码/校验时机可能不同）。
 */
final class SequenceNumberAllocator
{
    /**
     * @param array<int, ?int> $given 与条目顺序一致的显式序号，未提供记为 `null`
     * @param int<1, max>      $max   序号上限（含）
     *
     * @return array<int, int> 与 `$given` 顺序一致的最终序号
     */
    public static function allocate(array $given, int $max): array
    {
        $used = [];
        foreach ($given as $value) {
            if ($value === null) {
                continue;
            }
            if (isset($used[$value])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $used[$value] = true;
        }

        $next = $used === [] ? 1 : max(array_keys($used)) + 1;

        $result = [];
        foreach ($given as $value) {
            if ($value !== null) {
                $result[] = $value;
                continue;
            }

            while (isset($used[$next])) {
                $next++;
            }
            if ($next > $max) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $used[$next] = true;
            $result[]    = $next;
            $next++;
        }

        return $result;
    }
}
