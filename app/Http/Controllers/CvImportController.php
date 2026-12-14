<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ImportCvRequest;
use App\Services\Profile\CvDraftService;
use App\Services\Profile\CvTextExtractor;
use App\Services\Profile\UnreadableCvException;
use App\Support\CurrentLearner;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Turns a CV into a draft for the selected learner. The CV itself is not kept.
 */
final class CvImportController extends Controller
{
    public function __construct(
        private readonly CurrentLearner $currentLearner,
        private readonly CvDraftService $drafts,
    ) {}

    public function create(): View
    {
        return view('profile.import', ['samples' => ImportCvRequest::SAMPLES]);
    }

    public function store(ImportCvRequest $request, CvTextExtractor $extractor): RedirectResponse
    {
        $learner = $this->currentLearner->require();

        try {
            $draft = $this->drafts->extract($request->cvText($extractor));
        } catch (UnreadableCvException) {
            return $this->recover();
        }

        if ($draft->skills === []) {
            return $this->recover();
        }

        $this->drafts->store($draft);
        ProfileDraftController::claim($learner);

        return redirect()->route('profile.draft');
    }

    private function recover(): RedirectResponse
    {
        return redirect()->route('profile.import')->with('cv_recovery', true);
    }
}
