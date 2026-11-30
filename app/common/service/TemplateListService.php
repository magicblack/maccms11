<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\DynamicTemplatePackRegistry;
use think\App;

/**
 * 可用模板清单（阶段 12「后台管理全集」计划任务包 12G「模板与页面配置」，
 * 只出契约 + 最小后端支撑，边界声明见 `docs/contracts/admin-template.md`）。
 *
 * **清单来源**：`theme/` 目录（或 `config('theme.path')` 覆盖的目录——只在
 * 测试里注入夹具路径，生产环境恒为默认值）下的一级子目录名，每个子目录
 * 代表一个可选模板包。这是"读本地磁盘"，不是"写本地磁盘"：规范第四章的
 * 无状态铁律只禁止把状态写进节点本地磁盘；`theme/` 内容随镜像构建产出，
 * 多节点部署时各节点该目录内容必然一致（同一个镜像分发到各节点），因此
 * 读取它不构成无状态违规，清单在集群下天然一致，不需要任何跨节点同步
 * 机制。本类不写任何文件——不缓存扫描结果到本地磁盘，也暂不引入 Valkey
 * 缓存（浅层目录 `scandir()` 开销可忽略，未来目录项显著增多时可以加，但
 * 缓存内容依旧不得落地本地磁盘）。
 *
 * **白名单校验（防路径穿越）**：子目录名必须匹配 `^[A-Za-z0-9_-]{1,60}$`
 * 才计入清单，不匹配的目录名直接从结果中过滤掉（不报错、不中止扫描）。
 * 这同时是唯一的输入防线：`exists()` 只在候选字符串已经出现在这份
 * 白名单过滤过的清单里才返回真，本类从不把调用方传入的任意字符串当目录
 * 名去拼路径读文件系统（`list()` 只读 `basePath()`，不接受外部路径片段）。
 *
 * **符号链接容器化校验**：`is_dir()` 会跟随符号链接，只挡格式不挡链接——
 * 目录项本身是软链接、或路径中间某一段是软链接都能绕过白名单正则（正则
 * 只看名字，不看名字指向哪里）。因此 `list()` 对每个候选项都用
 * `realpath()` 解析真实路径，并要求解析结果仍落在扫描根目录
 * `realpath(basePath())` 之内，否则丢弃——即便链接目标本身是个目录、
 * 名字也合法（阶段 12「后台管理全集」计划任务包 12G 独立审核 D-1）。
 */
final class TemplateListService
{
    private const NAME_PATTERN = '/^[A-Za-z0-9_-]{1,60}\z/';

    public function __construct(private readonly App $app, private readonly DynamicTemplatePackRegistry $dynamicRegistry)
    {
    }

    /**
     * 内建静态包（`theme/`）与动态模板包（对象存储，阶段 19「模板/主题
     * 管理」计划任务包 TPL-1）两条存储路径合并成一份清单（设计文档第
     * 3.1 节「权威数据源仍然是 `theme/` 目录 + 对象存储两者并存，不是
     * 二选一」）。同名时以动态来源为准——`TemplatePackageService` 把
     * 内建包"提升"为动态包后，`theme/{dir}/` 原始文件仍然物理存在于
     * 镜像里，但渲染/浏览一律改走对象存储那一份（详见
     * `app\common\service\template\TemplatePackageService` 类文档）。
     *
     * @return array<int, string>
     */
    public function list(): array
    {
        $names = array_unique([...$this->builtinList(), ...$this->dynamicRegistry->list()]);
        sort($names);

        return $names;
    }

    /**
     * 仅内建静态包（`theme/` 一级子目录）——`TemplatePackageService`
     * 判断"某个名字是否已经是动态来源、是否需要从 `theme/` 提升"时要用
     * 到只看内建包这一份，不能用合并后的 {@see list()}（那会把已经提升
     * 过的动态包也当成"内建包仍然存在"）。
     *
     * @return array<int, string>
     */
    public function builtinList(): array
    {
        // realpath() 对不存在的路径返回 false；按"清单为空"处理，不抛异常，
        // 与原有"扫描目录不存在时 list() 返回空数组"语义保持一致。
        $realBase = realpath($this->basePath());
        if ($realBase === false) {
            return [];
        }

        $entries = scandir($realBase);
        if ($entries === false) {
            return [];
        }

        $names = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $entry) !== 1) {
                continue;
            }

            $realCandidate = realpath($realBase . DIRECTORY_SEPARATOR . $entry);
            if ($realCandidate === false || !is_dir($realCandidate)) {
                continue;
            }
            // 容器化校验：解析后的真实路径必须仍在扫描根目录之内，否则说明
            // 目录项本身或路径中间某一段是指向外部的符号链接，即便名字合法、
            // 链接目标也是目录，也一律丢弃（见上方类注释「符号链接容器化校验」）。
            if (!str_starts_with($realCandidate, $realBase . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $names[] = $entry;
        }

        sort($names);

        return $names;
    }

    /**
     * 内建包在磁盘上的根目录（realpath）。PB 薄壳在 `page-builder-kit/presets/_shared/starter`，不在 `theme/`。
     */
    public function builtinPackRoot(string $name): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }

        $realBase = realpath($this->basePath());
        if ($realBase === false) {
            return null;
        }

        return $this->packRootUnderBase($realBase, $name);
    }

    public function exists(string $name): bool
    {
        return in_array($name, $this->list(), true);
    }

    /**
     * 模板包名字段的通用两段校验（阶段 18W「多站（站群）能力」计划任务包
     * 18W-3，设计文档第 5 节：`ConfigService` 的 `template.active`/
     * `template.mobile_active` 与 `site` 表的 `template_dir`/
     * `mob_template_dir` 四处字段规则完全一致，抽成同一个共享函数，避免
     * 写四份容易漂移的重复校验）。空串＝未设置，直接放行；格式不合法
     * （不匹配 `isValidName()` 白名单）422 `validation_failed`；格式合法
     * 但不在 `list()` 当前清单内 422 `template_invalid`（复用既有码）。
     */
    public function assertValidOrEmpty(string $value): void
    {
        if ($value === '') {
            return;
        }

        if (!self::isValidName($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$this->exists($value)) {
            throw new ApiException(ErrorCode::TemplateInvalid);
        }
    }

    /**
     * 名称格式白名单，供 `ConfigService` 在落库前先做形状校验（格式不合法
     * 复用通用 `validation_failed`，不单独开码；格式合法但不在清单内才是
     * `template_invalid`，两者是不同性质的错误，见 `docs/contracts/
     * admin-template.md`）。
     */
    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * 扫描根目录的真实路径（供 `ThemeRenderer` 复用，两者必须认定同一个
     * "theme/" 才不会出现"清单说存在，实际渲染却找不到"的不一致——阶段
     * 18L「前台默认主题」L1）。
     */
    public function basePath(): string
    {
        // 走 `$this->app->config` 而不是 `Config` 静态门面：门面绑定的是"当前"
        // 容器实例，Feature 用例跑过之后它会被换掉，于是测试 helper 往
        // `testApp()` 写的 `theme.path` 在这里读不到（落回 `theme/` 默认值、
        // realpath 失败、list() 返回空）。本类已持有 `$this->app`
        // （`getRootPath()` 就是这么用的），读配置也走同一个实例才自洽。
        $configured = (string) $this->app->config->get('theme.path', '');

        return $configured !== '' ? $configured : $this->app->getRootPath() . 'theme';
    }

    private function packRootUnderBase(string $realBase, string $name): ?string
    {
        $realCandidate = realpath($realBase . DIRECTORY_SEPARATOR . $name);
        if ($realCandidate === false || !is_dir($realCandidate)) {
            return null;
        }
        if (!str_starts_with($realCandidate, $realBase . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $realCandidate;
    }
}
