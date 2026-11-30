<?php

declare(strict_types=1);

namespace app\common\service\template;

use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\Binary\HasEveryBinary;
use Twig\Node\Expression\Binary\HasSomeBinary;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Node;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;

/**
 * 在线编辑单文件保存的安全闸门（阶段 19「模板/主题管理」计划任务包
 * TPL-1，设计文档第 3.2 节）。
 *
 * "四道检查"（contract/compile/calls/smoke）本身定义在设计文档第 1.4
 * 节（`ThemeGate`/`ThemeContract` 主题校验闸，AI 产线与市场安装共用的
 * 最后一道关卡）——这是设计文档自己的规格，不是"v10 有、v11 照抄"的
 * 移植关系。设计文档第 3.2 节针对"在线编辑单文件保存"这一个更窄的场景
 * 已经明确把范围收到"至少 contract + compile 两道"，本类就是这条设计
 * 决策的落地，不是实现阶段自行减配。
 *
 * **本包范围内的两道**（设计文档 3.2 节："在线编辑保存单个文件时，跑
 * 一次该文件所属模板包的 ThemeGate（至少 contract + compile 两道）"）：
 *
 * 1. **contract**：字符串正则扫描，命中即拒绝（不是过滤后保存）。名单
 *    照抄 v10 `ThemeContract` 点名的禁用构造子集（1.4 节）：`{% use %}`、
 *    `|sort`、`{% sandbox %}`、`template_from_string(`、`source(`、
 *    `dump(`——**不用** v10 `Template::info()` 那份给 taglib 引擎设计的
 *    PHP 关键字黑名单（`<\?`/`eval`/`system` 等），那是给"模板引擎本身
 *    不够安全"的补丁；v11 Twig 引擎的防线是下面的 compile 阶段真正的
 *    语法/沙箱校验，不是字符串黑名单，3.2 节已经论证过这一点。
 * 2. **compile**：真实**渲染**一次（`Environment::render()`，不是只
 *    `compile()`——理由见 {@see checkCompile()} 方法文档的「必须真正
 *    渲染」一节，这是实测踩过的坑），用**官方 `SandboxExtension` 强制
 *    全局沙箱**（而不是自己再发明一套黑名单）——policy 只放行下面枚举
 *    的核心安全构造，未登记的标签/过滤器/函数一律在渲染那一刻被
 *    `Twig\Sandbox\SecurityError` 拦下。这与 contract 阶段的正则扫描
 *    有意重叠（例如 `|sort`/`{% use %}` 两道都会拦），是纵深防御，不是
 *    重复劳动——沙箱能拦下正则扫描永远拦不住的"同义变形"攻击（如
 *    `constant('...')` 读任意 PHP 常量，规则本身不含在 contract 名单
 *    里，只有沙箱的"未登记函数一律拒绝"能挡住）。空数据上下文渲染时，
 *    `SecurityPolicy` 的对象方法/属性访问限制（构造函数第 3/4 个参数）
 *    自然也生效——本仓库传给 Twig 的渲染上下文（`ThemeRenderer::
 *    render()`）目前全部是数组，从不传对象，两个参数目前恒传空数组，
 *    是"当前用不上但配置正确、真正渲染时也会生效"，不是摆设。
 *
 * **本包不做的两道**（设计文档第 1.4 节定义的四道检查里另外两道，第
 * 3.2 节允许在线编辑场景不做，明确列为范围外，理由见设计文档「实现
 * 记录」一节）：
 *
 * - **calls**（函数白名单， 已实现）：真实渲染环境会加载 `ThemeExtension`，
 *   它登记了 `theme()`、`asset()`、`url_type()` 等函数与若干过滤器；闸门用
 *   {@see ThemeGateStubExtension}（同名、无副作用的桩）让沙箱认识这些名字，
 *   策略白名单由桩自身的名单追加。未登记的函数仍被拒。
 * - **smoke**（整包冒烟渲染， 已实现）：由 {@see runPackage()} 负责；
 *   单文件在线编辑场景（{@see run()}）仍不做——"整包能否渲染"是市场安装 /
 *   AI 生成的准入判断，不是"改一个文件"该负责的，纳入会把单文件保存的成本
 *   放大到渲染包内页面。
 */
final class ThemeGate
{
    /**
     * @var array<string, string>
     */
    private const FORBIDDEN_PATTERNS = [
        '/\{%-?\s*use\b/'             => 'forbidden_construct: {% use %}',
        '/\|\s*sort\b/'               => 'forbidden_construct: |sort',
        '/\{%-?\s*sandbox\b/'         => 'forbidden_construct: {% sandbox %}',
        '/template_from_string\s*\(/' => 'forbidden_construct: template_from_string()',
        '/\bsource\s*\(/'             => 'forbidden_construct: source()',
        '/\bdump\s*\(/'               => 'forbidden_construct: dump()',
    ];

    /** Twig 核心标签里公认安全、模板作者正常写法会用到的子集（不含 `use`/`sandbox`/`guard`/`deprecated`/`flush`/`types`）。 */
    private const ALLOWED_TAGS = ['if', 'for', 'block', 'set', 'extends', 'include', 'embed', 'with', 'autoescape', 'apply', 'do', 'from', 'import', 'macro'];

    /**
     * `raw` 只是关闭自动转义（出厂主题大量用它输出已过滤的 HTML 片段），不执行任何东西。
     *
     * `map` / `filter`：出厂主题首页就用 `|filter(r => ...)|map(r => ...)`。它们历史上是 Twig 沙箱逃逸的入口（传入 `'system'` 之类的字符串
     * 可调用对象），但 Twig 3.29 在沙箱模式下只接受箭头函数（`Closure`），传字符串可调用对象直接抛 `RuntimeError`（`CoreExtension::checkArrowInSandbox()`），
     * 本类的 compile 阶段是强制全局沙箱，所以放行的只是箭头函数用法——`ThemeGateTest` 里 `map('abs')` 等字符串回调的用例仍然被拒。
     * 仍然排除：`sort`（contract 阶段另有正则拦截）、`reduce` / `find` / `invoke` 等。
     */
    private const ALLOWED_FILTERS = [
        'escape', 'e', 'date', 'date_modify', 'format', 'replace', 'number_format', 'abs', 'round',
        'raw', 'map', 'filter', 'url_encode', 'json_encode', 'convert_encoding', 'title', 'capitalize', 'upper', 'lower',
        'striptags', 'trim', 'nl2br', 'spaceless', 'join', 'split', 'merge', 'batch', 'column',
        'reverse', 'length', 'slice', 'first', 'last', 'default', 'keys', 'shuffle',
    ];

    /** 不含 `constant`（任意 PHP 常量读取）、`source`/`include`/`include_only`（动态加载，已由 contract 阶段 `source(` 与标签级 `include` 分别处理）、`enum`/`enum_cases`。 */
    private const ALLOWED_FUNCTIONS = ['parent', 'block', 'attribute', 'max', 'min', 'range', 'cycle', 'random', 'date'];

    /**
     * 回调参数在沙箱里只接受箭头函数的过滤器（Twig 3.29 `CoreExtension::checkArrow()` 的全部调用点，运算符 `has some` / `has every` 另见
     * {@see collectNonArrowCallables()}）。沙箱的这道检查发生在**运行时**，闸门只用空数据渲染一次，没执行到的分支不会被检查，而线上
     * `ThemeRenderer` 不挂沙箱——所以 compile 阶段另对 AST 做静态检查，不依赖分支是否执行。
     */
    private const ARROW_ONLY_FILTERS = ['map', 'filter', 'reduce', 'sort', 'find'];

    /** 整包冒烟渲染的页面（相对包根）。 */
    private const SMOKE_PAGES = ['html/index/index.twig', 'html/type/index.twig', 'html/vod/detail.twig'];

    public function run(string $content): ThemeGateResult
    {
        $contract = $this->checkContract($content);
        if (!$contract->passed) {
            return $contract;
        }

        return $this->checkCompile($content);
    }

    /**
     * 整包闸门：对包内每个 `.twig` 依次走 {@see run()}（contract + compile，错误信息带上 relpath），
     * 全部通过后对包里存在的 `html/index/index`、`html/type/index`、`html/vod/detail` 三个页面各做一次冒烟渲染：包文件全部放进内存的
     * `ArrayLoader`（模板名 = `{packName}/{relpath}`，与真实渲染 `DynamicPackTwigLoader` 的命名一致），加载桩扩展，空数据，`strict_variables`
     * 保持关闭（未定义变量按空处理）。缺页面不算失败；`LoaderError`（include / extends 的目标不存在）、语法错误、沙箱违规都算失败。
     *
     * @param array<string, string> $files relpath => 内容
     */
    public function runPackage(array $files, string $packName): ThemeGateResult
    {
        $errors = [];
        foreach ($files as $relpath => $content) {
            if (!str_ends_with((string) $relpath, '.twig')) {
                continue;
            }
            $result = $this->run($content);
            if (!$result->passed) {
                foreach ($result->errors as $error) {
                    $errors[] = $relpath . ': ' . $error;
                }
            }
        }
        if ($errors !== []) {
            return ThemeGateResult::fail($errors);
        }

        $templates = [];
        foreach ($files as $relpath => $content) {
            if (str_ends_with((string) $relpath, '.twig')) {
                $templates[$packName . '/' . $relpath] = $content;
            }
        }

        foreach (self::SMOKE_PAGES as $page) {
            if (!array_key_exists($page, $files)) {
                continue;
            }
            $twig = new Environment(new ArrayLoader($templates));
            $twig->addExtension(new ThemeGateStubExtension());
            $twig->addExtension(new SandboxExtension($this->policy(), true));
            try {
                $twig->render($packName . '/' . $page, []);
            } catch (SecurityError $e) {
                $errors[] = $page . ': smoke_sandbox_violation: ' . $e->getMessage();
            } catch (TwigError $e) {
                $errors[] = $page . ': smoke_error: ' . $e->getMessage();
            }
        }

        return $errors === [] ? ThemeGateResult::ok() : ThemeGateResult::fail($errors);
    }

    /**
     * 沙箱策略：核心安全构造 + 与 `ThemeExtension` 同名的桩函数 / 过滤器。
     */
    private function policy(): SecurityPolicy
    {
        $policy = new SecurityPolicy(
            self::ALLOWED_TAGS,
            array_merge(self::ALLOWED_FILTERS, ThemeGateStubExtension::filterNames()),
            [],
            [],
            array_merge(self::ALLOWED_FUNCTIONS, ThemeGateStubExtension::functionNames()),
        );
        $policy->setStrict(true);

        return $policy;
    }

    public function checkContract(string $content): ThemeGateResult
    {
        $errors = [];
        foreach (self::FORBIDDEN_PATTERNS as $pattern => $label) {
            if (preg_match($pattern, $content) === 1) {
                $errors[] = $label;
            }
        }

        return $errors === [] ? ThemeGateResult::ok() : ThemeGateResult::fail($errors);
    }

    /**
     * **必须真正渲染，只 `load()`/`compile()` 不够**（实测踩过的坑，
     * 记录下来避免重犯）：Twig 编译产物里沙箱的标签/过滤器/函数检查
     * （`checkSecurity()`）被编译成模板类的一个**普通方法**，由基类
     * `Twig\Template::ensureSecurityChecked()` 在 `display()`/`render()`
     * **内部**调用——`load()` 只编译并实例化模板类，从不调用
     * `display()`/`render()`，因此从不触发这个检查方法，即使把
     * `SandboxExtension` 正确接好，`load()` 也会对任何内容一律放行
     * （这就是本类最初的实现方式，实测发现 `constant()`/`map()`/
     * `reduce()` 等明确不在白名单里的构造全部被放过，逐份 dump 编译后
     * 的 PHP 源码才定位到根因）。
     *
     * 因此本方法必须调用 `render()`。副作用是 `{% extends %}`/
     * `{% include %}` 引用的目标（在线编辑场景下是**同一个模板包内的
     * 另一个文件**，本方法只拿到被编辑的这一个文件，天然拿不到）如果
     * 用真正的 `ArrayLoader` 会在渲染时因为"目标模板不存在"直接
     * `LoaderError`——这不是我们想检测的问题（那是"整包能不能渲染"，
     * 属于设计文档第 1.4 节四道检查里的 smoke 阶段，第 3.2 节允许在线
     * 编辑场景不做，本类明确不做，见类文档）。
     * 解法是 {@see FallbackLoader}：本文件自身按真实内容加载，任何
     * *其它* 名字（extends/include 的目标）一律返回空模板——只要那些
     * 目标名字本身不违反沙箱策略（空内容不含任何标签/过滤器/函数，
     * 天然通过），渲染就能顺利跑完，本方法真正要验证的"当前这一个文件
     * 自己的构造是否安全"不受影响。
     */
    public function checkCompile(string $content): ThemeGateResult
    {
        $twig = new Environment(new ThemeGateFallbackLoader($content));
        $twig->addExtension(new ThemeGateStubExtension());

        $policy = $this->policy();
        $twig->addExtension(new SandboxExtension($policy, true));

        try {
            $twig->render(ThemeGateFallbackLoader::GATE_TEMPLATE_NAME, []);
            // 渲染只检查到执行过的分支，其余分支靠静态检查
            $errors = [];
            $this->collectNonArrowCallables($twig->parse($twig->tokenize(new Source($content, ThemeGateFallbackLoader::GATE_TEMPLATE_NAME))), $errors);
            if ($errors !== []) {
                return ThemeGateResult::fail($errors);
            }
        } catch (SecurityError $e) {
            return ThemeGateResult::fail(['sandbox_violation: ' . $e->getMessage()]);
        } catch (TwigError $e) {
            return ThemeGateResult::fail(['compile_error: ' . $e->getMessage()]);
        }

        return ThemeGateResult::ok();
    }

    /**
     * 遍历整棵 AST（含宏、块、条件与循环体），回调型过滤器的第一个参数、`has some` / `has every` 的右操作数必须是箭头函数字面量。
     *
     * @param list<string> $errors
     */
    private function collectNonArrowCallables(Node $node, array &$errors): void
    {
        if ($node instanceof FilterExpression && in_array($node->getAttribute('name'), self::ARROW_ONLY_FILTERS, true)) {
            foreach ($node->getNode('arguments') as $argument) {
                if (!$argument instanceof ArrowFunctionExpression) {
                    $errors[] = sprintf('non_arrow_callable: |%s 的回调必须是箭头函数（第 %d 行）', $node->getAttribute('name'), $node->getTemplateLine());
                }
                break;
            }
        }
        if (($node instanceof HasSomeBinary || $node instanceof HasEveryBinary) && !$node->getNode('right') instanceof ArrowFunctionExpression) {
            $errors[] = sprintf('non_arrow_callable: has some / has every 的右侧必须是箭头函数（第 %d 行）', $node->getTemplateLine());
        }
        foreach ($node as $child) {
            $this->collectNonArrowCallables($child, $errors);
        }
    }
}
