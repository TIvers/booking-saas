<?php

declare(strict_types=1);

namespace App\Enums;

enum PlatformRole: string
{
    case Superuser = 'superuser';
    case Operator = 'operator';
}
