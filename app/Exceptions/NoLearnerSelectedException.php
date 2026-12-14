<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a page needs a learner and the session has none.
 * bootstrap/app.php renders it as a redirect to the learner picker.
 */
final class NoLearnerSelectedException extends RuntimeException
{
    public function __construct(string $message = 'No learner is selected.')
    {
        parent::__construct($message);
    }
}
