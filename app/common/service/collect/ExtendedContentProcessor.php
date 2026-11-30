<?php

declare(strict_types=1);

namespace app\common\service\collect;

use think\facade\Db;

/**
 * 人物（actor）、角色（role）、网址（website）入库加工：照 v10 `Collect::actor_data()`（`:1825-1848`）、
 * `role_data()`（`:2095-2118`）、`website_data()`（`:2422-2445`）——随机初始热度、顶踩、评分与正文伪原创。
 * 资源站采集（{@see ExtendedContentIngestService}）与 `api.php/receive/*`（{@see MasterIngestService}）共用：v10 两条入口
 * 调的是同一个 `*_data()`。配置取 `collect` scope 的 `<键>_<类型>`，取值规则同影片、文章（{@see CollectIngestService}）。
 *
 * - {@see self::content()}：先 `psernd` 插随机词，再 `psesyn` 同义词替换（v10 顺序）。调用方必须在**算默认简介之前**调用——
 *   v10 的简介取的是加工后的正文（`:1850`、`:2447`）。
 * - {@see self::applyInitialCounters()}：只在**新增**成功后调用（v10 命中已有记录时只按 `uprule` 更新字段，计数不动）。
 *   计数列不在内容 Service 的创建白名单里，直接 `update` 本次刚插入的行（同 `CollectIngestService::applyInitialCounters()`）。
 */
final class ExtendedContentProcessor
{
    public const TYPES = ['actor', 'role', 'website'];

    public function __construct(private readonly CollectRandomizer $randomizer)
    {
    }

    /**
     * @param array<string, mixed> $config `ConfigService::get('collect')`
     */
    public function content(string $type, string $content, array $config): string
    {
        if (!empty($config['psernd_' . $type])) {
            $content = PseudoOriginalFilter::insertRandom(
                PseudoOriginalFilter::explainWords((string) ($config['words_' . $type] ?? '')),
                $content,
                fn (int $min, int $max): int => $this->randomizer->between($min, $max),
            );
        }
        if (!empty($config['psesyn_' . $type])) {
            $content = PseudoOriginalFilter::replace(PseudoOriginalFilter::explainPairs((string) ($config['thesaurus_' . $type] ?? '')), $content);
        }

        return $content;
    }

    /**
     * `hits_*` 四列各自取值、`up`/`down` 各自取值；起止任一为 0 不写（v10 `hits_start>0 && hits_end>0`、
     * `updown_start>0 && updown_end`）。`score` 三列按 v10 公式（`score_num` ∈ [1,1000]，`score_all = score_num × [1,10]`）。
     *
     * @param array<string, mixed>     $config    `ConfigService::get('collect')`
     * @param array<string, int|float> $requested 请求里带的计数列（只有 `api.php/receive/*` 传）
     */
    public function applyInitialCounters(string $type, int $id, array $config, array $requested = []): void
    {
        // ：v10 先把请求里带的计数写进去（`insert($v)` 整行），配置了随机区间的项再被随机值覆盖（`Collect.php:1813-1840`）。
        $columns = $requested;

        $hitsStart = (int) ($config['hits_start_' . $type] ?? 0);
        $hitsEnd   = (int) ($config['hits_end_' . $type] ?? 0);
        if ($hitsStart > 0 && $hitsEnd > 0) {
            foreach (['hits', 'hits_day', 'hits_week', 'hits_month'] as $column) {
                $columns[$column] = $this->randomizer->between($hitsStart, $hitsEnd);
            }
        }

        $updownStart = (int) ($config['updown_start_' . $type] ?? 0);
        $updownEnd   = (int) ($config['updown_end_' . $type] ?? 0);
        if ($updownStart > 0 && $updownEnd > 0) {
            $columns['up']   = $this->randomizer->between($updownStart, $updownEnd);
            $columns['down'] = $this->randomizer->between($updownStart, $updownEnd);
        }

        if (!empty($config['score_' . $type])) {
            $num                  = $this->randomizer->between(1, 1000);
            $all                  = $num * $this->randomizer->between(1, 10);
            $columns['score_num'] = $num;
            $columns['score_all'] = $all;
            $columns['score']     = round($all / $num, 1);
        }

        if ($columns !== []) {
            Db::name($type)->where('id', $id)->update($columns);
        }
    }
}
