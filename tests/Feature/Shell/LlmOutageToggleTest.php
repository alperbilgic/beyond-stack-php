<?php

declare(strict_types=1);

namespace Tests\Feature\Shell;

use App\Models\Learner;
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

    public function test_badge_shows_on_when_llm_enabled(): void
    {
        config(['llm.enabled' => true]);

        $this->get(route('learners.index'))->assertOk()->assertSee('LLM: on');
    }

    public function test_toggle_works_without_selected_learner(): void
    {
        $this->from(route('learners.index'))
            ->post(route('llm.outage'))
            ->assertRedirect(route('learners.index'));

        $this->get(route('learners.index'))->assertSee('LLM: simulated outage');
    }
}
