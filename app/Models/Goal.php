<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GoalStatus;
use App\Enums\GoalType;
use App\Enums\InterpretationMode;
use App\Enums\PathStatus;
use Database\Factories\GoalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Goal extends Model
{
    /** @use HasFactory<GoalFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'learner_id',
        'raw_input',
        'agreed_outcome',
        'scope_notes',
        'goal_type',
        'status',
        'interpretation_mode',
        'fallback_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'goal_type' => GoalType::class,
            'status' => GoalStatus::class,
            'interpretation_mode' => InterpretationMode::class,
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
     * @return HasMany<GoalRequirement, $this>
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(GoalRequirement::class);
    }

    /**
     * @return HasMany<LearningPath, $this>
     */
    public function paths(): HasMany
    {
        return $this->hasMany(LearningPath::class);
    }

    public function activePath(): ?LearningPath
    {
        return $this->paths()->where('status', PathStatus::Active)->latest('id')->first();
    }
}
