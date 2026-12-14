<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\PlannedStep;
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
        'instructions',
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
            'instructions' => 'array',
        ];
    }

    /**
     * The stored instructions as trimmed, nonblank strings in their order.
     * A legacy row (null) or an empty list gives [].
     *
     * @return list<string>
     */
    public function instructionList(): array
    {
        return self::normalizeInstructions($this->instructions);
    }

    /**
     * The string entries of a list, trimmed of any Unicode whitespace
     * (PlannedStep::trimInstruction), without blanks, in order.
     * Anything that is not an array gives [].
     *
     * @return list<string>
     */
    public static function normalizeInstructions(mixed $instructions): array
    {
        if (! is_array($instructions)) {
            return [];
        }

        $list = [];
        foreach ($instructions as $instruction) {
            $text = is_string($instruction) ? PlannedStep::trimInstruction($instruction) : '';
            if ($text !== '') {
                $list[] = $text;
            }
        }

        return $list;
    }

    /**
     * A short fingerprint of the ordered instructions: the first 12 hex
     * characters of the SHA-256 of their JSON list. A checklist keyed by it
     * starts fresh when a revision rewrites or reorders the instructions.
     */
    public function instructionsDigest(): string
    {
        return substr(hash('sha256', json_encode($this->instructionList(), JSON_THROW_ON_ERROR)), 0, 12);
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
