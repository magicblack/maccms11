<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\PageCacheInvalidator;
use think\facade\Db;
use Throwable;

final class SeoAiService
{
    private const LANGUAGES = [
        'zh-Hans' => 'Simplified Chinese', 'zh-Hant' => 'Traditional Chinese',
        'en'      => 'English', 'ja' => 'Japanese', 'ko' => 'Korean',
        'de'      => 'German', 'es' => 'Spanish', 'fr' => 'French', 'pt' => 'Portuguese',
    ];

    public function __construct(
        private readonly ConfigService $config,
        private readonly AiDriverInterface $driver,
        private readonly ContentTaxonomyReader $taxonomy,
        private readonly PageCacheInvalidator $cache,
    ) {
    }

    /** @return array<string,mixed> */
    public function prepare(int $mid, int $rid, string $lang): array
    {
        if (!isset(self::LANGUAGES[$lang])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $table = match ($mid) {
            1 => 'vod', 2 => 'art', 8 => 'manga', default => throw new ApiException(ErrorCode::ValidationFailed)
        };
        $row = Db::name($table)->where('id', $rid)->find();
        if (!is_array($row)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $name     = (string) ($row['name'] ?? '');
        $subtitle = (string) ($row['sub'] ?? '');
        $content  = strip_tags(str_replace('$$$', '', (string) ($row['content'] ?? '')));
        $classes  = $this->taxonomy->classNames($mid, $rid);
        $tags     = $this->taxonomy->tagNames($mid, $rid);
        $payload  = [
            'mid'          => $mid, 'rid' => $rid, 'obj_id' => $rid, 'lang' => $lang,
            'target_lang'  => self::LANGUAGES[$lang], 'target_language' => self::LANGUAGES[$lang],
            'name'         => $name, 'subtitle' => $subtitle,
            'blurb'        => (string) ($row['blurb'] ?? ''), 'content' => $content,
            'class'        => implode(',', $classes), 'tag' => implode(',', $tags),
            'year'         => (string) ($row['year'] ?? ''), 'area' => (string) ($row['area'] ?? ''),
            'content_lang' => (string) ($row['lang'] ?? ''),
            'site_name'    => (string) ($this->config->get('site')['name'] ?? ''),
        ];

        return $payload;
    }

    public function canGenerate(): bool
    {
        $cfg = $this->config->get('ai_seo');
        return (bool) ($cfg['enabled'] ?? false)
            && (string) ($cfg['api_key'] ?? '') !== ''
            && strtolower((string) ($cfg['provider'] ?? '')) === 'openai';
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{title:string,keywords:string,description:string,generation_status:string,source_hash:string}
     */
    public function fallback(array $payload): array
    {
        $site        = (string) ($payload['site_name'] ?? '');
        $title       = trim((string) ($payload['name'] ?? '') . ($site === '' ? '' : ' - ' . $site));
        $description = (string) ($payload['blurb'] ?? '');
        if (trim($description) === '') {
            $description = (string) ($payload['content'] ?? '');
        }
        $result = SeoAiNormalizer::normalize([
            'title'    => $title,
            'keywords' => implode(',', array_filter([
                $payload['name'] ?? '', $payload['subtitle'] ?? '', $payload['class'] ?? '',
                $payload['tag']  ?? '', $payload['year'] ?? '', $payload['area'] ?? '', $payload['content_lang'] ?? '',
            ])),
            'description' => $description,
        ]);
        return $this->persist($payload, $result, 2, '');
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{result:array{title:string,keywords:string,description:string,generation_status:string,source_hash:string},output_tokens:int}
     */
    public function generate(array $payload): array
    {
        if (!$this->canGenerate()) {
            return ['result' => $this->fallback($payload), 'output_tokens' => 0];
        }
        $cfg    = $this->config->get('ai_seo');
        $prompt = $this->prompt($payload);
        try {
            $response = $this->driver->complete(new AiCompletionRequest(
                endpoint: rtrim((string) ($cfg['api_base'] ?? ''), '/') . '/chat/completions',
                secret: (string) $cfg['api_key'],
                model: (string) ($cfg['model'] ?? 'gpt-4o-mini'),
                prompt: $prompt,
                maxOutputTokens: 512,
                timeoutSeconds: (float) ($cfg['timeout'] ?? 20),
                systemPrompt: 'Return strict JSON with keys title, keywords, description.',
                temperature: 0.4,
                jsonObject: true,
            ));
            $decoded = json_decode($response->text, true);
            if (!is_array($decoded) || SeoAiNormalizer::title($decoded['title'] ?? '') === '') {
                return ['result' => $this->fallback($payload), 'output_tokens' => $response->outputTokens];
            }
            return ['result' => $this->persist($payload, SeoAiNormalizer::normalize($decoded), 1, ''), 'output_tokens' => $response->outputTokens];
        } catch (Throwable) {
            return ['result' => $this->fallback($payload), 'output_tokens' => 0];
        }
    }

    /** @return array<string,mixed>|null */
    public function find(int $mid, int $rid, string $lang): ?array
    {
        $row = Db::name('seo_ai_result')->where(['mid' => $mid, 'rid' => $rid, 'lang' => $lang])->find();
        if (!is_array($row)) {
            return null;
        }
        return [
            'title'             => (string) $row['title'], 'keywords' => (string) $row['keywords'],
            'description'       => (string) $row['description'],
            'generation_status' => (int) $row['status'] === 1 ? 'generated' : 'fallback',
            'source_hash'       => (string) $row['source_hash'],
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array{title:string,keywords:string,description:string} $seo
     * @return array{title:string,keywords:string,description:string,generation_status:string,source_hash:string}
     */
    private function persist(array $payload, array $seo, int $status, string $error): array
    {
        $hash = sha1((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $cfg  = $this->config->get('ai_seo');
        $data = ['mid' => (int) $payload['mid'], 'rid' => (int) $payload['rid'], 'lang' => (string) $payload['lang'],
            'title'    => $seo['title'], 'keywords' => $seo['keywords'], 'description' => $seo['description'],
            'provider' => $status === 1 ? (string) ($cfg['provider'] ?? 'openai') : 'fallback',
            'model'    => (string) ($cfg['model'] ?? ''), 'source_hash' => $hash,
            'error'    => $error, 'status' => $status, 'updated_at' => date('Y-m-d H:i:s')];
        $query = Db::name('seo_ai_result')->where(['mid' => $data['mid'], 'rid' => $data['rid'], 'lang' => $data['lang']]);
        if ($query->find()) {
            $query->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            $data['obj_uuid']   = '';
            Db::name('seo_ai_result')->insert($data);
        }
        $this->cache->invalidateContent(match ((int) $payload['mid']) {
            1 => 'vod', 2 => 'art', 8 => 'manga', default => 'vod'
        }, (int) $payload['rid'], null);
        return ['title' => $seo['title'], 'keywords' => $seo['keywords'], 'description' => $seo['description'], 'generation_status' => $status === 1 ? 'generated' : 'fallback', 'source_hash' => $hash];
    }

    /** @param array<string,mixed> $payload */
    private function prompt(array $payload): string
    {
        return sprintf("Generate SEO metadata in %s for %s.\nName: %s\nSubtitle: %s\nCategory: %s\nTags: %s\nYear: %s\nArea: %s\nSynopsis: %s\nContent: %s", $payload['target_language'], $payload['mid'] === 1 ? 'a video' : ($payload['mid'] === 8 ? 'a comic' : 'an article'), $payload['name'], $payload['subtitle'], $payload['class'], $payload['tag'], $payload['year'], $payload['area'], mb_substr((string) $payload['blurb'], 0, 220), mb_substr((string) $payload['content'], 0, 350));
    }
}
