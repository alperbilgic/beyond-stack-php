<?php

declare(strict_types=1);

namespace App\Enums;

enum GoalType: string
{
    case Role = 'role';
    case Project = 'project';
    case Stack = 'stack';
}
