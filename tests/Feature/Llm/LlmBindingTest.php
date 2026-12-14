<?php

declare(strict_types=1);

namespace Tests\Feature\Llm;

use App\Data\CvExtractionResult;
use App\Data\GapReport;
use App\Data\GoalContext;
use App\Data\LearnerContext;
use App\Data\PersonalizedPathResult;
use App\Enums\GoalType;
use App\Enums\LlmFailureReason;
use App\Enums\PathGenerationMode;
use App\Services\Llm\DisabledLlmClient;
use App\Services\Llm\LlmClientInterface;
use App\Services\Llm\LlmOutageSwitch;
use App\Services\Llm\LlmUnavailableException;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class LlmBindingTest extends TestCase
{
    public function test_default_binding_is_disabled_client(): void
    {
        $this->assertInstanceOf(DisabledLlmClient::class, app(LlmClientInterface::class));

        $this->expectExceptionObject(new LlmUnavailableException(LlmFailureReason::Disabled));
        app(LlmClientInterface::class)->interpretGoal('x', [], []);
    }

    public function test_disabled_client_throws_disabled_for_every_method(): void
    {
        $client = new DisabledLlmClient;

        foreach ([
            fn () => $client->extractProfileFromCv('cv', []),
            fn () => $client->personalizePath(...$this->pathArguments()),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected LlmUnavailableException');
            } catch (LlmUnavailableException $e) {
                $this->assertSame(LlmFailureReason::Disabled, $e->reason);
            }
        }
    }

    public function test_exception_keeps_reason_message_and_previous(): void
    {
        $previous = new \RuntimeException('timeout');
        $e = new LlmUnavailableException(LlmFailureReason::Transport, 'Network down', $previous);

        $this->assertSame(LlmFailureReason::Transport, $e->reason);
        $this->assertSame('Network down', $e->getMessage());
        $this->assertSame($previous, $e->getPrevious());
    }

    public function test_outage_switch_reads_session_and_config(): void
    {
        $switch = app(LlmOutageSwitch::class);
        $this->assertFalse($switch->isForced());
        $switch->setForced(true);
        $this->assertTrue($switch->isForced());
        config(['llm.force_failure' => true]);
        $switch->setForced(false);
        $this->assertTrue($switch->isForced());
    }

    public function test_outage_switch_stores_the_flag_in_the_session(): void
    {
        app(LlmOutageSwitch::class)->setForced(true);

        $this->assertTrue(session('llm_outage'));
        $this->assertSame(app(LlmOutageSwitch::class), app(LlmOutageSwitch::class));
    }

    public function test_fake_client_returns_scripted_results_and_failures(): void
    {
        $fake = FakeLlmClient::bind()->failWith(LlmFailureReason::Transport, 'personalizePath');

        $this->assertSame($fake, app(LlmClientInterface::class));
        $this->assertFailsWith(LlmFailureReason::Disabled, fn () => app(LlmClientInterface::class)->interpretGoal('x', [], []));
        $this->assertFailsWith(LlmFailureReason::Transport, fn () => app(LlmClientInterface::class)->personalizePath(...$this->pathArguments()));
        $this->assertSame(1, $fake->calls('interpretGoal'));
        $this->assertSame(1, $fake->calls('personalizePath'));
        $this->assertSame(0, $fake->calls('extractProfileFromCv'));
    }

    public function test_fake_client_returns_configured_results(): void
    {
        $extraction = new CvExtractionResult([], ['note'], false, null);
        $path = new PersonalizedPathResult([], PathGenerationMode::Personalized, null);
        $fake = FakeLlmClient::bind()->willExtract($extraction)->willPersonalize($path);

        $this->assertSame($extraction, $fake->extractProfileFromCv('cv', []));
        $this->assertSame($path, $fake->personalizePath(...$this->pathArguments()));
        $this->assertSame(1, $fake->calls('extractProfileFromCv'));
    }

    public function test_fake_client_fails_every_method_when_no_method_is_named(): void
    {
        $fake = FakeLlmClient::bind()
            ->willExtract(new CvExtractionResult([], [], false, null))
            ->failWith(LlmFailureReason::InvalidResponse);

        $this->assertFailsWith(LlmFailureReason::InvalidResponse, fn () => $fake->extractProfileFromCv('cv', []));
        $this->assertFailsWith(LlmFailureReason::InvalidResponse, fn () => $fake->interpretGoal('x', [], []));
    }

    /**
     * @return array{LearnerContext, GoalContext, GapReport}
     */
    private function pathArguments(): array
    {
        return [
            new LearnerContext(1, 'Learner', null, []),
            new GoalContext(1, 'Raw', 'Outcome', GoalType::Project, null),
            new GapReport(1, [], false, []),
        ];
    }

    private function assertFailsWith(LlmFailureReason $reason, \Closure $call): void
    {
        try {
            $call();
            $this->fail('Expected LlmUnavailableException with '.$reason->value);
        } catch (LlmUnavailableException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
