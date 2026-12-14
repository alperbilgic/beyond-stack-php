<?php

declare(strict_types=1);

namespace App\Enums;

enum PathStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
}
