<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use Closure;
use think\db\exception\DuplicateException;
use think\db\exception\PDOException;
use think\facade\Db;

/**
 * InnoDB 1213 死锁／40001 序列化失败的有上限重试（小退避），从
 * `app\common\service\TagService::withDeadlockRetry()`（阶段 1「配置入库」
 * 计划、独立审核第二轮 P2-1）抽出的公共 util（阶段 2B「影片核心」计划做法
 * 第 2 条第 3 点：`VodService::save()` 的整个写事务需要同一套重试，抽公共
 * util 而不是各自拷贝一份判定逻辑）。
 *
 * `DuplicateException`（1062，各调用方自己已经捕获处理过）原样抛出、不重试；
 * 其它异常同样原样抛出。只有识别为死锁/序列化失败的 `PDOException` 才在
 * 上限内重试。
 *
 * 只在「本次调用没有嵌套在调用方已经开启的外层事务里」时才安全重试——见
 * `TagService::withDeadlockRetry()` 原版 PHPDoc：InnoDB 死锁回滚是**整个**
 * 牺牲事务，如果外层已经在事务中，貌似成功的重试会掩盖「外层事务此前的
 * 写入已被 MySQL 悄悄回滚」这一事实。
 */
final class DeadlockRetry
{
    private const RETRY_LIMIT = 3;

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        if (self::inTransaction()) {
            return $work();
        }

        for ($attempt = 1; $attempt <= self::RETRY_LIMIT; $attempt++) {
            try {
                return $work();
            } catch (DuplicateException $e) {
                throw $e;
            } catch (PDOException $e) {
                if (!self::isDeadlock($e) || $attempt === self::RETRY_LIMIT) {
                    throw $e;
                }

                usleep(random_int(5000, 20000) * $attempt);
            }
        }

        // 理论不可达（循环体要么 return 要么 throw），只是让 PHPStan 满意。
        throw new ApiException(ErrorCode::InternalError);
    }

    /**
     * 是否已经处于某个（原生 PDO 层面的）事务中。只覆盖默认连接
     * （`Db::connect()` 不传参数）——本项目目前只有一条 `mysql` 默认连接
     * （`TagService::inTransaction()` 同款前提说明）。
     */
    private static function inTransaction(): bool
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $pdo        = $connection->getPdo();

        return $pdo !== false && $pdo->inTransaction();
    }

    /**
     * 读结构化的 PDO 错误信息（`think\db\exception\PDOException::getData()`
     * 里的 `PDO Error Info`），不用字符串匹配 `getMessage()`（同
     * `TagService::isDeadlock()` 的既定理由）。
     */
    public static function isDeadlock(PDOException $e): bool
    {
        $info = $e->getData()['PDO Error Info'] ?? null;
        if (!is_array($info)) {
            return false;
        }

        return ($info['SQLSTATE'] ?? null) === '40001' || (int) ($info['Driver Error Code'] ?? 0) === 1213;
    }
}
