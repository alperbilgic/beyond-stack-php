<?php

declare(strict_types=1);

namespace App\Enums;

enum RequirementSource: string
{
    case Outcome = 'outcome';
    case Target = 'target';
    case Added = 'added';
}
