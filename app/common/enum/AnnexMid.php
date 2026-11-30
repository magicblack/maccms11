<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * `annex.mid` 引用来源枚举（阶段 18F「插件体系收尾」计划任务包 18F-A）。
 *
 * 取值集中登记，替代此前散落在 `AdminLoginBgImageService` 类文档、
 * 私有 `ANNEX_MID` 常量、`AdminAnnexListValidate` 白名单字面量三处的
 * 重复来源。**本枚举精确等于 `annex.mid` 实际会被写入的取值集合**——
 * 不是「内容域编号」那套更大的取值空间（`comment`/`user_record` 等表
 * 各自的 `mid` 列复用同一套编号，但那是「这条记录属于哪个内容域」，
 * 与这里「这个附件被哪个域引用」是两个不同的问题，取值空间共享前缀
 * 不代表每个值在两边都有效——只登记全仓库真的会写进 `annex.mid` 的值，
 * 不要照抄内容域编号表去"补全"）：
 *
 * - `Vod`/`Art`/`Topic`/`Actor`/`Role`/`Website`/`Manga`（1/2/3/8/9/11/12）：
 *   出自迁移 `database/migrations/20260919000101_add_hash_and_reference_to_annex.php`
 *   给 `mid` 列写的注释「引用来源模块 1=vod 2=art 3=topic 8=actor 9=role
 *   11=website 12=manga，NULL=尚未被引用」，这是 `annex.mid` 取值的唯一
 *   权威来源，七项照原样搬入。
 * - `AdminLoginBg`（30）：出自阶段 18「插件体系」计划任务包 18B。刻意
 *   选在核心域枚举（1/2/3/8/9/11/12）之外、跳到 30，避免将来核心域
 *   顺着 8/9/11/12 的编号规律往下继续编号时撞上插件的取值。
 * - `UserPortrait`（31）：出自阶段 19「运维支撑与合规收尾」计划任务包
 *   19M「会员头像上传」。`user` 表不新增 `annex_id` 外键列——直接按
 *   `(mid=UserPortrait, rid=user.id)` 查询当前生效的头像 annex 行（见
 *   `UserPortraitService` 类文档），紧跟在 `AdminLoginBg` 之后顺号，
 *   同属"核心域枚举之外"的插件/会员域区间。
 * - `SiteLogo`（32）/`SiteWapLogo`（33）/`SiteBanner`（34）/
 *   `SiteAppLaunchImage`（35）：出自阶段 19「运维支撑与合规收尾」计划
 *   任务包 19Q「站点图片资产」（v10 功能对齐总表 P1-7）。四个键各占一个
 *   `mid`（而不是共用一个再靠别的字段区分），理由见
 *   `app\common\service\SiteImageService` 类文档——`site` 是全局单例
 *   配置，没有天然的 `rid`，`site_logo`/`site_waplogo`/
 *   `site_app_launch_image` 三个单值字段统一用 `rid=0` 占位，只能靠
 *   `mid` 互相区分；`site_banner`（图片列表）改用 `rid=annex.id` 让
 *   每张图各自持有一个独立引用位。紧跟 `UserPortrait` 之后顺号。
 *
 * 以后新增会写 `annex.mid` 的域，**必须先找到它的取值出自哪个迁移列
 * 注释或哪个计划任务包**，再登记进本枚举——不能因为某个数字在别的表
 * （`comment`/`share_log` 等）的 `mid` 列上有意义，就假定它也能用在
 * `annex.mid` 上。
 *
 * `values()` 供 `AdminAnnexListValidate` 的 `mid` 字段 `in:` 规则消费——
 * 18B 交付时曾因白名单字面量漏了 30，导致新域在后台附件列表不可筛选，
 * 见计划文档「18F-A：annex mid 集中常量类」。以后新增 annex 引用域只要
 * 进了本枚举，validate 白名单自动跟上。
 */
enum AnnexMid: int
{
    case Vod                = 1;
    case Art                = 2;
    case Topic              = 3;
    case Actor              = 8;
    case Role               = 9;
    case Website            = 11;
    case Manga              = 12;
    case AdminLoginBg       = 30;
    case UserPortrait       = 31;
    case SiteLogo           = 32;
    case SiteWapLogo        = 33;
    case SiteBanner         = 34;
    case SiteAppLaunchImage = 35;
    /** Issue #41：主题呈现图片引用，全站单例 rid=0。 */
    case ThemeDisplay = 36;
    /**
     * Issue #271：v10 本地 `upload/` 目录迁来的历史文件（`migration\step\UploadFilesStep`），全站单例 rid=0。
     * 这些文件被内容行的相对路径字符串引用，台账无法逐条反查引用方，登记为「已引用」以免 `annex:prune` 当孤儿删除。
     */
    case LegacyUpload = 37;

    /**
     * @return array<int, int>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): int => $case->value, self::cases());
    }
}
