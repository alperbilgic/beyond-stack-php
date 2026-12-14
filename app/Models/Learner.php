<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GoalStatus;
use Carbon\CarbonImmutable;
use Database\Factories\LearnerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property ?CarbonImmutable $last_active_on
 */
class Learner extends Model
{
    /** @use HasFactory<LearnerFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'display_name',
        'experience_summary',
        'daily_budget_minutes',
        'last_active_on',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily_budget_minutes' => 'integer',
            'last_active_on' => 'immutable_date',
        ];
    }

    /**
     * @return HasMany<LearnerSkill, $this>
     */
    public function skills(): HasMany
    {
        return $this->hasMany(LearnerSkill::class);
    }

    /**
     * @return HasMany<SkillProposal, $this>
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(SkillProposal::class);
    }

    /**
     * @return HasMany<Goal, $this>
     */
    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }

    /**
     * The latest goal that is not completed, else the latest goal.
     */
    public function currentGoal(): ?Goal
    {
        return $this->goals()->where('status', '!=', GoalStatus::Completed)->latest()->latest('id')->first()
            ?? $this->goals()->latest()->latest('id')->first();
    }
}
