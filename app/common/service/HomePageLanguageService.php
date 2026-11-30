<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\PublishGate;
use think\exception\HttpException;
use think\facade\Config;
use think\Request;

final class HomePageLanguageService
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /** @return array{active_lang: string, default_lang: string, enabled_langs: array<int, string>, canonical: string, alternates: array<int, array{lang: string, href: string}>} */
    public function resolve(string $lang): array
    {
        $config       = $this->configService->get('lang');
        $defaultLang  = (string) $config['default'];
        $enabledLangs = array_values((array) $config['enabled']);

        if ($lang !== '' && (!in_array($lang, (array) Config::get('lang.allow_lang_list', []), true) || !in_array($lang, $enabledLangs, true))) {
            throw new HttpException(404); // ：勿硬编码英文，文案由 NotFoundPageService 走 web.page_not_found
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;

        return [
            'active_lang'   => $activeLang,
            'default_lang'  => $defaultLang,
            'enabled_langs' => $enabledLangs,
            'canonical'     => $activeLang === $defaultLang ? '/' : '/' . $activeLang,
            'alternates'    => array_map(
                static fn (string $enabledLang): array => ['lang' => $enabledLang, 'href' => $enabledLang === $defaultLang ? '/' : '/' . $enabledLang],
                $enabledLangs,
            ),
        ];
    }

    public function isFrontDoor(string $lang, Request $request): bool
    {
        return $lang === '' && PublishGate::isFrontDoor($request);
    }
}
