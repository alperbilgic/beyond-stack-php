<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GapStatus;
use App\Enums\RequirementSource;
use App\Enums\SkillLevel;
use Database\Factories\GoalRequirementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoalRequirement extends Model
{
    /** @use HasFactory<GoalRequirementFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'goal_id',
        'skill_id',
        'skill_proposal_id',
        'custom_skill_name',
        'capability_key',
        'source',
        'required_level',
        'reason',
        'gap_status',
        'skip_reason',
        'clarification_question',
        'clarification_answer',
        'is_essential',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => RequirementSource::class,
            'required_level' => SkillLevel::class,
            'gap_status' => GapStatus::class,
            'is_essential' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Goal, $this>
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    /**
     * @return BelongsTo<Skill, $this>
     */
    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    /**
     * @return BelongsTo<SkillProposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(SkillProposal::class, 'skill_proposal_id');
    }
}
