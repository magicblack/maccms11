<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 协调者裁定返工（阶段 11「会员变现」计划任务包 11D「优惠券 + 秒杀」）：
 * `coupon.per_user`/`seckill.per_user` 是站长可配任意值的列，但
 * `coupon_user`/`seckill_user`（`20260910000009_create_points_trade_tables.php`
 * 第 158/190 行本次任务包自建的明细表，不是 v10 遗留结构）原来的两列唯一键
 * `uk_coupon_user(coupon_id,user_id)`/`uk_seckill_user(seckill_id,user_id)`
 * 把每人可领/可买数硬钉死成 1，配置 `per_user > 1` 必然在第二次领取/购买
 * 时被唯一键拒绝——这是配置项失效，不是可接受的限制。
 *
 * 做法：两张明细表各加一列 `seq`（同一用户在该活动下的第几张/第几笔，
 * 从 1 起），唯一键从两列改成三列 `(coupon_id,user_id,seq)`/
 * `(seckill_id,user_id,seq)`，`per_user` 的上限交给三列唯一键在插入时
 * 天然拦住（服务层算出 `seq = 已有记录数 + 1` 后直接插，撞键即视为已达
 * 上限/并发重复，不依赖先查后插的 `SELECT COUNT` 判定——那是 TOCTOU，
 * 真正的并发兜底必须是这个索引）。
 *
 * <部署服务器> 上这两张表目前是空表（阶段 11 刚上线，`coupon_user`/
 * `seckill_user` 还没有真实业务数据），`up()` 仍按防御性幂等写
 * （`hasColumn`/`hasIndexByName` 判断），不假设表一定是空的。
 *
 * `down()` 反向：删三列唯一键、删 `seq` 列，再恢复两列唯一键。
 *
 * 独立审核第一轮 P2 返工：`down()` 最先做的事必须是「表内是否已经存在
 * 同一 `(coupon_id,user_id)`/`(seckill_id,user_id)` 的多行（即真实的
 * `per_user>1` 领取/购买记录）」的前置检查，检查不通过直接抛异常终止
 * ——**不能先删索引/删列，等到最后恢复两列唯一键那一步才因为真实重复
 * 数据报错**。原实现就是后者：失败时表已经被删掉了三列唯一键和 `seq`
 * 列、又恢复两列唯一键失败，最终停在「完全没有任何唯一索引」的比回滚
 * 前更糟的中间态，而 `migrations` 元数据表仍把这条迁移标记为已应用，
 * 之后 `migrate:run` 会直接跳过、没人发现 schema 已经损坏。前置检查
 * 保证失败时表还停在当前完好的三列唯一键状态，可以安全重试（比如先
 * 处理掉真实的多 `seq` 数据再回滚，或者直接放弃回滚）。
 */
final class AddSeqToCouponSeckillUser extends Migrator
{
    private const COUPON_UK  = 'uk_coupon_user';
    private const SECKILL_UK = 'uk_seckill_user';

    public function up(): void
    {
        $couponUser = $this->table('coupon_user');
        if (!$couponUser->hasColumn('seq')) {
            $couponUser
                ->addColumn('seq', 'integer', [
                    'signed'  => false,
                    'null'    => false,
                    'default' => 1,
                    'comment' => '同一用户在该优惠券下的第几张，从 1 起',
                    'after'   => 'user_id',
                ])
                ->update();
        }
        if ($couponUser->hasIndexByName(self::COUPON_UK)) {
            $couponUser->removeIndexByName(self::COUPON_UK)->update();
        }
        if (!$couponUser->hasIndexByName(self::COUPON_UK)) {
            $couponUser
                ->addIndex(['coupon_id', 'user_id', 'seq'], ['name' => self::COUPON_UK, 'unique' => true])
                ->update();
        }

        $seckillUser = $this->table('seckill_user');
        if (!$seckillUser->hasColumn('seq')) {
            $seckillUser
                ->addColumn('seq', 'integer', [
                    'signed'  => false,
                    'null'    => false,
                    'default' => 1,
                    'comment' => '同一用户在该秒杀活动下的第几笔，从 1 起',
                    'after'   => 'user_id',
                ])
                ->update();
        }
        if ($seckillUser->hasIndexByName(self::SECKILL_UK)) {
            $seckillUser->removeIndexByName(self::SECKILL_UK)->update();
        }
        if (!$seckillUser->hasIndexByName(self::SECKILL_UK)) {
            $seckillUser
                ->addIndex(['seckill_id', 'user_id', 'seq'], ['name' => self::SECKILL_UK, 'unique' => true])
                ->update();
        }
    }

    public function down(): void
    {
        $this->assertNoMultiSeqRows();

        $couponUser = $this->table('coupon_user');
        if ($couponUser->hasIndexByName(self::COUPON_UK)) {
            $couponUser->removeIndexByName(self::COUPON_UK)->update();
        }
        if ($couponUser->hasColumn('seq')) {
            $couponUser->removeColumn('seq')->update();
        }
        if (!$couponUser->hasIndexByName(self::COUPON_UK)) {
            $couponUser
                ->addIndex(['coupon_id', 'user_id'], ['name' => self::COUPON_UK, 'unique' => true])
                ->update();
        }

        $seckillUser = $this->table('seckill_user');
        if ($seckillUser->hasIndexByName(self::SECKILL_UK)) {
            $seckillUser->removeIndexByName(self::SECKILL_UK)->update();
        }
        if ($seckillUser->hasColumn('seq')) {
            $seckillUser->removeColumn('seq')->update();
        }
        if (!$seckillUser->hasIndexByName(self::SECKILL_UK)) {
            $seckillUser
                ->addIndex(['seckill_id', 'user_id'], ['name' => self::SECKILL_UK, 'unique' => true])
                ->update();
        }
    }

    /**
     * `down()` 的前置检查：两张明细表各查一次「同一 `(coupon_id/
     * seckill_id, user_id)` 是否存在多行」，存在即说明有真实的
     * `per_user>1` 记录，回滚会把唯一键降级成两列、这些行会立刻违反
     * 新的两列唯一键——在改动任何 schema 之前直接终止，不动一根手指。
     */
    private function assertNoMultiSeqRows(): void
    {
        $couponDup = $this->fetchAll(
            'SELECT `coupon_id`, `user_id`, COUNT(*) AS `c` FROM `coupon_user` '
            . 'GROUP BY `coupon_id`, `user_id` HAVING COUNT(*) > 1 LIMIT 1',
        );
        if ($couponDup !== []) {
            throw new RuntimeException(
                'coupon_user 表内存在同一 (coupon_id,user_id) 的多行（seq>1，'
                . '真实的 per_user>1 领取记录），回滚会让这些行违反两列唯一键，'
                . '已在改动 schema 之前中止，表结构保持完好。',
            );
        }

        $seckillDup = $this->fetchAll(
            'SELECT `seckill_id`, `user_id`, COUNT(*) AS `c` FROM `seckill_user` '
            . 'GROUP BY `seckill_id`, `user_id` HAVING COUNT(*) > 1 LIMIT 1',
        );
        if ($seckillDup !== []) {
            throw new RuntimeException(
                'seckill_user 表内存在同一 (seckill_id,user_id) 的多行（seq>1，'
                . '真实的 per_user>1 购买记录），回滚会让这些行违反两列唯一键，'
                . '已在改动 schema 之前中止，表结构保持完好。',
            );
        }
    }
}
