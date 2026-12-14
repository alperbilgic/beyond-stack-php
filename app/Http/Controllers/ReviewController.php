<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ProposalStatus;
use App\Http\Requests\DeclineProposalRequest;
use App\Http\Requests\MatchProposalRequest;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Review\ProposalService;
use App\Support\CurrentLearner;
use Closure;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The review queue of the one designated reviewer (decision D3, no RBAC):
 * approve, match or decline pending proposals.
 */
final class ReviewController extends Controller
{
    private const CHANGED = 'This proposal changed since you opened the queue. Check it and decide again.';

    public function __construct(
        private readonly ProposalService $proposals,
        private readonly CurrentLearner $currentLearner,
    ) {}

    public function index(): View
    {
        return view('review.index', [
            'proposals' => SkillProposal::query()
                ->where('status', ProposalStatus::Pending)
                ->with('learner')
                ->orderBy('id')
                ->get(),
            'skills' => Skill::query()->where('is_catalog', true)->orderBy('name')->get(['id', 'name']),
            'hasLearner' => $this->currentLearner->get() !== null,
        ]);
    }

    public function approve(Request $request, int $proposal): RedirectResponse
    {
        return $this->decide($request, $proposal, function (SkillProposal $row): string {
            $skill = $this->proposals->approve($row);

            return "Approved: {$skill->name} is now in the catalog.";
        });
    }

    public function match(MatchProposalRequest $request, int $proposal): RedirectResponse
    {
        return $this->decide($request, $proposal, function (SkillProposal $row) use ($request): string {
            $skill = $request->skill();
            $this->proposals->match($row, $skill);

            return "Matched {$row->proposed_name} to {$skill->name}.";
        });
    }

    public function decline(DeclineProposalRequest $request, int $proposal): RedirectResponse
    {
        return $this->decide($request, $proposal, function (SkillProposal $row) use ($request): string {
            $this->proposals->decline($row, $request->reason());

            return "Declined {$row->proposed_name}.";
        });
    }

    /**
     * Runs one decision on the proposal the reviewer saw. The learner may have
     * renamed it since the queue was shown, and it may be decided already.
     *
     * @param  Closure(SkillProposal): string  $decision  returns the status message
     */
    private function decide(Request $request, int $id, Closure $decision): RedirectResponse
    {
        $proposal = SkillProposal::query()->findOrFail($id);

        if ($request->input('proposed_name') !== $proposal->proposed_name) {
            return redirect()->route('review.index')->withErrors(['proposal' => self::CHANGED]);
        }

        try {
            $status = $decision($proposal);
        } catch (DomainException $e) {
            return redirect()->route('review.index')->withErrors(['proposal' => $e->getMessage()]);
        }

        return redirect()->route('review.index')->with('status', $status);
    }
}
