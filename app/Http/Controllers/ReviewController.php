<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ProposalStatus;
use App\Http\Requests\ApproveProposalRequest;
use App\Http\Requests\DeclineProposalRequest;
use App\Http\Requests\MatchProposalRequest;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Services\Review\ProposalService;
use App\Support\CurrentLearner;
use Closure;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * The review queue of the one designated reviewer (decision D3, no RBAC):
 * approve, match or decline pending proposals.
 */
final class ReviewController extends Controller
{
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

    public function approve(ApproveProposalRequest $request, int $proposal): RedirectResponse
    {
        return $this->decide($proposal, function (SkillProposal $row) use ($request): string {
            $skill = $this->proposals->approve($row, $request->shownVersion(), $request->shownName());

            return "Approved: {$skill->name} is now in the catalog.";
        });
    }

    public function match(MatchProposalRequest $request, int $proposal): RedirectResponse
    {
        return $this->decide($proposal, function (SkillProposal $row) use ($request): string {
            $skill = $request->skill();
            $this->proposals->match($row, $skill, $request->shownVersion(), $request->shownName());

            return "Matched {$row->proposed_name} to {$skill->name}.";
        });
    }

    public function decline(DeclineProposalRequest $request, int $proposal): RedirectResponse
    {
        return $this->decide($proposal, function (SkillProposal $row) use ($request): string {
            $this->proposals->decline($row, $request->reason(), $request->shownVersion(), $request->shownName());

            return "Declined {$row->proposed_name}.";
        });
    }

    /**
     * Runs one decision. The service refuses one on a proposal that is decided
     * already or changed since the queue was shown.
     *
     * @param  Closure(SkillProposal): string  $decision  returns the status message
     */
    private function decide(int $id, Closure $decision): RedirectResponse
    {
        $proposal = SkillProposal::query()->findOrFail($id);

        try {
            $status = $decision($proposal);
        } catch (DomainException $e) {
            return redirect()->route('review.index')->withErrors(['proposal' => $e->getMessage()]);
        }

        return redirect()->route('review.index')->with('status', $status);
    }
}
