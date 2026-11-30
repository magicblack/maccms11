<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\service\ConfigService;
use app\common\util\GbookText;

/**
 * 敏感词过滤（阶段 9「互动与社交」计划任务包 9B 新增，v11 取舍第 7 条：
 * 「敏感词过滤统一一处」）。词库与命中策略进 `config` scope `social`
 * （`ConfigService::SCOPES['social']`），评论（9B）/留言板（9C）/弹幕与
 * 聊天室（9D）/私信（9E）共用同一份实现与同一份配置，**不允许**任何域
 * 各自再写一遍过滤逻辑。
 *
 * 接口刻意保持通用：`filter(string $text): WordFilterResult`——输入任意
 * 一段文本，输出「是否通过 + 处理后的文本」，不含任何评论特有的概念
 * （`mid`/`rid`/`pid` 等），后续任务包可以直接注入本类使用，不需要改造。
 *
 * **默认照 v10（任务包 PS，作者 2026-09-30 裁定）**：v10 `mac_filter_words()`
 * （`common.php:2285-2298`）是 `str_replace(explode(',', app.filter_words), '***', $text)`——
 * **区分大小写**的子串替换，命中的每处（不论词长）固定替换为 `***`，按词表顺序逐词处理。
 * `strategy=replace`（v10 出厂，P4 起 v11 出厂默认）时默认就是这个行为。`strategy=reject`
 * 是 v11 自加的可选策略（v10 没有），命中任一词整段拒绝，判定同样区分大小写。
 *
 * v11 早先的「不区分大小写、Unicode 安全（`preg_match` `iu`）、命中处替换为等长 `*`」改为
 * 可选：`social.strict_match=true` 时启用，默认 `false`（读取方 `?? false` 兜底）。
 *
 * v10 还对搜索等请求参数做同一替换（`All::label_search()`:359 等，只影响模板里回显的
 * `param`，不影响实际检索），见 {@see replaceV10()}。
 *
 * 不做 v10 的 `thesaurus` 同义词库（同义词展开匹配），词表里没写的近义词/
 * 变体不会被拦截，这是已知、写进计划的取舍，不是遗漏。
 */
final class WordFilterService
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * ：游客昵称的敏感词过滤。`social.filter_guest_name=false`（出厂，v10 不过滤昵称）时原样放行；
     * 开启后与正文同一套 `words`/`strategy`（{@see self::filter()}），`$blackKeywords=true` 时另查黑名单关键字
     * （评论正文查、留言板正文不查，昵称跟随各自正文的口径）。
     */
    public function filterGuestName(string $name, bool $blackKeywords): WordFilterResult
    {
        if (!(bool) ($this->configService->get('social')['filter_guest_name'] ?? false)) {
            return WordFilterResult::pass($name);
        }

        $result = $this->filter($name);
        if ($result->allowed && $blackKeywords && $this->hitsBlackKeyword(GbookText::encode($result->text))) {
            return WordFilterResult::reject();
        }

        return $result;
    }

    public function filter(string $text): WordFilterResult
    {
        $cfg = $this->configService->get('social');

        /** @var array<int, mixed> $rawWords */
        $rawWords = (array) $cfg['words'];
        $strategy = (string) $cfg['strategy'];
        $strict   = (bool) ($cfg['strict_match'] ?? false);

        foreach ($rawWords as $rawWord) {
            $word = (string) $rawWord;
            if ($word === '') {
                continue;
            }

            if ($strict) {
                $pattern = '/' . preg_quote($word, '/') . '/iu';

                if (preg_match($pattern, $text) !== 1) {
                    continue;
                }

                if ($strategy === 'reject') {
                    return WordFilterResult::reject();
                }

                $replaced = preg_replace_callback(
                    $pattern,
                    static fn (array $matches): string => str_repeat('*', mb_strlen($matches[0])),
                    $text,
                );

                $text = $replaced ?? $text;

                continue;
            }

            // v10：区分大小写的 `str_replace`，固定 `***`。
            if (!str_contains($text, $word)) {
                continue;
            }

            if ($strategy === 'reject') {
                return WordFilterResult::reject();
            }

            $text = str_replace($word, '***', $text);
        }

        return WordFilterResult::pass($text);
    }

    /**
     * ：v10 `blacks.php` 的 `black_keyword_list`（`social.black_keywords`）——命中即整条拒绝，与
     * `filter()` 的替换词表互相独立、叠加生效。判定照 v10：每个词 `trim` 后空词跳过，区分大小写的子串命中
     * （`strpos() !== false`；`common/model/Danmaku.php:144-153`、`Chatroom.php:148-157`、`UserPm.php:112-121`、
     * `index/controller/Comment.php:126-133`）。`$subject` 由调用方按 v10 各域被检查的文本形态传入（评论是
     * `htmlentities` 后的正文，弹幕/聊天/私信是 `mac_filter_xss` 后的正文）。留言板不调用（v10 不读此表）。
     */
    public function hitsBlackKeyword(string $subject): bool
    {
        /** @var array<int, mixed> $rawWords */
        $rawWords = (array) ($this->configService->get('social')['black_keywords'] ?? []);

        foreach ($rawWords as $rawWord) {
            $word = trim((string) $rawWord);
            if ($word !== '' && str_contains($subject, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * v10 `mac_filter_words()` 对请求参数的替换（不看 `strategy`，永远替换；区分大小写；
     * 固定 `***`）。用于搜索页等回显请求参数的场景（v10 `All::label_search()`:359、
     * `label_type()`:371、`label_role()`:443）。
     */
    public function replaceV10(string $text): string
    {
        /** @var array<int, mixed> $rawWords */
        $rawWords = (array) $this->configService->get('social')['words'];

        foreach ($rawWords as $rawWord) {
            $word = (string) $rawWord;
            if ($word !== '') {
                $text = str_replace($word, '***', $text);
            }
        }

        return $text;
    }
}
