<?php

namespace Tests\Feature;

use App\Models\Computer;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** On its own, because MariaDB can't undo a change of a table at the end of a test. */
final class ActivityMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_history_from_before_the_activity_screen_gets_its_place(): void
    {
        $this->travelTo('2026-03-01T12:00:00Z');
        $computer = Computer::factory()->create();
        $migration = require database_path('migrations/2026_12_27_020000_prepare_runs_for_activity.php');
        $migration->down();
        foreach (['normal' => '2026-03-01 08:00:00', 'future' => '2036-01-01 00:00:00'] as $id => $startedAt) {
            $computer->runs()->create([
                'run_id' => $id, 'group_id' => $id, 'kind' => 'backup', 'set_id' => $computer->id, 'destination_id' => $computer->id,
                'status' => 'success', 'trigger' => 'scheduled', 'started_at' => $startedAt,
            ]);
        }

        $migration->up();

        $this->assertSame(['2026-03-01 08:00:00', '2026-03-01 12:00:00'], DB::table('runs')->orderBy('id')->pluck('listed_at')->all());
        $this->actingAs($computer->user)->getJson('/api/v1/activity')->assertOk()->assertJsonPath('data.*.startedAt', ['2036-01-01T00:00:00Z', '2026-03-01T08:00:00Z']);
    }
}
