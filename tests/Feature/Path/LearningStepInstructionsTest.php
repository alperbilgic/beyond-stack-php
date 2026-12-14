<?php

declare(strict_types=1);

namespace Tests\Feature\Path;

use App\Models\LearningStep;
use Database\Seeders\SkillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The add-only instructions column and the model's normalized reads of it.
 */
class LearningStepInstructionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_20_000300_add_instructions_to_learning_steps_table';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SkillCatalogSeeder::class);
    }

    public function test_migration_adds_nullable_instructions_to_existing_rows(): void
    {
        $this->rollBackInstructions();
        $this->assertFalse(Schema::hasColumn('learning_steps', 'instructions'));

        $v1 = LearningStep::factory()->create(['title' => 'A V1 step']);

        $this->migrateInstructions();

        $this->assertTrue(Schema::hasColumn('learning_steps', 'instructions'));
        $this->assertNull(DB::table('learning_steps')->where('id', $v1->id)->value('instructions'));
        $step = LearningStep::query()->findOrFail($v1->id);
        $this->assertSame('A V1 step', $step->title);
        $this->assertSame([], $step->instructionList());
    }

    public function test_down_drops_only_instructions(): void
    {
        $before = Schema::getColumnListing('learning_steps');

        $this->rollBackInstructions();

        $this->assertSame(['instructions'], array_values(array_diff($before, Schema::getColumnListing('learning_steps'))));
        $this->assertSame([], array_values(array_diff(Schema::getColumnListing('learning_steps'), $before)));

        $this->migrateInstructions();
        $this->assertSame($before, Schema::getColumnListing('learning_steps'));
    }

    public function test_instructions_are_stored_as_a_json_list(): void
    {
        $list = ['Define a GET /tasks route.', 'Return two example tasks as JSON.', 'Request GET /tasks locally.'];

        $step = LearningStep::factory()->create(['instructions' => $list]);

        $this->assertSame($list, LearningStep::query()->findOrFail($step->id)->instructions);
        $this->assertSame($list, LearningStep::query()->findOrFail($step->id)->instructionList());
    }

    public function test_instruction_list_normalizes(): void
    {
        $this->assertSame([], (new LearningStep(['instructions' => null]))->instructionList());
        $this->assertSame([], (new LearningStep(['instructions' => []]))->instructionList());
        $this->assertSame([], (new LearningStep)->instructionList());
        $this->assertSame(
            ['Do x', 'Do y'],
            (new LearningStep(['instructions' => ['  Do x ', '', 3, 'Do y']]))->instructionList(),
        );
        $this->assertSame(
            ['Do x', 'Do y'],
            (new LearningStep(['instructions' => ["\u{00A0}Do x\u{2003}", "\u{00A0}", "\u{3000}\u{FEFF}", 'Do y']]))->instructionList(),
        );
        $this->assertSame(
            ['Do x', 'Do y'],
            (new LearningStep(['instructions' => ["\0Do x\0", "\0", "\0 \0", 'Do y']]))->instructionList(),
        );
    }

    public function test_digest_changes_with_order_and_text(): void
    {
        $digest = fn (?array $list): string => (new LearningStep(['instructions' => $list]))->instructionsDigest();

        $first = $digest(['Do x', 'Do y', 'Do z']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $first);
        $this->assertSame($first, $digest(['Do x', 'Do y', 'Do z']));
        $this->assertSame($first, $digest([' Do x', 'Do y ', '', 'Do z']));
        $this->assertNotSame($first, $digest(['Do y', 'Do x', 'Do z']));
        $this->assertNotSame($first, $digest(['Do x', 'Do y', 'Do z!']));

        $empty = substr(hash('sha256', '[]'), 0, 12);
        $this->assertSame($empty, $digest([]));
        $this->assertSame($empty, $digest(null));
    }

    public function test_rollback_reaches_the_migration_below_a_newer_batch(): void
    {
        $batch = (int) DB::table('migrations')->where('migration', self::MIGRATION)->value('batch');
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_a_later_unrelated_migration', 'batch' => $batch + 1]);
        $this->assertSame($batch + 1, (int) DB::table('migrations')->max('batch'));

        $this->rollBackInstructions();

        $this->assertFalse(Schema::hasColumn('learning_steps', 'instructions'));
        $this->assertTrue(DB::table('migrations')->where('migration', '2099_01_01_000000_a_later_unrelated_migration')->exists());
    }

    /**
     * Rolls back this migration alone: its own recorded batch and its own
     * file, whatever migrations or batches come after it. Every other
     * migration row survives.
     */
    private function rollBackInstructions(): void
    {
        $batch = DB::table('migrations')->where('migration', self::MIGRATION)->value('batch');
        $this->assertNotNull($batch, 'The instructions migration is applied.');
        $others = DB::table('migrations')->where('migration', '!=', self::MIGRATION)->orderBy('id')->get()->all();

        $this->artisan('migrate:rollback', ['--batch' => (int) $batch, '--path' => self::path(), '--realpath' => true])->assertSuccessful();

        $this->assertFalse(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertEquals($others, DB::table('migrations')->orderBy('id')->get()->all(), 'Every other migration row survives.');
    }

    private function migrateInstructions(): void
    {
        $this->artisan('migrate', ['--path' => self::path(), '--realpath' => true])->assertSuccessful();
    }

    private static function path(): string
    {
        return database_path('migrations/'.self::MIGRATION.'.php');
    }
}
