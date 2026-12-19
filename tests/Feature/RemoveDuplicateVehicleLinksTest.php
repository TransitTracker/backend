<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\ResponseCache\Facades\ResponseCache;
use Tests\TestCase;

class RemoveDuplicateVehicleLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        ResponseCache::spy();

        Schema::create('link_vehicle', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('link_id');
            $table->unsignedInteger('vehicle_id');
        });
    }

    public function test_it_reports_when_no_duplicates_exist(): void
    {
        DB::table('link_vehicle')->insert([
            ['id' => 1, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 2, 'link_id' => 20, 'vehicle_id' => 100],
        ]);

        $this->artisan('vehicles:remove-duplicate-links')
            ->expectsOutput('Scanning for duplicate links related to vehicles...')
            ->expectsOutput('No duplicate links related to vehicles found.')
            ->assertSuccessful();

        $this->assertSame(2, DB::table('link_vehicle')->count());
    }

    public function test_it_removes_duplicate_link_vehicle_associations(): void
    {
        ResponseCache::spy();

        DB::table('link_vehicle')->insert([
            ['id' => 1, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 2, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 3, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 4, 'link_id' => 20, 'vehicle_id' => 100],
            ['id' => 5, 'link_id' => 10, 'vehicle_id' => 200],
            ['id' => 6, 'link_id' => 10, 'vehicle_id' => 200],
        ]);

        $this->artisan('vehicles:remove-duplicate-links')
            ->expectsOutput('Scanning for duplicate links related to vehicles...')
            ->expectsOutput('Successfully removed 3 duplicate link-vehicle association(s) across 2 vehicle-link pair(s).')
            ->assertSuccessful();

        $this->assertSame(3, DB::table('link_vehicle')->count());
        $this->assertSame([1, 4, 5], DB::table('link_vehicle')->pluck('id')->all());

        ResponseCache::shouldHaveReceived('clear')->with(['links'])->once();
    }

    public function test_it_supports_dry_run_option_without_deleting(): void
    {
        DB::table('link_vehicle')->insert([
            ['id' => 1, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 2, 'link_id' => 10, 'vehicle_id' => 100],
        ]);

        $this->artisan('vehicles:remove-duplicate-links', ['--dry-run' => true])
            ->expectsOutput('Scanning for duplicate links related to vehicles...')
            ->expectsOutput('Dry run: no records were deleted.')
            ->assertSuccessful();

        $this->assertSame(2, DB::table('link_vehicle')->count());
    }

    public function test_it_can_be_invoked_via_alias(): void
    {
        DB::table('link_vehicle')->insert([
            ['id' => 1, 'link_id' => 10, 'vehicle_id' => 100],
            ['id' => 2, 'link_id' => 10, 'vehicle_id' => 100],
        ]);

        $this->artisan('links:remove-duplicate-vehicles')
            ->assertSuccessful();

        $this->assertSame(1, DB::table('link_vehicle')->count());
    }
}
