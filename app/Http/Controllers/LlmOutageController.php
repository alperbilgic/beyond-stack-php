<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Llm\LlmOutageSwitch;
use Illuminate\Http\RedirectResponse;

/**
 * Toggles the simulated LLM outage held in the session (walkthrough 7).
 */
final class LlmOutageController extends Controller
{
    public function __invoke(LlmOutageSwitch $switch): RedirectResponse
    {
        $forced = ! (bool) session(LlmOutageSwitch::SESSION_KEY, false);
        $switch->setForced($forced);

        return redirect()->back(fallback: route('learners.index'))->with(
            'status',
            $forced ? 'Simulated LLM outage is on.' : 'Simulated LLM outage is off.',
        );
    }
}
