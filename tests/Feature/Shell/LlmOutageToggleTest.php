<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Models\Learner;
use App\Services\Llm\LlmOutageSwitch;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LlmOutageToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_outage_toggle_flips_badge(): void
    {
        $learner = Learner::factory()->create(['display_name' => 'Toggle Learner']);
        $this->post(route('learners.switch', $learner));

        $this->get('/')->assertOk()->assertSee('LLM: off')->assertDontSee('LLM: simulated outage');

        $this->post(route('llm.outage'))->assertRedirect();
        $this->get('/')->assertOk()->assertSee('LLM: simulated outage');

        $this->post(route('llm.outage'))->assertRedirect();
        $this->get('/')->assertOk()->assertSee('LLM: off')->assertDontSee('LLM: simulated outage');
    }

    public function test_llm_status_pill_and_toggle_keep_their_copy(): void
    {
        $this->seed(SkillCatalogSeeder::class);
        $learner = Learner::factory()->create(['display_name' => 'Pill Learner']);
        $this->post(route('learners.switch', $learner));

        $this->assertStatusPill('LLM: off', 'badge-muted');
        $this->get('/')->assertSee('Simulate outage')->assertDontSee('End simulated outage');

        config(['llm.enabled' => true]);
        $this->assertStatusPill('LLM: on', 'badge-success');

        $this->post(route('llm.outage'))->assertRedirect();
        $this->assertStatusPill('LLM: simulated outage', 'badge-warning');
        $this->get('/')->assertSee('End simulated outage')->assertDontSee('Set by configuration');

        config(['llm.force_failure' => true]);
        $this->assertStatusPill('LLM: simulated outage', 'badge-warning');
        $this->get('/')
            ->assertSee('Set by configuration')
            ->assertDontSee('Simulate outage')
            ->assertDontSee('End simulated outage');
    }

    public function test_badge_shows_on_when_llm_enabled(): void
    {
        config(['llm.enabled' => true]);

        $this->get(route('learners.index'))->assertOk()->assertSee('LLM: on');
    }

    public function test_toggle_without_selected_learner_redirects_and_keeps_state(): void
    {
        $this->get(route('learners.index'))
            ->assertOk()
            ->assertSee('LLM: off')
            ->assertDontSee('Simulate outage');

        $this->from(route('learners.index'))
            ->post(route('llm.outage'))
            ->assertRedirect(route('learners.index'))
            ->assertSessionMissing(LlmOutageSwitch::SESSION_KEY);

        $this->get(route('learners.index'))
            ->assertSee('LLM: off')
            ->assertDontSee('LLM: simulated outage');
    }

    public function test_configured_outage_is_fixed_and_toggle_keeps_it_on(): void
    {
        config(['llm.force_failure' => true]);
        $learner = Learner::factory()->create(['display_name' => 'Forced Learner']);
        $this->post(route('learners.switch', $learner));

        $this->get('/')
            ->assertOk()
            ->assertSee('LLM: simulated outage')
            ->assertSee('Set by configuration')
            ->assertDontSee('Simulate outage')
            ->assertDontSee('End simulated outage');

        $this->post(route('llm.outage'))
            ->assertRedirect()
            ->assertSessionHas('status', 'The simulated LLM outage is set by configuration and stays on.')
            ->assertSessionMissing(LlmOutageSwitch::SESSION_KEY);

        $this->get('/')->assertOk()->assertSee('LLM: simulated outage');
    }

    private function assertStatusPill(string $label, string $toneClass): void
    {
        $this->assertMatchesRegularExpression(
            '/<span class="badge '.$toneClass.' pill[^"]*">\s*'.preg_quote($label, '/').'\s*<\/span>/',
            (string) $this->get('/')->assertOk()->getContent(),
        );
    }
}
