<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\TypeVisibilityService;
use think\facade\Db;

/**
 * AI 找片的**客户端工具**：由前端执行的播放器动作。模型调用后服务端不执行，而是核对参数、记一条待回传动作
 * （`AiClientActionService`），以 `response.client_action.created` 下发给前端；前端执行后经 `POST /api/ai/responses/client-tool-results`
 * 回传结果，模型据此继续。
 *
 * 只有请求 `tools` 里声明了的才提供给模型。参数里的影片（`variant_id` = `vod.id`）、线路（`playback_group_id` = `vod_play_source.sid`）、
 * 集（`episode` = `vod_play_url.nid`）一律与库核对（{@see validateTarget()}），模型与前端都不被信任。
 */
final class AiClientTools
{
    public const NAMES = ['open_player', 'open_player_preview', 'verify_playback', 'play_episode', 'switch_playback_group', 'control_player', 'get_current_playback_status', 'confirm_version'];

    /** 打开或切到某部影片的动作：同名多版本时先下发 `confirm_version`。 */
    public const OPENS_VARIANT = ['open_player', 'open_player_preview', 'play_episode'];

    public const PLAYER_COMMANDS = ['play', 'pause', 'seek', 'restart', 'next_episode', 'prev_episode', 'fullscreen'];

    /** 同名候选最多条数。 */
    public const MAX_CANDIDATES = 8;

    /**
     * @param list<string> $names 请求声明的客户端工具
     *
     * @return list<array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public static function definitions(array $names): array
    {
        $variant = ['type' => 'integer', 'description' => 'catalog id of the title (from catalog_search)'];
        $group   = ['type' => 'integer', 'description' => 'playback source number (sid)'];
        $episode = ['type' => 'integer', 'description' => 'episode number (nid)'];
        $all     = [
            'open_player'                 => ['Open the player for a title.', ['variant_id' => $variant, 'playback_group_id' => $group, 'episode' => $episode], ['variant_id']],
            'open_player_preview'         => ['Show a small preview player for a title.', ['variant_id' => $variant], ['variant_id']],
            'verify_playback'             => ['Ask the page to check that a title/episode can actually play.', ['variant_id' => $variant, 'playback_group_id' => $group, 'episode' => $episode], ['variant_id']],
            'play_episode'                => ['Play a specific episode.', ['variant_id' => $variant, 'playback_group_id' => $group, 'episode' => $episode], ['variant_id', 'episode']],
            'switch_playback_group'       => ['Switch to another playback source of the current title.', ['variant_id' => $variant, 'playback_group_id' => $group], ['variant_id', 'playback_group_id']],
            'control_player'              => ['Control the player.', ['command' => ['type' => 'string', 'enum' => self::PLAYER_COMMANDS], 'seconds' => ['type' => 'integer', 'minimum' => 0]], ['command']],
            'get_current_playback_status' => ['Read what the page is playing now.', [], []],
            'confirm_version'             => ['Ask the user which version to play when several titles share a name.', ['variant_id' => $variant], ['variant_id']],
        ];
        $out = [];
        foreach (self::NAMES as $name) {
            if (in_array($name, $names, true)) {
                [$desc, $props, $required] = $all[$name];
                $out[]                     = ['name' => $name, 'description' => $desc, 'parameters' => ['type' => 'object', 'properties' => (object) $props, 'required' => $required]];
            }
        }

        return $out;
    }

    /**
     * 模型调用了一个（请求已声明的）客户端工具：核对参数，决定下发什么。
     *
     * - 参数不对（影片不可见、线路或集不存在、命令不在白名单）→ `['result' => '{"error":"invalid_target"}']`，作为工具结果交还模型，不下发；
     * - 打开同名影片（{@see OPENS_VARIANT}）且本轮还没确认过版本 → 改为下发 `confirm_version`（候选来自库，不默认第一个）；
     *   请求没声明 `confirm_version` 时交还模型 `version_unconfirmed` 与候选，由模型在回答里问用户；
     * - 否则下发该动作，参数是核对后的值。
     *
     * @param list<string> $declared
     *
     * @return array{result: string}|array{action: string, arguments: array<string, mixed>}
     */
    public static function prepareCall(string $name, string $arguments, bool $versionConfirmed, array $declared): array
    {
        $args = json_decode($arguments, true);
        $args = is_array($args) ? $args : [];
        $bad  = ['result' => (string) json_encode(['error' => 'invalid_target'])];

        if ($name === 'get_current_playback_status') {
            return ['action' => $name, 'arguments' => []];
        }
        if ($name === 'control_player') {
            $command = $args['command'] ?? null;
            if (!is_string($command) || !in_array($command, self::PLAYER_COMMANDS, true)) {
                return $bad;
            }
            $out = ['command' => $command];
            if (isset($args['seconds'])) {
                if (!is_int($args['seconds']) || $args['seconds'] < 0 || $args['seconds'] > 86400) {
                    return $bad;
                }
                $out['seconds'] = $args['seconds'];
            }

            return ['action' => $name, 'arguments' => $out];
        }

        $needsGroup   = $name === 'switch_playback_group';
        $needsEpisode = $name === 'play_episode';
        $takesTarget  = in_array($name, ['open_player', 'verify_playback', 'play_episode', 'switch_playback_group'], true);
        $group        = $takesTarget ? ($args['playback_group_id'] ?? null) : null;
        $episode      = $takesTarget && $name !== 'switch_playback_group' ? ($args['episode'] ?? null) : null;
        if (($needsGroup && $group === null) || ($needsEpisode && $episode === null)) {
            return $bad;
        }
        $target = self::validateTarget($args['variant_id'] ?? null, $group, $episode);
        if ($target === null) {
            return $bad;
        }
        $target = array_filter($target, static fn ($v): bool => $v !== null);

        if ($name === 'confirm_version' || (in_array($name, self::OPENS_VARIANT, true) && !$versionConfirmed)) {
            $candidates = self::sameNameVariants($target['variant_id']);
            if ($name === 'confirm_version' || count($candidates) > 1) {
                if (!in_array('confirm_version', $declared, true)) {
                    return ['result' => (string) json_encode(['error' => 'version_unconfirmed', 'candidates' => $candidates], JSON_UNESCAPED_UNICODE)];
                }
                $confirm = ['variant_id' => $target['variant_id'], 'title' => $target['title'], 'candidates' => $candidates];
                if ($name !== 'confirm_version') {
                    $confirm += ['requested_action' => $name, 'requested_arguments' => $target];
                }

                return ['action' => 'confirm_version', 'arguments' => $confirm];
            }
        }

        return ['action' => $name, 'arguments' => $target];
    }

    /**
     * 核对影片 / 线路 / 集：影片可见；给了线路时是该片的线路；给了集时该线路下（没给线路就任一线路）有这一集且地址非空。
     * 通过返回规范化后的目标（含片名），否则 null。
     *
     * @return array{variant_id: int, title: string, playback_group_id: int|null, episode: int|null}|null
     */
    public static function validateTarget(mixed $variantId, mixed $groupId = null, mixed $episode = null): ?array
    {
        $vid = self::positiveInt($variantId);
        $sid = $groupId === null ? null : self::positiveInt($groupId);
        $nid = $episode === null ? null : self::positiveInt($episode);
        if ($vid === null || ($groupId !== null && $sid === null) || ($episode !== null && $nid === null)) {
            return null;
        }
        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $vod = app(TypeVisibilityService::class)->excludeDisabled(Db::name('vod')->where('id', $vid)->where('status', 1)->whereNull('recycled_at'))->field('id, name')->find();
        if ($vod === null) {
            return null;
        }
        if ($sid !== null && !Db::name('vod_play_source')->where('vod_id', $vid)->where('sid', $sid)->count()) {
            return null;
        }
        if ($nid !== null) {
            $q = Db::name('vod_play_url')->where('vod_id', $vid)->where('nid', $nid)->where('url', '<>', '');
            if ($sid !== null) {
                $q->where('sid', $sid);
            }
            if (!$q->count()) {
                return null;
            }
        }

        return ['variant_id' => $vid, 'title' => (string) $vod['name'], 'playback_group_id' => $sid, 'episode' => $nid];
    }

    /**
     * 与该影片同名的全部可见影片（含它自己）。
     *
     * @return list<array{variant_id: int, title: string, year: int, area: string, playback_groups: int}>
     */
    public static function sameNameVariants(int $variantId): array
    {
        $name = Db::name('vod')->where('id', $variantId)->value('name');

        return is_string($name) ? self::variantsNamed($name) : [];
    }

    /**
     * 叫这个名字的可见影片，按年份倒序，最多 {@see MAX_CANDIDATES} 条。
     *
     * @return list<array{variant_id: int, title: string, year: int, area: string, playback_groups: int}>
     */
    public static function variantsNamed(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        $rows = app(TypeVisibilityService::class)->excludeDisabled(Db::name('vod')->where('name', $name)->where('status', 1)->whereNull('recycled_at'))
            ->order('year', 'desc')->order('id', 'asc')->limit(self::MAX_CANDIDATES)->field('id, name, year, area')->select()->toArray();

        return array_values(array_map(static fn (array $r): array => [
            'variant_id'      => (int) $r['id'],
            'title'           => (string) $r['name'],
            'year'            => (int) $r['year'],
            'area'            => (string) $r['area'],
            'playback_groups' => (int) Db::name('vod_play_source')->where('vod_id', (int) $r['id'])->count(),
        ], $rows));
    }

    private static function positiveInt(mixed $v): ?int
    {
        if (is_int($v) && $v > 0) {
            return $v;
        }
        if (is_string($v) && ctype_digit($v) && (int) $v > 0) {
            return (int) $v;
        }

        return null;
    }
}
