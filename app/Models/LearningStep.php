<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StepStatus;
use Database\Factories\LearningStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningStep extends Model
{
    /** @use HasFactory<LearningStepFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'learning_path_id',
        'goal_requirement_id',
        'outcome_key',
        'skill_label',
        'title',
        'exercise',
        'rationale',
        'estimated_minutes',
        'completion_criterion',
        'status',
        'sort_order',
        'completed_at',
        'is_optional',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estimated_minutes' => 'integer',
            'status' => StepStatus::class,
            'sort_order' => 'integer',
            'completed_at' => 'datetime',
            'is_optional' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<LearningPath, $this>
     */
    public function path(): BelongsTo
    {
        return $this->belongsTo(LearningPath::class, 'learning_path_id');
    }

    /**
     * @return BelongsTo<GoalRequirement, $this>
     */
    public function requirement(): BelongsTo
    {
        return $this->belongsTo(GoalRequirement::class, 'goal_requirement_id');
    }
}
