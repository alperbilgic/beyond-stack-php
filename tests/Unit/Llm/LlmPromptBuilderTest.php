<?php

declare(strict_types=1);

namespace Tests\Unit\Llm;

use App\Services\Llm\LlmPromptBuilder;
use PHPUnit\Framework\TestCase;

class LlmPromptBuilderTest extends TestCase
{
    public function test_interpret_goal_prompt_instructs_llm_to_select_catalog_target_skills(): void
    {
        $messages = (new LlmPromptBuilder)->interpretGoal(
            'I want to be a platforms engineer',
            [],
            [
                ['id' => 10, 'name' => 'Docker', 'parent_id' => null],
                ['id' => 11, 'name' => 'Terraform', 'parent_id' => null],
            ],
        );

        $this->assertCount(2, $messages);
        $this->assertSame('system', $messages[0]['role']);
        $this->assertStringContainsString('3 to 6', $messages[0]['content']);
        $this->assertStringContainsString('targetSkillIds', $messages[0]['content']);
    }
}
