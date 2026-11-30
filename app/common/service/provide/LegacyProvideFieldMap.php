<?php

declare(strict_types=1);

namespace app\common\service\provide;

final class LegacyProvideFieldMap
{
    public const FIELDS = [
        8 => [
            'actor_name'      => 'name',
            'actor_en'        => 'en',
            'actor_alias'     => 'alias',
            'actor_sex'       => 'sex',
            'actor_area'      => 'area',
            'actor_pic'       => 'pic',
            'actor_letter'    => 'letter',
            'actor_color'     => 'color',
            'actor_blurb'     => 'blurb',
            'actor_remarks'   => 'remarks',
            'actor_height'    => 'height',
            'actor_weight'    => 'weight',
            'actor_birthday'  => 'birthday',
            'actor_birtharea' => 'birth_area',
            'actor_blood'     => 'blood',
            'actor_starsign'  => 'starsign',
            'actor_school'    => 'school',
            'actor_works'     => 'works',
            'actor_tpl'       => 'tpl',
            'actor_jumpurl'   => 'jump_url',
            'actor_content'   => 'content',
            'actor_lock'      => 'is_locked',
            'actor_level'     => 'level',
        ],
        9 => [
            'role_name'    => 'name',
            'role_en'      => 'en',
            'role_actor'   => 'actor_name',
            'role_pic'     => 'pic',
            'role_letter'  => 'letter',
            'role_color'   => 'color',
            'role_remarks' => 'remarks',
            'role_tpl'     => 'tpl',
            'role_jumpurl' => 'jump_url',
            'role_content' => 'content',
            'role_sort'    => 'sort',
            'role_lock'    => 'is_locked',
            'role_level'   => 'level',
        ],
        11 => [
            'website_name'    => 'name',
            'website_en'      => 'en',
            'website_area'    => 'area',
            'website_lang'    => 'lang',
            'website_pic'     => 'pic',
            'website_sub'     => 'sub',
            'website_letter'  => 'letter',
            'website_color'   => 'color',
            'website_jumpurl' => 'jump_url',
            'website_logo'    => 'logo',
            'website_remarks' => 'remarks',
            'website_tpl'     => 'tpl',
            'website_blurb'   => 'blurb',
            'website_content' => 'content',
            'website_sort'    => 'sort',
            'website_lock'    => 'is_locked',
            'website_level'   => 'level',
        ],
    ];
}
