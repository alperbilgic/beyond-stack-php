<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LearnerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearnerSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_two_fictional_learners(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('skills', 100);
        $this->assertDatabaseCount('learners', 2);
        $this->assertDatabaseCount('learner_skills', 8);
        $this->assertSame(0, User::count());

        $builder = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $this->assertSame('Django API Builder', $builder->display_name);
        $this->assertSame(
            'Built and maintained REST APIs with Django and SQL for four years.',
            $builder->experience_summary,
        );

        $builderSkills = $builder->skills()->with('skill')->get()->keyBy(
            static fn (LearnerSkill $ls): string => $ls->label(),
        );
        $this->assertSame(
            ['Django', 'Python', 'REST API', 'SQL'],
            collect($builderSkills->keys())->sort()->values()->all(),
        );

        $this->assertSame(SkillLevel::WorkIndependently, $builderSkills['Python']->level);
        $this->assertSame(SkillIntent::Known, $builderSkills['Python']->intent);
        $this->assertNull($builderSkills['Python']->evidence_note);

        $this->assertSame(SkillLevel::WorkIndependently, $builderSkills['Django']->level);
        $this->assertSame(SkillIntent::Known, $builderSkills['Django']->intent);
        $this->assertSame('Built REST endpoints with Django REST framework', $builderSkills['Django']->evidence_note);

        $this->assertSame(SkillLevel::WorkIndependently, $builderSkills['REST API']->level);
        $this->assertSame(SkillIntent::Known, $builderSkills['REST API']->intent);
        $this->assertSame('Implemented REST endpoints for a task tracker', $builderSkills['REST API']->evidence_note);

        $this->assertSame(SkillLevel::WorkIndependently, $builderSkills['SQL']->level);
        $this->assertSame(SkillIntent::Known, $builderSkills['SQL']->intent);
        $this->assertSame('Wrote SQL queries and migrations', $builderSkills['SQL']->evidence_note);

        $consumer = Learner::query()->where('slug', 'api-consumer')->firstOrFail();
        $this->assertSame('API Consumer', $consumer->display_name);
        $this->assertSame(
            'Frontend developer who consumed REST APIs from React; has not implemented server routes.',
            $consumer->experience_summary,
        );

        $consumerSkills = $consumer->skills()->with('skill')->get()->keyBy(
            static fn (LearnerSkill $ls): string => $ls->label(),
        );
        $this->assertSame(
            ['JSON', 'JavaScript', 'REST API', 'React.js'],
            collect($consumerSkills->keys())->sort()->values()->all(),
        );

        $this->assertSame(SkillLevel::WorkIndependently, $consumerSkills['JavaScript']->level);
        $this->assertSame(SkillIntent::Known, $consumerSkills['JavaScript']->intent);
        $this->assertNull($consumerSkills['JavaScript']->evidence_note);

        $this->assertSame(SkillLevel::WorkIndependently, $consumerSkills['React.js']->level);
        $this->assertSame(SkillIntent::Known, $consumerSkills['React.js']->intent);
        $this->assertNull($consumerSkills['React.js']->evidence_note);

        $this->assertSame(SkillLevel::FollowExample, $consumerSkills['REST API']->level);
        $this->assertSame(SkillIntent::Known, $consumerSkills['REST API']->intent);
        $this->assertSame('Consumed REST APIs from the frontend', $consumerSkills['REST API']->evidence_note);

        $this->assertSame(SkillLevel::FollowExample, $consumerSkills['JSON']->level);
        $this->assertSame(SkillIntent::Known, $consumerSkills['JSON']->intent);
        $this->assertNull($consumerSkills['JSON']->evidence_note);

        // Running DatabaseSeeder twice does not duplicate learners, learner_skills, or skills.
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(100, Skill::count());
        $this->assertSame(2, Learner::count());
        $this->assertSame(8, LearnerSkill::count());
    }

    public function test_learner_seeder_works_standalone(): void
    {
        $this->seed(LearnerSeeder::class);

        $this->assertDatabaseCount('skills', 100);
        $this->assertDatabaseCount('learners', 2);
        $this->assertDatabaseCount('learner_skills', 8);
    }
}
