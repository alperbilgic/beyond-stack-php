<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use Database\Factories\LearningPathFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LearningPath extends Model
{
    /** @use HasFactory<LearningPathFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'goal_id',
        'generation_mode',
        'fallback_reason',
        'total_estimated_minutes',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'generation_mode' => PathGenerationMode::class,
            'total_estimated_minutes' => 'integer',
            'status' => PathStatus::class,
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
     * @return HasMany<LearningStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(LearningStep::class)->orderBy('sort_order');
    }
}
