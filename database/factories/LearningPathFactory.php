<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PathGenerationMode;
use App\Enums\PathStatus;
use App\Models\Goal;
use App\Models\LearningPath;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearningPath>
 */
class LearningPathFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'goal_id' => Goal::factory(),
            'generation_mode' => PathGenerationMode::Personalized,
            'fallback_reason' => null,
            'total_estimated_minutes' => 0,
            'status' => PathStatus::Active,
        ];
    }
}
