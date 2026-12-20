<?php

namespace Tests\Feature;

use App\Models\Stat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PruneStatsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.timezone' => 'America/Toronto',
        ]);

        Schema::create('stats', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type');
            $table->string('data');
            $table->unsignedInteger('region_id')->nullable();
            $table->timestamps();
        });
    }

    public function test_prunes_stats_older_than_or_equal_to_one_month_and_keeps_recent_rows(): void
    {
        $this->travelTo('2026-12-20 12:00:00');

        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => '{"count":10,"agency":"stm","time":1760000000}',
                'created_at' => '2026-11-19 23:59:59',
                'updated_at' => '2026-11-19 23:59:59',
            ],
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => '{"count":20,"agency":"stm","time":1763658000}',
                'created_at' => '2026-11-20 12:00:00',
                'updated_at' => '2026-11-20 12:00:00',
            ],
            [
                'id' => 3,
                'type' => 'vehicleTotal',
                'data' => '{"count":30,"agency":"stm","time":1763658001}',
                'created_at' => '2026-11-20 12:00:01',
                'updated_at' => '2026-11-20 12:00:01',
            ],
            [
                'id' => 4,
                'type' => 'vehicleTotal',
                'data' => '{"count":40,"agency":"stm","time":1766240000}',
                'created_at' => '2026-12-20 11:00:00',
                'updated_at' => '2026-12-20 11:00:00',
            ],
            [
                'id' => 5,
                'type' => 'vehicleTotal',
                'data' => '{"count":50,"agency":"stm","time":1766240000}',
                'created_at' => null,
                'updated_at' => null,
            ],
        ]);

        $this->artisan('model:prune', ['--model' => [Stat::class]])
            ->assertSuccessful();

        $this->assertSame([3, 4, 5], DB::table('stats')->orderBy('id')->pluck('id')->all());
    }

    public function test_pretend_reports_prunable_count_without_deleting_stats(): void
    {
        $this->travelTo('2026-12-20 12:00:00');

        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => '{"count":10,"agency":"stm","time":1760000000}',
                'created_at' => '2026-10-01 00:00:00',
                'updated_at' => '2026-10-01 00:00:00',
            ],
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => '{"count":20,"agency":"stm","time":1766240000}',
                'created_at' => '2026-12-19 12:00:00',
                'updated_at' => '2026-12-19 12:00:00',
            ],
        ]);

        $this->artisan('model:prune', [
            '--model' => [Stat::class],
            '--pretend' => true,
        ])
            ->expectsOutputToContain('1 [App\Models\Stat] records will be pruned.')
            ->assertSuccessful();

        $this->assertSame([1, 2], DB::table('stats')->orderBy('id')->pluck('id')->all());
    }

    public function test_prunes_in_bounded_id_chunks_across_gaps_and_dispatches_pruned_events(): void
    {
        $this->travelTo('2026-12-20 12:00:00');

        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => '{"count":1,"agency":"stm","time":1760000000}',
                'created_at' => '2026-09-01 00:00:00',
                'updated_at' => '2026-09-01 00:00:00',
            ],
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => '{"count":2,"agency":"stm","time":1760000060}',
                'created_at' => '2026-09-01 00:01:00',
                'updated_at' => '2026-09-01 00:01:00',
            ],
            [
                'id' => 100,
                'type' => 'vehicleTotal',
                'data' => '{"count":3,"agency":"stm","time":1761000000}',
                'created_at' => '2026-10-15 00:00:00',
                'updated_at' => '2026-10-15 00:00:00',
            ],
            [
                'id' => 101,
                'type' => 'vehicleTotal',
                'data' => '{"count":4,"agency":"stm","time":1766000000}',
                'created_at' => '2026-12-18 00:00:00',
                'updated_at' => '2026-12-18 00:00:00',
            ],
            [
                'id' => 200,
                'type' => 'vehicleTotal',
                'data' => '{"count":5,"agency":"stm","time":1766200000}',
                'created_at' => '2026-12-19 00:00:00',
                'updated_at' => '2026-12-19 00:00:00',
            ],
        ]);

        Event::fake([ModelsPruned::class]);

        $deleted = (new Stat)->pruneAll(2);

        $this->assertSame(3, $deleted);
        $this->assertSame([101, 200], DB::table('stats')->orderBy('id')->pluck('id')->all());

        Event::assertDispatched(ModelsPruned::class, 2);
        Event::assertDispatched(ModelsPruned::class, fn (ModelsPruned $event): bool => $event->model === Stat::class && $event->count === 3);
    }

    public function test_stat_pruning_is_scheduled_daily_without_overlapping_in_background(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $pruneEvent = collect($schedule->events())->first(
            fn ($event): bool => is_string($event->command)
                && str_contains($event->command, 'model:prune')
                && str_contains($event->command, 'Stat')
        );

        $this->assertNotNull($pruneEvent);
        $this->assertSame('50 2 * * *', $pruneEvent->expression);
        $this->assertTrue($pruneEvent->withoutOverlapping);
        $this->assertTrue($pruneEvent->runInBackground);
    }
}
