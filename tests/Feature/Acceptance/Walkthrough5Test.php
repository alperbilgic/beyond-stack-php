<?php

declare(strict_types=1);

namespace Tests\Feature\Acceptance;

use App\Models\Learner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class Walkthrough5Test extends TestCase
{
    use RefreshDatabase;

    private const OUTCOME = 'Build a Laravel API that lists tasks and accepts a new task.';

    public function test_endpoint_builders_and_api_consumers_get_different_first_exercises_with_reasons(): void
    {
        $this->seed([SkillCatalogSeeder::class, LearnerSeeder::class]);
        Http::fake([])->preventStrayRequests();

        $builder = Learner::query()->where('slug', 'django-api-builder')->sole();
        $builderExercise = $this->nextExercise($this->buildPathFor($builder));
        $this->assertSame('Port a list endpoint you have written before', $builderExercise['title']);
        $this->assertSame('Create GET /tasks in Laravel.', $builderExercise['prompt']);
        $builderPath = $builder->goals()->sole()->activePath();
        $this->assertNotNull($builderPath);
        $this->assertDatabaseMissing('learning_steps', [
            'learning_path_id' => $builderPath->id,
            'outcome_key' => 'http:request-basics',
        ]);

        $consumer = Learner::query()->where('slug', 'api-consumer')->sole();
        $consumerExercise = $this->nextExercise($this->buildPathFor($consumer));
        $this->assertSame('Read a request and its response', $consumerExercise['title']);
        $this->assertSame('Call a sample endpoint and identify the request method, status and JSON body.', $consumerExercise['prompt']);

        $this->assertStringContainsString('Built REST endpoints with Django', $builderExercise['reason']);
        $this->assertStringContainsString('Consumed REST APIs from the frontend', $consumerExercise['reason']);
    }

    /** @return TestResponse<Response> */
    private function buildPathFor(Learner $learner): TestResponse
    {
        $this->post(route('learners.switch', $learner))->assertRedirectToRoute('home');
        $description = $this->post(route('goals.store-description'), ['description' => self::OUTCOME]);
        $goal = $learner->goals()->sole();
        $description->assertRedirectToRoute('gap.show', $goal);
        $this->get(route('gap.show', $goal))->assertOk()->assertSeeText(self::OUTCOME)->assertSeeText('Build my path');

        $this->post(route('path.build', $goal))->assertRedirectToRoute('path.show', $goal);

        return $this->get(route('path.show', $goal))->assertOk();
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return array{title: string, prompt: string, reason: string}
     */
    private function nextExercise(TestResponse $page): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$page->getContent());
        $xpath = new DOMXPath($document);
        $card = $xpath->query('//*[@id="next-exercise"]')->item(0);
        $this->assertNotNull($card);

        return [
            'title' => (string) $xpath->evaluate('normalize-space(.//h3)', $card),
            'prompt' => (string) $xpath->evaluate('string(.//dt[.="Exercise"]/following-sibling::dd[1])', $card),
            'reason' => (string) $xpath->evaluate('string(.//dt[.="Why now"]/following-sibling::dd[1])', $card),
        ];
    }
}
