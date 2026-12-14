<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProposalStatus;
use App\Enums\SkillIntent;
use Database\Factories\SkillProposalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SkillProposal extends Model
{
    /** @use HasFactory<SkillProposalFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'learner_id',
        'proposed_name',
        'intent',
        'status',
        'resolved_skill_id',
        'reviewer_reason',
        'review_version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'intent' => SkillIntent::class,
            'status' => ProposalStatus::class,
            'review_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }

    /**
     * @return BelongsTo<Skill, $this>
     */
    public function resolvedSkill(): BelongsTo
    {
        return $this->belongsTo(Skill::class, 'resolved_skill_id');
    }
}
