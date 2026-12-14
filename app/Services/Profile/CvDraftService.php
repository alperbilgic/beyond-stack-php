<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Data\CvExtractionResult;
use App\Models\Skill;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmUnavailableException;

final class CvDraftService
{
    private const SESSION_KEY = 'cv_draft';

    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly DeterministicCvExtractor $fallback,
    ) {}

    public function extract(string $text): CvExtractionResult
    {
        $catalog = Skill::query()->where('is_catalog', true)->orderBy('id')->get()
            ->map(static fn (Skill $skill): array => [
                'id' => $skill->id,
                'name' => $skill->name,
                'parent_id' => $skill->parent_id,
            ])
            ->all();

        try {
            return $this->llm->extractProfileFromCv($text, $catalog);
        } catch (LlmUnavailableException $e) {
            return $this->fallback->extract($text, $e->reason);
        }
    }

    public function store(CvExtractionResult $r): void
    {
        session()->put(self::SESSION_KEY, $r->toArray());
    }

    public function current(): ?CvExtractionResult
    {
        $draft = session(self::SESSION_KEY);

        return is_array($draft) ? CvExtractionResult::fromArray($draft) : null;
    }

    public function discard(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}
