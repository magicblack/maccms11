<?php

declare(strict_types=1);

namespace app\common\service\aichat;

/**
 * 智能档一轮里工具之间共享的状态。客户端动作暂停时整体存进 `ai_client_action.state`，
 * 回传后还原接着跑。
 */
final class AiAgentState
{
    /** @var array<int, array<string, mixed>> 本轮检索到的影片卡片，按 id */
    public array $candidates = [];

    /** @var list<array<string, mixed>> 要展示给用户的卡片 */
    public array $presented = [];

    /** @var list<string> */
    public array $followups = [];

    /** @var list<string> 扩展出的检索词，后续 catalog_search 一并使用 */
    public array $terms = [];

    /** @var array<string, mixed> 最近一次检索的源状态 */
    public array $sources = [];

    /** @var list<int> 本轮 image_generation 建的会员出图任务 id */
    public array $images = [];

    public bool $expanded = false;

    public int $outputIndex = 0;

    /** 本轮用户已在 `confirm_version` 里确认过版本：之后打开同名影片不再要求确认。 */
    public bool $versionConfirmed = false;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'candidates'        => array_values($this->candidates),
            'presented'         => $this->presented,
            'followups'         => $this->followups,
            'terms'             => $this->terms,
            'sources'           => $this->sources,
            'images'            => $this->images,
            'expanded'          => $this->expanded,
            'output_index'      => $this->outputIndex,
            'version_confirmed' => $this->versionConfirmed,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $state = new self();
        foreach (is_array($data['candidates'] ?? null) ? $data['candidates'] : [] as $card) {
            if (is_array($card) && is_numeric($card['id'] ?? null)) {
                $state->candidates[(int) $card['id']] = $card;
            }
        }
        $state->presented        = is_array($data['presented'] ?? null) ? array_values(array_filter($data['presented'], 'is_array')) : [];
        $state->followups        = is_array($data['followups'] ?? null) ? array_values(array_filter($data['followups'], 'is_string')) : [];
        $state->terms            = is_array($data['terms'] ?? null) ? array_values(array_filter($data['terms'], 'is_string')) : [];
        $state->sources          = is_array($data['sources'] ?? null) ? $data['sources'] : [];
        $state->images           = is_array($data['images'] ?? null) ? array_values(array_map('intval', array_filter($data['images'], 'is_numeric'))) : [];
        $state->expanded         = (bool) ($data['expanded'] ?? false);
        $state->outputIndex      = (int) ($data['output_index'] ?? 0);
        $state->versionConfirmed = (bool) ($data['version_confirmed'] ?? false);

        return $state;
    }
}
