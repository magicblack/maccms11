<?php

declare(strict_types=1);

namespace app\common\service\plugin;

use app\common\plugin\PluginRegistry;
use app\common\service\ConfigService;
use think\Lang;

/**
 * 插件配置读取：生效值 + 字段定义（，照 v10 `Addon::config` 按插件自身声明渲染任意插件的配置表单，
 * `application/admin/controller/Addon.php:30-87`）。
 *
 * 字段定义来自插件 `configFields()`（与 `ConfigService` 校验用的是同一份），展示键 `label`/`help`/`option_labels`
 * 可为字符串或 `{语言: 文案}`，按当前后台语言取值，缺失依次回落 `en`、`zh-Hans`、映射里第一项；都没有时 `label`
 * 用字段键、选项文案用选项值、`help` 为空串。
 */
final class PluginConfigSchemaService
{
    private const FALLBACK_LANGS = ['en', 'zh-Hans'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Lang $lang,
    ) {
    }

    /**
     * @return array{values: array<string, mixed>, schema: array<int, array<string, mixed>>}
     */
    public function show(string $slug): array
    {
        // 市场插件的字段定义要在加载上下文里读（`PluginRegistry::withConfigContext()`），与读值共用同一次加载。
        return PluginRegistry::withConfigContext($slug, function () use ($slug): array {
            $values = $this->configService->getForAdmin('plugin.' . $slug);
            $schema = [];
            foreach (PluginRegistry::configFieldsFor($slug) ?? [] as $key => $field) {
                $schema[] = $this->describe((string) $key, $field);
            }

            return ['values' => $values, 'schema' => $schema];
        });
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    private function describe(string $key, array $field): array
    {
        $type    = (string) $field['type'];
        $labels  = is_array($field['option_labels'] ?? null) ? $field['option_labels'] : [];
        $options = [];
        if ($type === 'enum') {
            foreach ((array) ($field['options'] ?? []) as $value) {
                $value     = (string) $value;
                $options[] = ['value' => $value, 'label' => $this->text($labels[$value] ?? null) ?? $value];
            }
        }
        $isIntLike = $type === 'int' || $type === 'type_id';

        $out = [
            'key'        => $key,
            'type'       => $type,
            'label'      => $this->text($field['label'] ?? null) ?? $key,
            'help'       => $this->text($field['help'] ?? null)  ?? '',
            'required'   => ($field['required'] ?? false) === true,
            'default'    => $field['default'] ?? null,
            'min'        => $isIntLike  && isset($field['min']) ? (int) $field['min'] : null,
            'max'        => $isIntLike  && isset($field['max']) ? (int) $field['max'] : null,
            'max_length' => !$isIntLike && isset($field['max']) ? (int) $field['max'] : null,
            'options'    => $options,
            'secret'     => ($field['secret'] ?? false) === true,
        ];
        if ($type === 'type_id') {
            $out['mid'] = isset($field['mid']) ? (int) $field['mid'] : 1;
            if (($field['multiple'] ?? false) === true) {
                $out['multiple'] = true;
            }
        }
        if (array_key_exists('group', $field)) {
            $out['group'] = $this->text($field['group']) ?? '';
        }
        if (isset($field['pair']) && is_string($field['pair']) && $field['pair'] !== '') {
            $out['pair'] = $field['pair'];
        }

        return $out;
    }

    /** 字符串原样返回；语言映射按当前语言 → en → zh-Hans → 第一项取值；其它（含空映射）返回 null。 */
    private function text(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value) || $value === []) {
            return null;
        }
        foreach ([$this->lang->getLangSet(), ...self::FALLBACK_LANGS] as $lang) {
            if (is_string($value[$lang] ?? null)) {
                return $value[$lang];
            }
        }
        $first = reset($value);

        return is_string($first) ? $first : null;
    }
}
