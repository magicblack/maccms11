<?php

declare(strict_types=1);

namespace app\common\service\plugin\adminloginbg;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\upload\AnnexService;
use app\common\service\upload\ImageRecoder;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * 后台登录背景图集合的增删/启用禁用/排序（阶段 18「插件体系」计划任务包
 * 18B）：`plugin_adminloginbg_image` 表 CRUD，与
 * `app\common\service\LinkService` 同一模式——控制器只做入参校验的编排，
 * 字段级校验、默认值都在本类；排序（`sort`）与启用/禁用（`status`）通过
 * 普通 `PUT` 局部字段更新完成，不单独开端点。
 *
 * **图片必须先经阶段 13A 的上传落对象存储**（计划硬性要求，P0 无状态
 * 铁律）：本类不接收 `multipart/form-data`，只接收一个已经存在的
 * `annex_id`（先调 `POST /admin/uploads`，`type=image`，拿到返回的
 * `annex.id` 再传进来）——不重新实现一遍扩展名/MIME/大小校验与重编码，
 * 直接复用 `UploadService`/`AnnexService` 已经做过的那一套。
 *
 * **`annex.mid`/`annex.rid` 引用登记**（阶段 18F「插件体系收尾」计划
 * 任务包 18F-A 收敛：登记/解除引用改为调用 `AnnexService::
 * claimReference()`/`releaseReference()`，本类不再自己写 annex
 * 表）：`mid` 取 `AnnexMid::AdminLoginBg`（刻意选在核心域枚举之外，
 * 避免撞号，见 `AnnexMid` 类文档），`rid` 存
 * `plugin_adminloginbg_image.id`。语义仍是只在该 annex 当前尚未被任何
 * 域引用（`mid`/`rid` 均为 `NULL`）时才写入，已被其它域引用的沿用原
 * 引用不覆盖；删除/替换图片时，只有当前引用方确实是本类自己登记的那一行
 * 才会解除引用，避免误清掉后来才建立的其它域引用。
 */
final class AdminLoginBgImageService
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    private const ALLOWED_KEYS = ['annex_id', 'copyright', 'sort', 'status'];

    private const COPYRIGHT_MAX_LENGTH = 255;

    /** `plugin_adminloginbg_image.sort` 是有符号 INT（迁移
     *  `signed => true`），与 `link.sort`（SMALLINT）范围不同，这里按本表
     *  实际列宽取值。 */
    private const SORT_MIN = -2147483648;
    private const SORT_MAX = 2147483647;

    public function __construct(private readonly AnnexService $annexService)
    {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('plugin_adminloginbg_image')->order('sort', 'asc')->order('id', 'asc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findRawOrFail($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $attributes = $this->buildAttributes($data, null);
        $annex      = $this->resolveImageAnnex($attributes['annex_id']);

        $now = date('Y-m-d H:i:s');

        try {
            $id = Db::name('plugin_adminloginbg_image')->insertGetId([
                'annex_id'   => $attributes['annex_id'],
                'copyright'  => $attributes['copyright'],
                'sort'       => $attributes['sort'],
                'status'     => $attributes['status'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (DuplicateException) {
            // uk_adminloginbg_image_annex_id 唯一索引兜底：同一个 annex_id
            // 不能注册成两条背景图（先查后插仍有并发窗口，唯一索引才是
            // 真正的最后一道防线，同 AnnexService::storeOrReuse() 的既定
            // 处理口径，只是这里不需要"读回赢家那一行"——直接报错即可）。
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $id = (int) $id;

        $this->annexService->claimReference((int) $annex['id'], AnnexMid::AdminLoginBg, $id);

        return $this->detail($id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing   = $this->findRawOrFail($id);
        $attributes = $this->buildAttributes($data, $existing);

        $oldAnnexId = (int) $existing['annex_id'];
        $newAnnexId = $attributes['annex_id'];

        $annexChanged = $newAnnexId !== $oldAnnexId;
        $newAnnex     = $annexChanged ? $this->resolveImageAnnex($newAnnexId) : null;

        try {
            Db::name('plugin_adminloginbg_image')->where('id', $id)->update([
                'annex_id'   => $attributes['annex_id'],
                'copyright'  => $attributes['copyright'],
                'sort'       => $attributes['sort'],
                'status'     => $attributes['status'],
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (DuplicateException) {
            // 见 create() 同一处注释：改指向一个已被别的背景图行占用的
            // annex_id 同样被 uk_adminloginbg_image_annex_id 挡住。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($annexChanged && $newAnnex !== null) {
            $this->annexService->claimReference((int) $newAnnex['id'], AnnexMid::AdminLoginBg, $id);
            $this->annexService->releaseReference($oldAnnexId, AnnexMid::AdminLoginBg, $id);
        }

        return $this->detail($id);
    }

    public function delete(int $id): void
    {
        $existing = $this->findRawOrFail($id);

        Db::name('plugin_adminloginbg_image')->where('id', $id)->delete();

        $this->annexService->releaseReference((int) $existing['annex_id'], AnnexMid::AdminLoginBg, $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveImageAnnex(int $annexId): array
    {
        $annex = $this->annexService->findOrFail($annexId);

        if (!ImageRecoder::supportsMime((string) $annex['mime'])) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        return $annex;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array{annex_id: int, copyright: string, sort: int, status: int}
     */
    private function buildAttributes(array $data, ?array $existing): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $annexIdRaw = $this->fieldOrDefault($data, $existing, 'annex_id', null);
        if ($annexIdRaw === null || !$this->strictPosInt($annexIdRaw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $copyright = trim((string) $this->fieldOrDefault($data, $existing, 'copyright', ''));
        if (mb_strlen($copyright) > self::COPYRIGHT_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($copyright)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sort   = $this->assertSort($this->fieldOrDefault($data, $existing, 'sort', 0));
        $status = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'status', 1), [0, 1]);

        return [
            'annex_id'  => (int) $annexIdRaw,
            'copyright' => $copyright,
            'sort'      => $sort,
            'status'    => $status,
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function fieldOrDefault(array $data, ?array $existing, string $key, mixed $default): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        return $existing[$key] ?? $default;
    }

    /**
     * @param array<int, int> $allowed
     */
    private function assertEnumInt(mixed $value, array $allowed): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if (!in_array($int, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    private function assertSort(mixed $value): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
            $int = (int) $value;
        } else {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($int < self::SORT_MIN || $int > self::SORT_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array<string, mixed>
     */
    private function findRawOrFail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('plugin_adminloginbg_image')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $annex = $this->annexService->find((int) $row['annex_id']);
        $url   = $annex !== null ? Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']) : '';

        return [
            'id'         => (int) $row['id'],
            'annex_id'   => (int) $row['annex_id'],
            'url'        => $url,
            'copyright'  => (string) $row['copyright'],
            'sort'       => (int) $row['sort'],
            'status'     => (int) $row['status'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
