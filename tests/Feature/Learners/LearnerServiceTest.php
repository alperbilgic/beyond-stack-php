<?php

declare(strict_types=1);

namespace Tests\Feature\Learners;

use App\Models\Learner;
use App\Services\Learners\LearnerService;
use App\Support\CurrentLearner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fixture rows come from factories and inserts made in each test (D20).
 */
class LearnerServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_select_uses_name_slug_and_selects_learner(): void
    {
        $learner = app(LearnerService::class)->createAndSelect('Test Learner');

        $this->assertSame('test-learner', $learner->slug);
        $this->assertSame('Test Learner', $learner->display_name);
        $this->assertSame($learner->id, session(CurrentLearner::SESSION_KEY));
    }

    public function test_create_and_select_skips_taken_slugs(): void
    {
        Learner::factory()->create(['slug' => 'test-learner']);
        Learner::factory()->create(['slug' => 'test-learner-2']);

        $learner = app(LearnerService::class)->createAndSelect('Test Learner');

        $this->assertSame('test-learner-3', $learner->slug);
    }

    public function test_name_without_slug_characters_falls_back_to_learner(): void
    {
        $learner = app(LearnerService::class)->createAndSelect('!!!');

        $this->assertSame('learner', $learner->slug);
    }

    public function test_create_and_select_retries_when_slug_is_taken_concurrently(): void
    {
        $raced = false;
        Learner::creating(function (Learner $learner) use (&$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            // Another request inserts the same free slug between our check and our insert.
            $this->insertConflictingRow((string) $learner->slug);
        });

        $learner = app(LearnerService::class)->createAndSelect('Race Learner');

        $this->assertSame('race-learner-2', $learner->slug);
        $this->assertTrue($learner->exists);
        $this->assertSame($learner->id, session(CurrentLearner::SESSION_KEY));
        $this->assertTrue(Learner::query()->where('slug', 'race-learner')->exists());
    }

    public function test_selection_is_unchanged_when_every_attempt_conflicts(): void
    {
        Learner::creating(function (Learner $learner): void {
            $this->insertConflictingRow((string) $learner->slug);
        });

        try {
            app(LearnerService::class)->createAndSelect('Busy Learner');
            $this->fail('Expected a unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            $this->assertNull(session(CurrentLearner::SESSION_KEY));
        }
    }

    public function test_switch_to_selects_learner(): void
    {
        $learner = Learner::factory()->create();

        app(LearnerService::class)->switchTo($learner);

        $this->assertSame($learner->id, session(CurrentLearner::SESSION_KEY));
    }

    private function insertConflictingRow(string $slug): void
    {
        DB::table('learners')->insert([
            'slug' => $slug,
            'display_name' => 'Concurrent request',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
