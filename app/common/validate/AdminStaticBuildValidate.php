<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\seo\StaticPageTypes;
use app\common\service\seo\StaticWarmTaskService;
use think\Validate;

/**
 * `POST /admin/static/build` 请求体形状校验（阶段 18「部署编排」计划
 * 任务包 18U「静态生成」，前端缺口 #12）。
 *
 * `page_types`/`type_ids`/`force_refresh`/`devices`（阶段 18W-3b 新增）/
 * `site_ids`（阶段 18W-5「多站 SEO 集成、预热与推送按站点扇出」新增）
 * 均可选：`page_types` 缺省时
 * `StaticWarmTaskService::registerTask()` 取 `config.static.page_types`；
 * `devices` 缺省时该方法取 `["pc"]`（改造前的隐含行为，对应 v10
 * `Make.php` 的 `ac2=wap`，不传即等价于从未出现过这个参数）；`site_ids`
 * 缺省时该方法按"全部站点"处理（默认站点 + 全部启用中的 `site` 行）。
 * `site_ids.*` 允许 `0`（代表默认站点）与正整数（具体 `site.id`），是否
 * 存在/是否启用留给 `StaticWarmTaskService::assertSiteIdsValid()` 校验
 * （同 `page_types`/`type_ids` 的既定分工：单字段形状在 Validate，取值域
 * 校验在 Service）。
 * `type_ids` 与 `page_types` 的跨字段约束（`type_ids` 非空时要求最终生效
 * 的 `page_types` 恰好一个非 `home` 元素）不在这里做——那是"两个字段的
 * 取值互相关联"，属于业务规则而不是单字段形状，收在
 * `StaticWarmTaskService::registerTask()`（同 `ConfigService::
 * assertLangConsistent()` 一类跨字段校验的既定分工：单字段形状在
 * Validate，跨字段一致性在 Service）。
 *
 * `page_types.*` 的取值域直接消费 `StaticPageTypes::ALL`，不重复硬编码
 * 一份字面量清单（同 `AdminAnnexListValidate` 消费 `AnnexMid::values()`
 * 的既定写法，避免两处清单漂移）。
 *
 * **`page_types.*`/`type_ids.*` 不能带 `require`**：实测踩到的坑——
 * think-validate 的 `checkItems()`（`vendor/topthink/think-validate/src/
 * Validate.php`）对通配符字段 `key.*`，当顶层 `key` 在请求体里整个缺失时，
 * `getDataSet()` 返回空数组，随后 `if (empty($values)) { $values[$name] =
 * null; }` 会为它**合成一个 null 值**再拿去逐条规则校验；而 `checkItem()`
 * 判断"要不要跑这条规则"的门槛是
 * `'must' == $type || str_starts_with($type, 'require') || ... ||
 * (!is_null($value) && '' !== $value)`——`require` 类型的规则**不受
 * "值是否为 null" 影响，永远跑**。`ActorIdsValidate`/`ArtIdsValidate`
 * 等既有先例里 `ids.*` 敢带 `require`，是因为它们的顶层 `ids` 字段本身也是
 * `require`（顶层缺失时顶层自己的 `require` 先报错，通配符规则有没有跑
 * 不影响结果）；本类的 `page_types`/`type_ids` 顶层字段刻意都是**可选**的
 * （缺省时分别取 `config.static.page_types`/表示"不限定子集"），如果通配
 * 符规则也写 `require`，请求体完全不带这两个键时会被误判成
 * "page_types 元素不能为空"，把一个合法的"不传"请求错误地打回 422。
 * 取值域/类型/范围校验仍然由 `string`/`in:...`/`strict_pos_int`/
 * `between` 等非 `require` 规则承担——`checkItem()` 的同一个门槛条件对
 * 它们的效果恰好相反：值为 `null` 时跳过，值非空时才跑，语义正确；元素
 * 取值不合法（如空字符串、非法页型名）的兜底校验落在
 * `StaticWarmTaskService::assertPageTypesValid()`/`WarmJob` 侧（顶层字段
 * 一旦真的提交了非法内容，`array_key_exists()` 会让控制器把它当成"显式
 * 传入"送进 Service，Service 端的校验/游标查询天然会拒绝或不产出该目标），
 * 双层防线，形状校验层漏掉的极端输入不会绕过整条链路。
 */
final class AdminStaticBuildValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'page_types'    => 'array|max:10|is_list',
        'page_types.*'  => 'string',
        'type_ids'      => 'array|min:1|max:1000|is_list',
        'type_ids.*'    => 'strict_pos_int|between:1,9223372036854775807',
        'force_refresh' => 'boolean',
        'today'         => 'boolean',
        'devices'       => 'array|max:2|is_list',
        'devices.*'     => 'string',
        'site_ids'      => 'array|min:1|max:1000|is_list',
        'site_ids.*'    => 'strict_uint|between:0,9223372036854775807',
        // 
        'category_ids'   => 'array|min:1|max:1000|is_list',
        'category_ids.*' => 'strict_pos_int|between:1,9223372036854775807',
        'labels'         => 'array|min:1|max:200|is_list',
        'labels.*'       => 'string',
        'rss_variants'   => 'array|min:1|max:7|is_list',
        'rss_variants.*' => 'string',
        // 
        'unmade'      => 'boolean',
        'then_types'  => 'boolean',
        'vod_pages'   => 'array|min:1|max:4|is_list',
        'vod_pages.*' => 'string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page_types.array'          => 'page_types 必须是数组',
        'page_types.max'            => 'page_types 最多 10 项',
        'page_types.is_list'        => 'page_types 必须是数组（不能是对象）',
        'page_types.*.string'       => 'page_types 元素必须是字符串',
        'page_types.*.in'           => 'page_types 元素取值不合法',
        'type_ids.array'            => 'type_ids 必须是数组',
        'type_ids.min'              => 'type_ids 不能为空数组',
        'type_ids.max'              => 'type_ids 最多 1000 项',
        'type_ids.is_list'          => 'type_ids 必须是数组（不能是对象）',
        'type_ids.*.strict_pos_int' => 'type_ids 元素必须是正整数',
        'type_ids.*.between'        => 'type_ids 元素超出范围',
        'force_refresh.boolean'     => 'force_refresh 必须是布尔值',
        'today.boolean'             => 'today 必须是布尔值',
        'devices.array'             => 'devices 必须是数组',
        'devices.max'               => 'devices 最多 2 项',
        'devices.is_list'           => 'devices 必须是数组（不能是对象）',
        'devices.*.string'          => 'devices 元素必须是字符串',
        'devices.*.in'              => 'devices 元素取值不合法',
        'site_ids.array'            => 'site_ids 必须是数组',
        'site_ids.min'              => 'site_ids 不能为空数组',
        'site_ids.max'              => 'site_ids 最多 1000 项',
        'site_ids.is_list'          => 'site_ids 必须是数组（不能是对象）',
        'site_ids.*.strict_uint'    => 'site_ids 元素必须是非负整数',
        'site_ids.*.between'        => 'site_ids 元素超出范围',
    ];

    public function __construct()
    {
        parent::__construct();

        $this->rule['page_types.*'] .= '|in:' . implode(',', StaticPageTypes::ALL);
        $this->rule['devices.*']    .= '|in:' . implode(',', StaticWarmTaskService::DEVICES_ALL);
    }
}
