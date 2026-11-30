<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use think\facade\Db;

/**
 * 选项字典（阶段 1「配置入库」计划做法第 4 条）：取代 v10 `app` 组里的逗号串
 * （`vod_extend_area` 等），存 `config(scope='options')`，值为字符串数组。
 *
 * 出厂默认值照抄 v10 `application/extra/maccms.php` 对应键的原始逗号串拆分结果
 * （独立审核第一轮 P3-8：作者规范要求取 v10 出厂值，不是本轮另起炉灶给的
 * "代表性列表"），真实站点既有值由迁移 CLI 的导入步骤覆盖，库值优先于代码
 * 默认值。与 `ConfigService` 共用同一个缓存域 `config`，写操作同样
 * `bumpDomain('config')`。
 */
final class OptionsService
{
    private const CACHE_TTL = 300;

    // 独立审核第一轮 P2-6：单个元素的最大长度、数组最多元素个数——防止
    // `PUT /admin/options/{key}` 塞进单个 10 万字的字符串或上万个元素，
    // 拖垮 `/admin/types/{id}/extend` 三级回退读到这个字典时的响应体积。
    private const MAX_ITEMS       = 500;
    private const MAX_ITEM_LENGTH = 60;

    /**
     * @var array<string, array<int, string>>
     */
    private const DEFAULTS = [
        // 下列 8 组均逐字对应 v10 application/extra/maccms.php:129-137 的同名
        // （去掉 `vod_extend_`/`art_extend_`/`actor_extend_` 前缀）逗号串按 `,`
        // 拆分后的结果，顺序也保持一致。
        'vod_area'    => ['大陆', '香港', '台湾', '美国', '韩国', '日本', '泰国', '新加坡', '马来西亚', '印度', '英国', '法国', '加拿大', '西班牙', '俄罗斯', '其它'],
        'vod_lang'    => ['国语', '英语', '粤语', '闽南语', '韩语', '日语', '法语', '德语', '其它'],
        'vod_year'    => ['2021', '2020', '2019', '2018', '2017', '2016', '2015', '2014', '2013', '2012', '2011', '2010', '2009', '2008', '2007', '2006', '2005', '2004', '2003', '2002', '2001', '2000'],
        'vod_class'   => ['爱情', '动作', '喜剧', '战争', '科幻', '剧情', '武侠', '冒险', '枪战', '恐怖', '微电影', '其它'],
        'vod_state'   => ['正片', '预告片', '花絮'],
        'vod_version' => ['高清版', '剧场版', '抢先版', 'OVA', 'TV', '影院版'],
        'art_class'   => ['段子手', '私房话', '八卦精', '爱生活', '汽车迷', '科技咖', '美食家', '辣妈帮'],
        'actor_area'  => ['大陆', '香港', '台湾', '美国', '韩国', '日本', '泰国', '新加坡', '马来西亚', '印度', '英国', '法国', '加拿大', '西班牙', '俄罗斯', '其它'],
        // 阶段 19L「v10 旧入口兼容」计划批次五新增：v10 同文件第 136 行
        // `vod_extend_weekday`，`api.php/config/get_extra_var` 原样下发这一组。
        'vod_weekday' => ['一', '二', '三', '四', '五', '六', '日'],
    ];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function isKnownKey(string $key): bool
    {
        return array_key_exists($key, self::DEFAULTS);
    }

    /**
     * @return array<int, string>
     */
    public function get(string $key): array
    {
        $this->assertKnownKey($key);

        $cacheKey = $this->cacheKey->make('config', '_', 'options:' . $key);

        /** @var array<int, string>|null $cached */
        $cached = $this->cacheKey->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildValues($key);

        $this->cacheKey->put($cacheKey, $result, self::CACHE_TTL);

        return $result;
    }

    /**
     * @param mixed $values
     *
     * @return array<int, string>
     */
    public function update(string $key, mixed $values): array
    {
        $this->assertKnownKey($key);

        if (!is_array($values) || !array_is_list($values)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 独立审核第一轮 P2-6：数组本身的元素个数上限。
        if (count($values) > self::MAX_ITEMS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $normalized = [];
        $seen       = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $trimmed = trim($value);
            if ($trimmed === '' || mb_strlen($trimmed) > self::MAX_ITEM_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            // 独立审核第二轮 P3-4、第三轮 P3-8、第四轮 P3-1：跟
            // `ConfigService::isValidString()` 共用同一处规则
            // `FormatCharGuard`（ASCII 控制字符/双向覆盖等格式字符/行段
            // 分隔符拒绝，U+200C/U+200D/U+00AD 放行），不再各自维护一份。
            if (FormatCharGuard::hasDisallowedChar($trimmed)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (isset($seen[$trimmed])) {
                // 独立审核第一轮 P2-6：重复元素直接拒绝（而不是静默去重）——
                // 站长提交的数组里出现重复项通常意味着前端表单有 bug，静默
                // 去重会让站长以为提交按原样生效，实际却少了一项。
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $seen[$trimmed] = true;

            $normalized[] = $trimmed;
        }

        $row = [
            'scope'      => 'options',
            'name'       => $key,
            'value'      => json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        /** @var \think\db\Query $query */
        $query = Db::name('config');
        $query->duplicate(['value', 'updated_at'])->insert($row);

        $this->cacheKey->bumpDomain('config');

        return $this->get($key);
    }

    /**
     * @return array<int, string>
     */
    private function buildValues(string $key): array
    {
        $row = Db::name('config')->where('scope', 'options')->where('name', $key)->find();

        if ($row === null) {
            return self::DEFAULTS[$key];
        }

        /** @var array<int, string> $value */
        $value = (array) json_decode((string) $row['value'], true);

        return $value;
    }

    private function assertKnownKey(string $key): void
    {
        if (!$this->isKnownKey($key)) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }
}
