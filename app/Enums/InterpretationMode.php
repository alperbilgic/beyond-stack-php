<?php

declare(strict_types=1);

namespace App\Enums;

enum InterpretationMode: string
{
    case Llm = 'llm';
    case Basic = 'basic';
    case Manual = 'manual';
}
