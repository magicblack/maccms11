<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\service\ai\AiBudgetGuard;
use app\common\service\ai\AiCompletionRequest;
use app\common\service\ai\AiDriverInterface;
use app\common\service\ai\AiJobService;
use app\common\service\ai\AiTaskBoardService;
use app\common\service\content\ContentTaxonomyReader;
use think\facade\Db;

/**
 * AI 短视频「脚本预览」，照 v10 `addons/mpt/service/ScriptBuilder.php` 与 `service/Terms.php`：按插件 `script_mode` 生成
 * 视频主题、口播脚本、素材关键词，给站长在提交前过目编辑，不落库。
 *
 * - `template`：本地模板（零依赖）。句式与开场白取 v10 语言包 `mpt/tpl_*`（站点默认语言），开场白按影片 id 取模选择，字段为空的句子整句跳过；
 * - `llm`：用后台「AI 内容」通道（`ai_content`，同 #752）同步调一次，系统提示与字段标签取 v10 `mpt/llm_*`；没配凭据、调用失败或返回不是 JSON 时
 *   回落到模板，并把原因放进 `msg`（v10 同）；
 * - `remote`：只给主题，脚本留空交给 MoneyPrinterTurbo 服务端自己的大模型。
 *
 * v11 影片字段对应：`vod_class` → 扩展分类（`content_class`），`vod_tag` → 标签（`content_tag`），导演、演员 → `vod_person`（role 2 / 1）。
 */
final class AivideoScriptBuilder
{
    /** v10 `Terms::$fallback`：一个分类都对不上时的通用素材词。 */
    private const FALLBACK_TERMS = ['cinematic city night', 'crowd walking street', 'dramatic clouds timelapse'];

    /** v10 `Terms::$map`：分类 → MoneyPrinterTurbo 素材搜索词（英文，素材站只认英文）。 */
    private const TERM_MAP = [
        '动作'   => ['action fight scene', 'car chase street', 'explosion slow motion'],
        '武侠'   => ['bamboo forest wind', 'ancient chinese architecture', 'sword silhouette'],
        '战争'   => ['smoke battlefield', 'soldiers marching', 'ruined city war'],
        '犯罪'   => ['dark alley night', 'police car lights', 'handcuffs close up'],
        '悬疑'   => ['foggy road night', 'abandoned building interior', 'clock ticking close up'],
        '恐怖'   => ['dark forest fog', 'flickering light corridor', 'old house door'],
        '惊悚'   => ['running through corridor', 'rain window night', 'shadow figure wall'],
        '科幻'   => ['futuristic city skyline', 'space stars nebula', 'neon technology abstract'],
        '奇幻'   => ['magic particles glow', 'mountain landscape mist', 'castle silhouette sunset'],
        '爱情'   => ['romantic couple sunset', 'holding hands close up', 'city cafe window'],
        '喜剧'   => ['people laughing together', 'bright colorful street', 'party celebration confetti'],
        '剧情'   => ['person looking window', 'quiet street morning', 'rain on glass'],
        '家庭'   => ['family dinner table', 'children playing park', 'cozy living room'],
        '青春'   => ['students campus walking', 'bicycle road sunset', 'basketball court'],
        '古装'   => ['ancient chinese architecture', 'traditional lantern night', 'silk fabric close up'],
        '历史'   => ['old map close up', 'ancient ruins', 'candle light manuscript'],
        '动画'   => ['colorful abstract shapes', 'clouds sky timelapse', 'paper craft motion'],
        '动漫'   => ['colorful abstract shapes', 'city street anime style', 'cherry blossom petals'],
        '纪录片' => ['nature landscape aerial', 'wildlife animals', 'documentary interview setup'],
        '综艺'   => ['stage lights concert', 'audience clapping', 'studio camera'],
        '音乐'   => ['concert stage lights', 'guitar close up', 'recording studio'],
        '体育'   => ['stadium crowd', 'running track athlete', 'football match'],
        '灾难'   => ['storm clouds lightning', 'flood water street', 'earthquake rubble'],
        '冒险'   => ['mountain hiking sunrise', 'jungle river', 'desert dunes'],
        '西部'   => ['desert horse riding', 'old west town', 'dust road sunset'],
        '励志'   => ['sunrise mountain top', 'person training gym', 'road ahead sunrise'],
        '伦理'   => ['quiet room window light', 'city night walking', 'rain street reflection'],
        '短剧'   => ['city street people', 'office interior', 'phone screen close up'],
    ];

    /** v10 `Terms::$alias`：繁体与英文分类名 → `TERM_MAP` 的键。 */
    private const TERM_ALIAS = [
        '動作'      => '动作', '武俠' => '武侠', '戰爭' => '战争', '懸疑' => '悬疑', '驚悚' => '惊悚', '愛情' => '爱情', '喜劇' => '喜剧', '劇情' => '剧情',
        '古裝'      => '古装', '歷史' => '历史', '動畫' => '动画', '動漫' => '动漫', '紀錄片' => '纪录片', '綜藝' => '综艺', '音樂' => '音乐', '體育' => '体育',
        '災難'      => '灾难', '冒險' => '冒险', '勵志' => '励志', '倫理' => '伦理', '短劇' => '短剧',
        'action'    => '动作', 'martial arts' => '武侠', 'wuxia' => '武侠', 'kungfu' => '武侠', 'war' => '战争', 'crime' => '犯罪', 'mystery' => '悬疑',
        'suspense'  => '悬疑', 'horror' => '恐怖', 'thriller' => '惊悚', 'sci-fi' => '科幻', 'scifi' => '科幻', 'science fiction' => '科幻',
        'fantasy'   => '奇幻', 'romance' => '爱情', 'comedy' => '喜剧', 'drama' => '剧情', 'family' => '家庭', 'youth' => '青春', 'costume' => '古装',
        'history'   => '历史', 'historical' => '历史', 'animation' => '动画', 'cartoon' => '动画', 'anime' => '动漫', 'documentary' => '纪录片',
        'variety'   => '综艺', 'reality' => '综艺', 'music' => '音乐', 'musical' => '音乐', 'sport' => '体育', 'sports' => '体育', 'disaster' => '灾难',
        'adventure' => '冒险', 'western' => '西部', 'inspirational' => '励志', 'biography' => '励志', 'short drama' => '短剧', 'short' => '短剧',
    ];

    public function __construct(
        private readonly ContentTaxonomyReader $taxonomy,
        private readonly AiJobService $aiJobService,
        private readonly AiBudgetGuard $budgetGuard,
        private readonly AiDriverInterface $driver,
    ) {
    }

    /**
     * @return array{ok: bool, msg: string, data: array<string, mixed>} data: subject script terms vod_name
     */
    public function preview(int $vodId, string $mode): array
    {
        $vod = $vodId > 0 ? $this->loadVod($vodId) : null;
        if ($vod === null) {
            return ['ok' => false, 'msg' => AivideoText::t('err_vod_not_found'), 'data' => []];
        }

        $msg = '';
        if ($mode === 'remote') {
            $data = ['subject' => self::subject($vod), 'script' => '', 'terms' => []];
        } elseif ($mode === 'llm') {
            $res  = $this->byLlm($vod);
            $data = $res['data'] ?? self::byTemplate($vod);
            $msg  = $res['msg'];
        } else {
            $data = self::byTemplate($vod);
        }

        return ['ok' => true, 'msg' => $msg, 'data' => $data + ['vod_name' => $vod['name']]];
    }

    /**
     * 影片字段（v10 列名去掉 `vod_` 前缀）。
     *
     * @return array<string, string>|null
     */
    private function loadVod(int $vodId): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('vod')->where('id', $vodId)->field('id,name,sub,year,area,blurb,content,score')->find();
        if ($row === null) {
            return null;
        }
        $people = Db::name('vod_person')->where('vod_id', $vodId)->whereIn('role', [1, 2])->order('sort', 'asc')->order('id', 'asc')->field('role,name')->select()->toArray();
        $names  = static fn (int $role): string => implode(',', array_column(array_filter($people, static fn (array $p): bool => (int) $p['role'] === $role), 'name'));

        return [
            'id'       => (string) $row['id'],
            'name'     => trim((string) $row['name']),
            'sub'      => trim((string) $row['sub']),
            'year'     => (int) $row['year'] > 0 ? (string) $row['year'] : '',
            'area'     => trim((string) $row['area']),
            'class'    => implode(',', $this->taxonomy->classNames(1, $vodId)),
            'tag'      => implode(',', $this->taxonomy->tagNames(1, $vodId)),
            'actor'    => $names(1),
            'director' => $names(2),
            'score'    => (float) $row['score'] > 0 ? (string) $row['score'] : '',
            'blurb'    => trim((string) $row['blurb']),
            'content'  => (string) ($row['content'] ?? ''),
        ];
    }

    /** @param array<string, string> $vod */
    private static function subject(array $vod): string
    {
        if ($vod['name'] === '') {
            return '';
        }

        return $vod['sub'] !== '' ? sprintf(AivideoText::t('tpl_subject_sub'), $vod['name'], $vod['sub']) : sprintf(AivideoText::t('tpl_title'), $vod['name']);
    }

    /**
     * v10 `ScriptBuilder::buildByTemplate()`。
     *
     * @param array<string, string> $vod
     *
     * @return array{subject: string, script: string, terms: array<int, string>}
     */
    private static function byTemplate(array $vod): array
    {
        $max      = self::maxChars();
        $join     = AivideoText::t('tpl_join');
        $actor    = self::firstOf($vod['actor'], 2);
        $director = self::firstOf($vod['director'], 1);
        // 简介多半自带结尾标点，句号由模板统一补，先剥掉。
        $blurb   = self::trimTail(self::clip(self::plain($vod['blurb'] !== '' ? $vod['blurb'] : $vod['content']), intdiv($max, 2)));
        $openers = [];
        for ($i = 1; $i <= 5; ++$i) {
            $openers[] = AivideoText::t('tpl_opener_' . $i);
        }

        $lines = [$openers[abs((int) $vod['id']) % count($openers)]];
        $meta  = [];
        if ($vod['year'] !== '') {
            $meta[] = sprintf(AivideoText::t('tpl_year'), $vod['year']);
        }
        if ($vod['area'] !== '') {
            $meta[] = $vod['area'];
        }
        if ($vod['class'] !== '') {
            $meta[] = str_replace([',', '，'], $join, $vod['class']);
        }
        if ($vod['name'] !== '') {
            $title   = sprintf(AivideoText::t('tpl_title'), $vod['name']);
            $lines[] = $meta !== []
                ? sprintf(AivideoText::t('tpl_line_meta'), $title, implode(AivideoText::t('tpl_meta_sep'), $meta))
                : sprintf(AivideoText::t('tpl_line_title'), $title);
        }
        if ($director !== '') {
            $lines[] = sprintf(AivideoText::t('tpl_director'), $director);
        }
        if ($actor !== '') {
            $lines[] = sprintf(AivideoText::t('tpl_actor'), $actor);
        }
        if ($blurb !== '') {
            $lines[] = sprintf(AivideoText::t('tpl_blurb'), $blurb);
        }
        if ($vod['score'] !== '') {
            $lines[] = sprintf(AivideoText::t('tpl_score'), $vod['score']);
        }
        $lines[] = AivideoText::t('tpl_closing');

        return [
            'subject' => self::subject($vod),
            'script'  => self::clip(implode(AivideoText::t('tpl_glue'), $lines), $max),
            'terms'   => self::pickTerms([$vod['class'], $vod['tag'], $vod['area']], 6),
        ];
    }

    /**
     * v10 `ScriptBuilder::buildByLlm()`：成功时 `data` 为结果，失败时 `data` 为 null、`msg` 为原因（调用方回落模板）。
     *
     * @param array<string, string> $vod
     *
     * @return array{msg: string, data: array{subject: string, script: string, terms: array<int, string>}|null}
     */
    private function byLlm(array $vod): array
    {
        $cfg = $this->aiJobService->scopeConfigFor(AiTaskBoardService::SCOPE);
        if ((string) $cfg['secret'] === '' || (string) $cfg['endpoint'] === '') {
            return ['msg' => AivideoText::t('err_llm_no_key'), 'data' => null];
        }

        $labels = explode('|', AivideoText::t('llm_fields'));
        $sep    = AivideoText::t('llm_field_sep');
        $parts  = [];
        foreach (['name', 'sub', 'year', 'area', 'class', 'director', 'actor'] as $i => $key) {
            if ($vod[$key] !== '' && isset($labels[$i])) {
                $parts[] = $labels[$i] . $sep . $vod[$key];
            }
        }
        $blurb = self::clip(self::plain($vod['blurb'] !== '' ? $vod['blurb'] : $vod['content']), self::maxChars() * 2);
        if ($blurb !== '' && isset($labels[7])) {
            $parts[] = $labels[7] . $sep . $blurb;
        }
        if ($parts === []) {
            return ['msg' => AivideoText::t('err_vod_empty'), 'data' => null];
        }

        try {
            $this->budgetGuard->assertDailyCallBudget(AiTaskBoardService::SCOPE);
            $result = $this->driver->complete(new AiCompletionRequest(
                endpoint: (string) $cfg['endpoint'],
                secret: (string) $cfg['secret'],
                model: (string) $cfg['model'],
                prompt: implode("\n", $parts),
                maxOutputTokens: $this->budgetGuard->clampOutputTokens((int) $cfg['max_output_tokens'], AiTaskBoardService::SCOPE),
                timeoutSeconds: (float) $cfg['timeout_seconds'],
                driver: (string) $cfg['driver'],
                systemPrompt: AivideoText::t('llm_system'),
            ));
        } catch (\Throwable $e) {
            return ['msg' => AivideoSafety::safeMessage(AivideoText::t('err_llm_failed') . '：' . $e->getMessage(), [(string) $cfg['secret']]), 'data' => null];
        }
        $this->aiJobService->recordSpend($this->aiJobService->costFor($result->outputTokens, AiTaskBoardService::SCOPE), AiTaskBoardService::SCOPE);

        $json = self::extractJson($result->text);
        if ($json === null) {
            return ['msg' => AivideoText::t('err_llm_bad_json'), 'data' => null];
        }
        $subject = trim(AivideoSafety::scalarText($json['subject'] ?? null));
        $script  = trim(AivideoSafety::scalarText($json['script'] ?? null));
        $terms   = [];
        foreach (is_array($json['terms'] ?? null) ? $json['terms'] : [] as $term) {
            $term = trim(AivideoSafety::scalarText($term));
            if ($term !== '') {
                $terms[] = $term;
            }
        }
        if ($script === '') {
            return ['msg' => AivideoText::t('err_llm_bad_json'), 'data' => null];
        }

        return ['msg' => '', 'data' => [
            'subject' => $subject !== '' ? $subject : self::subject($vod),
            'script'  => self::clip($script, self::maxChars() + 40),
            'terms'   => array_slice($terms !== [] ? $terms : self::pickTerms([$vod['class']], 6), 0, 6),
        ]];
    }

    /**
     * v10 `Terms::pick()`：每个提示先整串匹配，再按逗号、斜杠、空白拆开逐个匹配；一个都没有时用通用词。
     *
     * @param array<int, string> $hints
     *
     * @return array<int, string>
     */
    private static function pickTerms(array $hints, int $max): array
    {
        $out = [];
        foreach ($hints as $hint) {
            $hint = trim($hint);
            if ($hint === '') {
                continue;
            }
            self::collectTerms($hint, $out);
            foreach (preg_split('/[,，\/\s|]+/u', $hint) ?: [] as $part) {
                self::collectTerms($part, $out);
            }
        }

        return array_slice($out !== [] ? $out : self::FALLBACK_TERMS, 0, max(1, min(12, $max)));
    }

    /** @param array<int, string> $out */
    private static function collectTerms(string $word, array &$out): void
    {
        $word = trim($word);
        if ($word === '') {
            return;
        }
        $key = isset(self::TERM_MAP[$word]) ? $word : (self::TERM_ALIAS[$word] ?? self::TERM_ALIAS[strtolower($word)] ?? null);
        foreach ($key !== null ? self::TERM_MAP[$key] : [] as $term) {
            if (!in_array($term, $out, true)) {
                $out[] = $term;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private static function extractJson(string $text): ?array
    {
        $start = strpos($text, '{');
        $end   = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /** 口播稿字数上限：语言包 `tpl_max_chars`，不在 60-600 时取 180（v10 同）。 */
    private static function maxChars(): int
    {
        $n = (int) AivideoText::t('tpl_max_chars');

        return $n >= 60 && $n <= 600 ? $n : 180;
    }

    private static function firstOf(string $raw, int $n): string
    {
        $out = [];
        foreach (preg_split('/[,，\/|]+/u', trim($raw)) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
            if (count($out) >= $n) {
                break;
            }
        }

        return implode(AivideoText::t('tpl_join'), $out);
    }

    private static function plain(string $s): string
    {
        $s = strip_tags(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function trimTail(string $s): string
    {
        return trim((string) preg_replace('/[\x{3002}\x{FF01}\x{FF1F}\x{FF1B}\x{FF0C}\x{2026}.!?;,\s]+$/u', '', trim($s)));
    }

    /** 按字符截断，尽量停在 60% 之后的句读处（v10 `clip()`）。 */
    private static function clip(string $s, int $max): string
    {
        if ($s === '' || $max <= 0) {
            return '';
        }
        if (mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max, 'UTF-8');
        foreach (['。', '！', '？', '；', '，', '.', '!', '?', ';', ','] as $p) {
            $pos = mb_strrpos($cut, $p, 0, 'UTF-8');
            if ($pos !== false && $pos > $max * 0.6) {
                return mb_substr($cut, 0, $pos + 1, 'UTF-8');
            }
        }

        return $cut;
    }
}
