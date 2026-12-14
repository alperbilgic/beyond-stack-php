<?php

declare(strict_types=1);

namespace App\Enums;

enum LlmFailureReason: string
{
    case Disabled = 'disabled';
    case ForcedOutage = 'forced_outage';
    case Transport = 'transport';
    case InvalidResponse = 'invalid_response';
}
