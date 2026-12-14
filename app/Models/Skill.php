<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SkillFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Skill extends Model
{
    /** @use HasFactory<SkillFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'name',
        'parent_id',
        'is_catalog',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_catalog' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Skill, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Skill::class, 'parent_id');
    }

    /**
     * @return HasMany<Skill, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Skill::class, 'parent_id');
    }

    /**
     * @return HasMany<LearnerSkill, $this>
     */
    public function learnerSkills(): HasMany
    {
        return $this->hasMany(LearnerSkill::class);
    }
}
