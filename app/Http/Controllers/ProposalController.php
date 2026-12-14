<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SkillIntent;
use App\Http\Requests\RenameProposalRequest;
use App\Http\Requests\StoreProposalRequest;
use App\Models\Skill;
use App\Services\Review\ProposalService;
use App\Support\CurrentLearner;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * The learner's side of unlisted skills (decision D3): propose one, follow its
 * review, rename or remove it.
 */
final class ProposalController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly ProposalService $proposals,
    ) {}

    public function index(): View
    {
        $learner = $this->currentLearner->require();
        $proposals = $learner->proposals()->with('resolvedSkill')->orderByDesc('id')->get();

        $previewGoals = [];
        foreach ($proposals as $proposal) {
            $previewGoals[$proposal->id] = $this->proposals->affectedGoals($proposal);
        }

        return view('proposals.index', [
            'proposals' => $proposals,
            'currentGoal' => $learner->currentGoal(),
            'previewGoals' => $previewGoals,
        ]);
    }

    public function store(StoreProposalRequest $request): RedirectResponse
    {
        $intent = $request->intent();
        $goal = $intent === SkillIntent::Target ? $request->goal() : null;

        $result = $this->proposals->propose($this->currentLearner->require(), $request->skillName(), $intent, $goal);

        $status = match (true) {
            $result instanceof Skill && $goal !== null => "{$result->name} is already in the catalog. Add it with \"Also learn\" instead.",
            $result instanceof Skill => "{$result->name} is already in the catalog. Add it from your profile instead.",
            $goal !== null => "{$result->proposed_name} is now a private learning target of your goal while it waits for review.",
            default => "{$result->proposed_name} is on your profile while it waits for review.",
        };

        $redirect = $goal !== null ? redirect()->route('gap.show', $goal) : redirect()->route('proposals.index');

        return $redirect->with('status', $status);
    }

    public function update(RenameProposalRequest $request): RedirectResponse
    {
        $proposal = $request->proposal();

        try {
            $this->proposals->rename($proposal, $request->skillName());
        } catch (DomainException $e) {
            return redirect()->route('proposals.index')->withErrors(['name' => $e->getMessage()]);
        }

        return redirect()->route('proposals.index')->with('status', "Renamed to {$proposal->proposed_name}.");
    }

    public function destroy(int $proposal): RedirectResponse
    {
        $row = $this->currentLearner->require()->proposals()->findOrFail($proposal);

        try {
            $this->proposals->remove($row);
        } catch (DomainException $e) {
            return redirect()->route('proposals.index')->withErrors(['proposal' => $e->getMessage()]);
        }

        return redirect()->route('proposals.index')->with('status', "Removed {$row->proposed_name}.");
    }
}
