<?php

declare(strict_types=1);

namespace plugin\lulutheme\controller;

use app\common\service\plugin\lulutheme\LuluThemeConfig;
use app\common\service\plugin\lulutheme\LuluThemeText;
use app\Request;
use think\Response;

/**
 * AI 专页：中心 / 创作 / 案例。
 *
 * 工具目录：仓库内没有对应 CMS 列表接口，因此保留本地排版目录
 * （id 43 在线；72250054 / 117759402 走下线态）。
 * 案例列表读配套配置 plugin.lulutheme.ai_cases（media_rows），留空不展示、不写死素材。
 * 出图走已有会员文生图：POST /api/ai/images、GET /api/ai/images/{id}、GET /api/ai/images/statuses。
 */
final class Ai extends Base
{
    /** 已知有效工具 id（演示） */
    private const ONLINE_TOOL_IDS = ['43'];

    /** 明确走下线态的演示 id */
    private const OFFLINE_TOOL_IDS = ['72250054', '117759402'];

    public function index(Request $request): Response
    {
        $toolId = trim((string) $request->param('tool', '43'));
        if ($toolId === '') {
            $toolId = '43';
        }
        $view = trim((string) $request->param('view', ''));

        $tool   = $this->resolveTool($toolId);
        $online = $tool !== null;

        return $this->render('ai/index', [
            'tool_id'     => $toolId,
            'tool'        => $tool ?? $this->offlineToolStub($toolId),
            'tool_online' => $online,
            'view'        => $view !== '' ? $view : 'tools',
            'tools'       => $this->demoTools(),
            'cases'       => $online ? $this->configuredCases($tool) : [],
            'price'       => $online ? 1 : null,
        ]);
    }

    public function create(Request $request): Response
    {
        $toolId = trim((string) $request->param('id', '43'));
        if ($toolId === '') {
            $toolId = '43';
        }
        $tool   = $this->resolveTool($toolId);
        $online = $tool !== null;

        return $this->render('ai/create', [
            'tool_id'     => $toolId,
            'tool'        => $tool ?? $this->offlineToolStub($toolId),
            'tool_online' => $online,
            'prompt'      => '',
            'price'       => $online ? 1 : null,
        ]);
    }

    public function cases(Request $request): Response
    {
        $toolId = trim((string) $request->param('id', '43'));
        if ($toolId === '') {
            $toolId = '43';
        }
        $tool   = $this->resolveTool($toolId);
        $online = $tool !== null;

        return $this->render('ai/cases', [
            'tool_id'     => $toolId,
            'tool'        => $tool ?? $this->offlineToolStub($toolId),
            'tool_online' => $online,
            'cases'       => $online ? $this->configuredCases($tool) : [],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveTool(string $toolId): ?array
    {
        if ($toolId === '' || in_array($toolId, self::OFFLINE_TOOL_IDS, true)) {
            return null;
        }
        foreach ($this->demoTools() as $t) {
            if ((string) ($t['id'] ?? '') === $toolId) {
                return $t;
            }
        }
        if (!in_array($toolId, self::ONLINE_TOOL_IDS, true)) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function offlineToolStub(string $toolId): array
    {
        return [
            'id'          => $toolId,
            'name'        => LuluThemeText::t('ui_unknown_tool', $this->activeLang()),
            'description' => '',
            'online'      => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function demoTools(): array
    {
        $lang = $this->activeLang();

        return [
            [
                'id'          => '43',
                'name'        => LuluThemeText::t('ui_ai_image_name', $lang),
                'description' => LuluThemeText::t('ui_ai_image_desc', $lang),
                'online'      => true,
                'price'       => 1,
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $tool
     *
     * @return list<array<string, mixed>>
     */
    private function configuredCases(?array $tool): array
    {
        $toolId = trim((string) ($tool['id'] ?? '43'));
        if ($toolId === '') {
            $toolId = '43';
        }
        $fallback = LuluThemeText::t('ui_ai_image_name', $this->activeLang());
        $name     = trim((string) ($tool['name'] ?? $fallback));
        if ($name === '') {
            $name = $fallback;
        }

        /** @var LuluThemeConfig $cfg */
        $cfg = app(LuluThemeConfig::class);

        return $cfg->aiCases('/ai/create/' . $toolId, $name);
    }
}
