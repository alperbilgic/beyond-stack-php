<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Llm\LlmOutageSwitch;
use Illuminate\Http\RedirectResponse;

/**
 * Toggles the simulated LLM outage held in the session (walkthrough 7).
 * When config('llm.force_failure') forces the outage, the toggle cannot end
 * it, so the session is left alone and the response says it stays on.
 */
final class LlmOutageController extends Controller
{
    public function __invoke(LlmOutageSwitch $switch): RedirectResponse
    {
        $back = redirect()->back(fallback: route('home'));

        if ((bool) config('llm.force_failure')) {
            return $back->with('status', 'The simulated LLM outage is set by configuration and stays on.');
        }

        $forced = ! (bool) session(LlmOutageSwitch::SESSION_KEY, false);
        $switch->setForced($forced);

        return $back->with(
            'status',
            $forced ? 'Simulated LLM outage is on.' : 'Simulated LLM outage is off.',
        );
    }
}
