<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Enums\LlmFailureReason;

final class LlmUnavailableException extends \RuntimeException
{
    public function __construct(
        public readonly LlmFailureReason $reason,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
