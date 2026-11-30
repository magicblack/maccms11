<?php

declare(strict_types=1);

namespace app\common\enum;

enum SearchMatchProfile: string
{
    case Native        = 'native';
    case LegacyIndex   = 'index';
    case LegacySuggest = 'suggest';
}
