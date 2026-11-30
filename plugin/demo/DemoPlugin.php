<?php

declare(strict_types=1);

namespace plugin\demo;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\plugin\PluginRoutesInterface;
use RuntimeException;
use think\Request;

/**
 * 阶段 18「插件体系」计划任务包 18A 交付的参考/测试夹具插件（不是任何
 * 真实产品功能，见 `PluginRegistry` 类文档）。
 *
 * 作用两个：
 * 1. 给 18B～18E 插件作者看的最小可运行参考实现——如何实现
 *    `PluginInterface`、如何声明配置字段、迁移文件放在哪。
 * 2. 供 18A 自己的测试当夹具：`migrationsPath()` 下有一个真实的可逆
 *    迁移（`plugin_demo_note` 表），用于验收标准 5（安装→卸载→再安装
 *    三连，数据表默认保留）与 13（迁移三连）；`handle()` 上的几个
 *    `public static` 开关供测试做故障注入（验收标准 7：非阻断式钩子
 *    异常隔离、耗时预算耗尽后跳过后续插件）。这些开关默认值都是"不
 *    介入"，生产环境不设置就不会有任何影响。
 */
final class DemoPlugin implements PluginInterface, PluginRoutesInterface
{
    /** 仅供测试：为 true 时 handle() 抛异常。 */
    public static bool $shouldThrow = false;

    /** 仅供测试：抛异常时使用的消息——测试应该塞一个本次运行唯一的
     *  字符串进去，再去日志里找这个 needle（不要用固定文案，见
     *  「日志断言的 needle 必须每次运行唯一」）。 */
    public static string $throwMessage = 'demo plugin forced failure';

    /** 仅供测试：>0 时 handle() 先 usleep 这么多毫秒，用于测试
     *  `HookDispatcher` 的耗时预算。 */
    public static int $sleepMs = 0;

    /** 仅供测试：每次 handle() 被真正调用都会自增。 */
    public static int $callCount = 0;

    /** 仅供测试（独立审核第一轮 P1 返工：钩子覆盖空白）：hooks() 额外声明
     *  监听的钩子点，与 HOOK_USER_AFTER_REGISTER 合并返回，供测试临时
     *  验证其它钩子点的埋点是否真实生效。默认空，不影响生产行为。
     *
     * @var array<int, string>
     */
    public static array $extraHooks = [];

    /** 仅供测试：handle() 按当前 $hookPoint 从这里取返回值（未命中则
     *  返回 null），供测试构造任意钩子点的插件返回值（含返回 false）。
     *
     * @var array<string, mixed>
     */
    public static array $responses = [];

    /** 仅供测试：非 null 时 routes() 返回它，供测试声明冲突/非法路由。
     *
     * @var list<array{method: string, path: string, handler: array{0: class-string, 1: string}}>|null
     */
    public static ?array $routesOverride = null;

    /** 仅供测试：domain() 的返回值。 */
    public static ?string $domainOverride = null;

    public static function resetTestState(): void
    {
        self::$routesOverride = null;
        self::$domainOverride = null;
        self::$shouldThrow    = false;
        self::$throwMessage   = 'demo plugin forced failure';
        self::$sleepMs        = 0;
        self::$callCount      = 0;
        self::$extraHooks     = [];
        self::$responses      = [];
    }

    public function slug(): string
    {
        return 'demo';
    }

    public function name(): string
    {
        return '18A 参考插件（demo）';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'cmsai';
    }

    public function hooks(): array
    {
        return array_unique(array_merge([PluginRegistry::HOOK_USER_AFTER_REGISTER], self::$extraHooks));
    }

    public function configFields(): array
    {
        return [
            'enabled'  => ['type' => 'bool', 'default' => false, 'public' => false],
            'greeting' => ['type' => 'string', 'default' => 'hello', 'public' => false, 'max' => 100],
            'token'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            // ：通用配置表单夹具——一个 enum、一个有范围的 int，带按语言的展示文案（PluginConfigSchemaService）。
            'mode' => ['type'   => 'enum', 'default' => 'a', 'public' => false, 'options' => ['a', 'b'],
                'label'         => ['zh-Hans' => '模式', 'zh-Hant' => '模式', 'en' => 'Mode', 'ja' => 'モード', 'ko' => '모드', 'de' => 'Modus', 'es' => 'Modo', 'fr' => 'Mode', 'pt' => 'Modo'],
                'option_labels' => [
                    'a' => ['zh-Hans' => '甲', 'zh-Hant' => '甲', 'en' => 'Option A', 'ja' => '選択肢 A', 'ko' => '옵션 A', 'de' => 'Option A', 'es' => 'Opción A', 'fr' => 'Option A', 'pt' => 'Opção A'],
                    'b' => ['zh-Hans' => '乙', 'zh-Hant' => '乙', 'en' => 'Option B', 'ja' => '選択肢 B', 'ko' => '옵션 B', 'de' => 'Option B', 'es' => 'Opción B', 'fr' => 'Option B', 'pt' => 'Opção B'],
                ]],
            'level' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1, 'max' => 10,
                'label'        => ['zh-Hans' => '等级', 'zh-Hant' => '等級', 'en' => 'Level', 'ja' => 'レベル', 'ko' => '레벨', 'de' => 'Stufe', 'es' => 'Nivel', 'fr' => 'Niveau', 'pt' => 'Nível'],
                'help'         => ['zh-Hans' => '1 到 10', 'zh-Hant' => '1 到 10', 'en' => '1 to 10', 'ja' => '1 から 10', 'ko' => '1부터 10까지', 'de' => '1 bis 10', 'es' => 'De 1 a 10', 'fr' => 'De 1 à 10', 'pt' => 'De 1 a 10']],
        ];
    }

    /** 参考写法：声明一条前台路由，对应 v10 插件 config 的 `rewrite`。 */
    public function routes(): array
    {
        return self::$routesOverride ?? [
            ['method' => 'GET', 'path' => '/demo/hello', 'handler' => [self::class, 'hello']],
        ];
    }

    public function domain(): ?string
    {
        return self::$domainOverride;
    }

    /** `GET /demo/hello` 的处理方法：返回固定文本，带上路径变量便于测试断言。 */
    public function hello(Request $request): string
    {
        return 'demo plugin hello ' . (string) $request->param('name', '');
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|false|null
    {
        self::$callCount++;

        if (self::$sleepMs > 0) {
            usleep(self::$sleepMs * 1000);
        }

        if (self::$shouldThrow) {
            throw new RuntimeException(self::$throwMessage);
        }

        return self::$responses[$hookPoint] ?? null;
    }

    /**  用例：非 public 的方法不能当 handler。 */
    protected function secretHandler(): string
    {
        return 'secret';
    }
}
