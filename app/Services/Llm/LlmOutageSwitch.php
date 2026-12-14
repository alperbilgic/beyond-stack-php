<?php

declare(strict_types=1);

namespace App\Services\Llm;

/**
 * The simulated outage: forced by config('llm.force_failure') or by the
 * session key llm_outage. LLM clients check it before every call.
 */
final class LlmOutageSwitch
{
    public const SESSION_KEY = 'llm_outage';

    public function isForced(): bool
    {
        return (bool) config('llm.force_failure') || (bool) session(self::SESSION_KEY, false);
    }

    public function setForced(bool $forced): void
    {
        session()->put(self::SESSION_KEY, $forced);
    }
}
