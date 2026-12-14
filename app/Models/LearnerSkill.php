<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use Database\Factories\LearnerSkillFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearnerSkill extends Model
{
    /** @use HasFactory<LearnerSkillFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'learner_id',
        'skill_id',
        'custom_name',
        'level',
        'intent',
        'evidence_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => SkillLevel::class,
            'intent' => SkillIntent::class,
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
    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    public function label(): string
    {
        return $this->skill->name ?? (string) $this->custom_name;
    }
}
