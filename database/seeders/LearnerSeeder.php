<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Services\Catalog\SkillCatalogImporter;
use App\Services\Catalog\SkillMatcher;
use Illuminate\Database\Seeder;
use RuntimeException;

class LearnerSeeder extends Seeder
{
    public function run(): void
    {
        if (Skill::query()->where('is_catalog', true)->doesntExist()) {
            app(SkillCatalogImporter::class)->import();
        }

        $matcher = app(SkillMatcher::class);

        $learners = [
            [
                'slug' => 'django-api-builder',
                'display_name' => 'Django API Builder',
                'experience_summary' => 'Built and maintained REST APIs with Django and SQL for four years.',
                'skills' => [
                    [
                        'name' => 'Python',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => null,
                    ],
                    [
                        'name' => 'Django',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => 'Built REST endpoints with Django REST framework',
                    ],
                    [
                        'name' => 'REST API',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => 'Implemented REST endpoints for a task tracker',
                    ],
                    [
                        'name' => 'SQL',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => 'Wrote SQL queries and migrations',
                    ],
                ],
            ],
            [
                'slug' => 'api-consumer',
                'display_name' => 'API Consumer',
                'experience_summary' => 'Frontend developer who consumed REST APIs from React; has not implemented server routes.',
                'skills' => [
                    [
                        'name' => 'JavaScript',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => null,
                    ],
                    [
                        'name' => 'React.js',
                        'level' => SkillLevel::WorkIndependently,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => null,
                    ],
                    [
                        'name' => 'REST API',
                        'level' => SkillLevel::FollowExample,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => 'Consumed REST APIs from the frontend',
                    ],
                    [
                        'name' => 'JSON',
                        'level' => SkillLevel::FollowExample,
                        'intent' => SkillIntent::Known,
                        'evidence_note' => null,
                    ],
                ],
            ],
        ];

        foreach ($learners as $definition) {
            $learner = Learner::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                [
                    'display_name' => $definition['display_name'],
                    'experience_summary' => $definition['experience_summary'],
                ],
            );

            foreach ($definition['skills'] as $skillData) {
                $skill = $matcher->findByName($skillData['name']);
                if ($skill === null) {
                    throw new RuntimeException("Required catalog skill not found: {$skillData['name']}");
                }

                LearnerSkill::query()->updateOrCreate(
                    [
                        'learner_id' => $learner->id,
                        'skill_id' => $skill->id,
                        'intent' => $skillData['intent']->value,
                    ],
                    [
                        'custom_name' => null,
                        'level' => $skillData['level'],
                        'intent' => $skillData['intent'],
                        'evidence_note' => $skillData['evidence_note'],
                    ],
                );
            }
        }
    }
}
