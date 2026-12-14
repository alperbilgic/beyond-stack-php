<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\CurrentLearner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `learner` middleware alias: a request without a selected learner is
 * redirected to the learner picker (via NoLearnerSelectedException).
 */
final class EnsureLearnerSelected
{
    public function __construct(private readonly CurrentLearner $currentLearner) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->currentLearner->require();

        return $next($request);
    }
}
