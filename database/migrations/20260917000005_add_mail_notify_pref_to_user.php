<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 10「通知体系」计划任务包 10B「邮件通道」：会员按通知类型选择是否
 * 接收邮件副本的偏好存储。
 *
 * 存储位置取舍：没有新建 `user_mail_pref` 关联表，直接在 `user` 表加一个
 * JSON 列——理由见交付报告「设计取舍」，摘要：偏好是一个很小的
 * `{通知类型 => 是否接收}` 布尔映射（当前登记的通知类型 ≤ 10 个，见
 * `NotifyTypeRegistry`），不需要按行审计/单独索引；`NotifyService::send()`
 * 每次定向通知都要读一次该偏好，与 `user` 同行读取可以省一次 JOIN。
 * `user_profile` 表被否决——那张表由 `user:profile-calc` 命令周期性整体
 * 重算覆盖（算法画像），语义上不是"用户自己设置的开关"，混进去会在下次
 * 重算时被覆盖丢失。
 *
 * 缺失的 key（包括整列为 NULL，即全体存量用户）视为默认接收——由
 * `NotifyMailBridge` 的代码常量决定，不在这里写入迁移期初始化数据。
 *
 * **独立审核 10B 裁定**：本列是「退订」需求必需的最小数据模型，提前建列
 * 予以接受。**阶段 11/12 做会员中心偏好设置（前台可视化的接收偏好开关）
 * 时必须复用这一列，不得另建平行偏好表**——两张表各写一份"这个用户是否
 * 接收这类通知"的判定必然漂移，`NotifyMailBridge::isOptedIn()` 已经是这
 * 张列唯一的权威读取入口，新端点只应该是这一列的另一个写入入口。
 */
final class AddMailNotifyPrefToUser extends Migrator
{
    public function change(): void
    {
        $this->table('user')
            ->addColumn('mail_notify_pref', 'json', [
                'null'    => true,
                'default' => null,
                'comment' => '按通知类型的邮件接收偏好 {type: bool}，缺失键/整列 NULL 视为默认接收',
            ])
            ->update();
    }
}
