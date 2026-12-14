<?php

declare(strict_types=1);

namespace App\Enums;

enum ProposalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Matched = 'matched';
    case Declined = 'declined';
}
