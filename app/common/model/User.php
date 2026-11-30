<?php

declare(strict_types=1);

namespace app\common\model;

use think\Model;

/**
 * 前台会员（阶段 6 前置批次「前台会员鉴权」计划）。
 *
 * `status` 是**三态**（与 Admin 的二态不同，不能照搬 `!== 1` 之外的任何判断
 * 写法）：0=待激活 1=正常 2=封禁。首版注册即 `status=1`，不产生待激活账号
 * （`status=0` 留给将来启用邮箱验证），但登录校验必须按三态正确处理——只有
 * 恰好等于 1 才允许登录，`!== 1` 同时挡住 0 与 2，不是只挡 2（见
 * `UserAuthService::login()`/`findUserByToken()` 的注释）。
 *
 * @property int                                    $id
 * @property string                                 $name           登录账号，`uk_name` 唯一索引
 * @property string                                 $password       口令散列，password_hash() 结果
 * @property string                                 $nick_name
 * @property string                                 $qq
 * @property string                                 $email
 * @property string                                 $phone
 * @property string                                 $question       密保问题（找回密码按密保用， 会员可在资料页设置）
 * @property string                                 $answer         密保答案（同上；空串=未设密保，不能走密保找回，）
 * @property int                                    $status         0=待激活 1=正常 2=封禁
 * @property string                                 $lang
 * @property string                                 $random
 * @property int                                    $points
 * @property int                                    $pid            一级推荐人 -> user.id，0=无
 * @property int                                    $pid_2          二级推荐人 ID，0=无
 * @property int                                    $pid_3          三级推荐人 ID，0=无
 * @property string                                 $invite_code    邀请码，空串=尚未生成（阶段 7 任务包 7D）
 * @property int                                    $invite_count   累计邀请人数
 * @property int                                    $invite_reward_level 已发放到的里程碑档位（阶段 19I-1/19I-2）
 * @property string                                 $portrait       头像 URL，空串=尚未设置（阶段 19 任务包 19M）
 * @property string                                 $portrait_thumb 头像缩略图 URL，当前与 portrait 取同一份值
 * @property \think\model\type\DateTime|string|null $vip_end_at     think-orm `datetime`
 *           schema 类型：非空时是 `\think\model\type\DateTime`，读取需 `(string)` 转换
 * @property \think\model\type\DateTime|string|null $created_at     注册时间（v10 user_reg_time），
 *           同 `vip_end_at` 的 `datetime` schema 类型，非空时读取需 `(string)` 转换（阶段 19L
 *           「v10 旧入口兼容」计划批次四补充这条注解——列本就存在于 schema，只是此前没有任何
 *           消费方需要直接读它，未触发过 phpstan `property.notFound`）
 */
final class User extends Model
{
    /** @var string */
    protected $name = 'user';

    /**
     * 显式声明字段类型，避免 think-orm 在没有 schema 时对每次属性读写都发起
     * `SHOW FULL COLUMNS` 查询（同 app\common\model\Admin 的既有做法）。
     *
     * @return array<string, mixed>
     */
    protected function getBaseOptions(): array
    {
        return [
            'pk'     => 'id',
            'schema' => [
                'id'                  => 'int',
                'name'                => 'string',
                'password'            => 'string',
                'nick_name'           => 'string',
                'qq'                  => 'string',
                'email'               => 'string',
                'phone'               => 'string',
                'status'              => 'int',
                'portrait'            => 'string',
                'portrait_thumb'      => 'string',
                'openid_qq'           => 'string',
                'openid_weixin'       => 'string',
                'question'            => 'string',
                'answer'              => 'string',
                'lang'                => 'string',
                'points'              => 'int',
                'points_froze'        => 'int',
                'down_quota'          => 'int',
                'extend'              => 'int',
                'random'              => 'string',
                'vip_end_at'          => 'datetime',
                'pid'                 => 'int',
                'pid_2'               => 'int',
                'pid_3'               => 'int',
                'invite_code'         => 'string',
                'invite_count'        => 'int',
                'invite_reward_at'    => 'datetime',
                'invite_reward_level' => 'int',
                'reg_ip'              => 'string',
                'login_ip'            => 'string',
                'last_login_ip'       => 'string',
                'login_count'         => 'int',
                'login_at'            => 'datetime',
                'last_login_at'       => 'datetime',
                'created_at'          => 'datetime',
                'updated_at'          => 'datetime',
                'follow_count'        => 'int',
                'fans_count'          => 'int',
                'pm_allow_stranger'   => 'int',
            ],
        ];
    }
}
