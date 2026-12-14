<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\SkillIntent;
use App\Enums\SkillLevel;
use App\Models\Learner;
use App\Models\LearnerSkill;
use App\Models\Skill;
use App\Support\CurrentLearner;
use Database\Seeders\LearnerSeeder;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProfileEditTest extends TestCase
{
    use RefreshDatabase;

    private Learner $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillCatalogSeeder::class);
        $this->learner = Learner::factory()->create();
        $this->select($this->learner);
    }

    public function test_manual_entry_without_cv(): void
    {
        $php = $this->skill('PHP');

        $this->get(route('profile.show'))->assertOk()->assertSee('name="skill_id"', false);
        $this->post(route('profile.skills.store'), [
            'skill_id' => $php->id,
            'intent' => 'target',
            'level' => 'follow_example',
        ])->assertRedirect(route('profile.show'));

        $saved = $this->learner->skills()->sole();
        $this->assertSame($php->id, $saved->skill_id);
        $this->assertSame(SkillIntent::Target, $saved->intent);
        $this->assertSame(SkillLevel::FollowExample, $saved->level);
    }

    public function test_adding_a_saved_skill_again_keeps_its_evidence(): void
    {
        $saved = $this->learnerSkill($this->learner, 'PHP', ['evidence_note' => 'Shipped a PHP tool.']);

        $this->post(route('profile.skills.store'), [
            'skill_id' => $saved->skill_id,
            'intent' => 'known',
            'level' => 'guide_others',
            'evidence_note' => '',
        ]);

        $saved = $this->learner->skills()->sole();
        $this->assertSame('Shipped a PHP tool.', $saved->evidence_note);
        $this->assertSame(SkillLevel::GuideOthers, $saved->level);
    }

    public function test_invalid_skill_is_rejected(): void
    {
        $this->post(route('profile.skills.store'), ['skill_id' => 999999, 'intent' => 'x', 'level' => 'y'])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['skill_id', 'intent', 'level']);

        $this->assertSame(0, LearnerSkill::query()->count());
    }

    public function test_array_input_is_rejected_without_breaking_the_page(): void
    {
        $saved = $this->learnerSkill($this->learner, 'PHP');
        $input = ['skill_id' => ['x'], 'intent' => ['x'], 'level' => ['x'], 'evidence_note' => ['x']];

        foreach ([['post', route('profile.skills.store')], ['put', route('profile.skills.update', $saved)]] as [$method, $url]) {
            $this->{$method}($url, $input)->assertRedirect(route('profile.show'));
            $this->get(route('profile.show'))
                ->assertOk()
                ->assertSee('The selected intent is invalid.')
                ->assertSee('The selected level is invalid.');
        }

        $this->assertSame(SkillLevel::Unknown, $saved->refresh()->level);
    }

    public function test_profile_reopens_with_saved_skills(): void
    {
        $this->seed(LearnerSeeder::class);
        $seeded = Learner::query()->where('slug', 'django-api-builder')->firstOrFail();
        $this->select($seeded);

        $this->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Django')
            ->assertSee('REST API')
            ->assertSee('Built REST endpoints with Django REST framework')
            ->assertSee($seeded->experience_summary)
            ->assertSee(route('profile.import'));
    }

    public function test_profile_summary_is_a_short_secondary_note(): void
    {
        $this->learner->update(['experience_summary' => 'Four years of fictional backend work.']);
        $this->learnerSkill($this->learner, 'PHP');

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$this->get(route('profile.show'))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $note = '//h2[normalize-space()="Your skills"]/following::*[contains(concat(" ", @class, " "), " profile-summary ")]';

        $this->assertSame(1.0, $xpath->evaluate("count({$note})"));
        $this->assertStringContainsString('Four years of fictional backend work.', (string) $xpath->evaluate("string({$note})"));
        $this->assertSame(1, substr_count((string) $document->textContent, 'Four years of fictional backend work.'));
    }

    public function test_long_and_unlisted_names_are_shown(): void
    {
        $name = str_repeat('Unbroken', 30);
        LearnerSkill::factory()->for($this->learner)->create(['skill_id' => null, 'custom_name' => $name]);

        $this->get(route('profile.show'))->assertOk()->assertSee($name)->assertSee('not in catalog');
    }

    public function test_skill_can_be_corrected_and_removed(): void
    {
        $saved = $this->learnerSkill($this->learner, 'PHP');

        $this->put(route('profile.skills.update', $saved), [
            'intent' => 'target',
            'level' => 'work_independently',
            'evidence_note' => 'Wrote a PHP script.',
        ])->assertRedirect(route('profile.show'));

        $saved->refresh();
        $this->assertSame(SkillIntent::Target, $saved->intent);
        $this->assertSame(SkillLevel::WorkIndependently, $saved->level);
        $this->assertSame('Wrote a PHP script.', $saved->evidence_note);

        $this->delete(route('profile.skills.destroy', $saved))->assertRedirect(route('profile.show'));
        $this->assertModelMissing($saved);
    }

    public function test_update_cannot_create_a_duplicate_entry(): void
    {
        $known = $this->learnerSkill($this->learner, 'PHP');
        $this->learnerSkill($this->learner, 'PHP', ['intent' => SkillIntent::Target]);

        $this->put(route('profile.skills.update', $known), ['intent' => 'target', 'level' => 'unknown'])
            ->assertSessionHasErrors('intent');

        $this->assertSame(SkillIntent::Known, $known->refresh()->intent);
    }

    public function test_other_learners_skill_is_404(): void
    {
        $other = Learner::factory()->create();
        $theirs = $this->learnerSkill($other, 'PHP');

        $this->put(route('profile.skills.update', $theirs), ['intent' => 'known', 'level' => 'guide_others'])
            ->assertNotFound();
        // Ownership is checked before the input, so bad input reveals nothing either.
        $this->put(route('profile.skills.update', $theirs), [])->assertNotFound();
        $this->delete(route('profile.skills.destroy', $theirs))->assertNotFound();
        $this->delete('/profile/skills/99999999999999999999')->assertNotFound();

        $this->assertModelExists($theirs);
        $this->assertSame($theirs->level, $theirs->fresh()?->level);
        $this->get(route('profile.show'))->assertDontSee(route('profile.skills.update', $theirs));
    }

    public function test_the_skill_route_binding_is_scoped_to_the_current_learner(): void
    {
        $mine = $this->learnerSkill($this->learner, 'PHP');
        $theirs = $this->learnerSkill(Learner::factory()->create(), 'PHP');
        session()->put(CurrentLearner::SESSION_KEY, $this->learner->id);
        $binding = Route::getBindingCallback('learnerSkill');

        $this->assertNotNull($binding);
        $this->assertTrue($mine->is($binding((string) $mine->id)));
        $this->expectException(ModelNotFoundException::class);
        $binding((string) $theirs->id);
    }

    public function test_another_learners_skill_stays_404_without_the_scoped_binding(): void
    {
        $theirs = $this->learnerSkill(Learner::factory()->create(), 'PHP');
        // Cached routes do not register Route::bind, which leaves a global lookup.
        Route::bind('learnerSkill', static fn (string $value): LearnerSkill => LearnerSkill::query()->findOrFail((int) $value));

        $this->put(route('profile.skills.update', $theirs), [])->assertNotFound();
        $this->delete(route('profile.skills.destroy', $theirs))->assertNotFound();
        $this->assertModelExists($theirs);
    }

    private function select(Learner $learner): void
    {
        $this->withSession([CurrentLearner::SESSION_KEY => $learner->id]);
    }

    private function skill(string $name): Skill
    {
        return Skill::query()->where('name', $name)->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    private function learnerSkill(Learner $learner, string $name, array $attributes = []): LearnerSkill
    {
        return LearnerSkill::factory()->for($learner)->create($attributes + [
            'skill_id' => $this->skill($name)->id,
            'custom_name' => null,
            'intent' => SkillIntent::Known,
            'level' => SkillLevel::Unknown,
        ]);
    }
}
