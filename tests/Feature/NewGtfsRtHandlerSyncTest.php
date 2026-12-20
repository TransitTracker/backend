<?php

namespace Tests\Feature;

use App\Jobs\RealtimeData\NewGtfsRtHandler;
use App\Models\Agency;
use App\Models\Carriage;
use App\Models\Vehicle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class NewGtfsRtHandlerSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('agencies', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Test');
            $table->string('slug')->unique();
            $table->unsignedBigInteger('timestamp')->nullable();
            $table->text('headers')->nullable();
            $table->timestamps();
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('vehicle_id');
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'vehicle_id']);
        });

        Schema::create('carriages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('carriage_id');
            $table->string('vehicle_id')->nullable();
            $table->string('label')->nullable();
            $table->unsignedTinyInteger('occupancy_status')->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'carriage_id']);
        });

        Schema::create('stats', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->json('data');
            $table->timestamps();
        });
    }

    public function test_it_deactivates_all_active_vehicles_when_feed_has_no_valid_entities(): void
    {
        Storage::fake();
        Storage::put('realtime/test-agency', 'valid-empty-feed');
        Config::set('transittracker.print_gtfs_rt_bin', '/usr/local/bin/print-gtfs-rt');

        $agency = Agency::create([
            'name' => 'Test Agency',
            'slug' => 'test-agency',
            'timestamp' => 1700000000,
        ]);

        $otherAgency = Agency::create([
            'name' => 'Other Agency',
            'slug' => 'other-agency',
            'timestamp' => 1700000000,
        ]);

        $activeVehicle = Vehicle::withoutEvents(fn () => Vehicle::create([
            'agency_id' => $agency->id,
            'vehicle_id' => '007',
            'is_active' => true,
        ]));

        $otherVehicle = Vehicle::withoutEvents(fn () => Vehicle::create([
            'agency_id' => $otherAgency->id,
            'vehicle_id' => '007',
            'is_active' => true,
        ]));

        Process::fake([
            '*' => Process::result(
                output: json_encode([
                    'header' => ['timestamp' => ['low' => 1700000100]],
                    'entity' => [],
                ], JSON_THROW_ON_ERROR),
                exitCode: 0,
            ),
        ]);

        // Avoid broadcasting VehiclesUpdated on Agency::save() in isolated test
        Agency::withoutEvents(function () use ($agency): void {
            app()->call([new NewGtfsRtHandler($agency, 1700000100), 'handle']);
        });

        $this->assertFalse($activeVehicle->fresh()->is_active);
        $this->assertTrue($otherVehicle->fresh()->is_active);
    }

    public function test_sync_carriages_handles_numeric_vehicle_ids_and_continues_on_upsert_error(): void
    {
        $agency = Agency::create([
            'name' => 'Test Agency',
            'slug' => 'test-agency',
            'timestamp' => 1700000000,
        ]);

        $kept = Carriage::create([
            'agency_id' => $agency->id,
            'carriage_id' => 'C1',
            'vehicle_id' => '007',
            'sequence' => 1,
        ]);

        $detached = Carriage::create([
            'agency_id' => $agency->id,
            'carriage_id' => 'C2',
            'vehicle_id' => '007',
            'sequence' => 2,
        ]);

        $handler = new NewGtfsRtHandler($agency, 1700000100);
        $method = new ReflectionMethod(NewGtfsRtHandler::class, 'syncCarriages');

        // Pass an invalid carriage row (null carriage_id) in upsert to verify it is caught without aborting detach
        $method->invoke($handler, [
            [
                'agency_id' => $agency->id,
                'carriage_id' => null,
                'vehicle_id' => '007',
                'label' => 'Broken',
                'occupancy_status' => null,
                'sequence' => 3,
            ],
        ], [
            '007' => ['C1'],
        ]);

        $this->assertSame('007', $kept->fresh()->vehicle_id);
        $this->assertNull($detached->fresh()->vehicle_id);
        $this->assertNull($detached->fresh()->sequence);
    }
}
