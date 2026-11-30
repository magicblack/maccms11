<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

final class AdminUserAccessLogListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'    => 'integer|egt:0',
        'action'     => 'in:login,login_fail,register,play,down,fav,want,buy,api_token,comment',
        'ip'         => 'string',
        'user_name'  => 'string',
        'anonymized' => 'integer|in:0,1',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,200',
    ];
}
