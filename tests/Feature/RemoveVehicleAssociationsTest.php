<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Carriage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RemoveVehicleAssociationsTest extends TestCase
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
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('color')->nullable();
            $table->string('text_color')->nullable();
            $table->text('headers')->nullable();
            $table->timestamps();
        });

        Schema::create('carriages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('carriage_id');
            $table->string('vehicle_id')->nullable();
            $table->string('label')->nullable();
            $table->unsignedTinyInteger('occupancy_status')->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->unsignedInteger('carriage_type_id')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'carriage_id']);
        });
    }

    public function test_it_reports_when_no_carriages_are_associated(): void
    {
        Carriage::create([
            'agency_id' => 1,
            'carriage_id' => 'C100',
            'vehicle_id' => null,
        ]);

        $this->artisan('carriages:remove-vehicle-associations')
            ->expectsOutput('No carriages associated with vehicles found.')
            ->assertSuccessful();
    }

    public function test_it_removes_all_vehicle_associations(): void
    {
        Carriage::create([
            'agency_id' => 1,
            'carriage_id' => 'C100',
            'vehicle_id' => 'ENG-1',
        ]);
        Carriage::create([
            'agency_id' => 2,
            'carriage_id' => 'C200',
            'vehicle_id' => 'ENG-2',
        ]);

        $this->artisan('carriages:remove-vehicle-associations')
            ->expectsConfirmation('Are you sure you want to remove vehicle associations for 2 carriage(s)?', 'yes')
            ->expectsOutput('Successfully removed vehicle associations from 2 carriage(s).')
            ->assertSuccessful();

        $this->assertSame(0, Carriage::whereNotNull('vehicle_id')->count());
        $this->assertSame(2, Carriage::count());
    }

    public function test_it_respects_dry_run_option(): void
    {
        Carriage::create([
            'agency_id' => 1,
            'carriage_id' => 'C100',
            'vehicle_id' => 'ENG-1',
        ]);

        $this->artisan('carriages:remove-vehicle-associations', ['--dry-run' => true])
            ->expectsOutput('Found 1 carriage(s) associated with vehicles.')
            ->expectsOutput('Dry run: no associations were removed.')
            ->assertSuccessful();

        $this->assertSame(1, Carriage::whereNotNull('vehicle_id')->count());
    }

    public function test_it_filters_by_agency_slug_or_id(): void
    {
        $agency1 = Agency::create(['name' => 'Agency One', 'slug' => 'agency-one']);
        $agency2 = Agency::create(['name' => 'Agency Two', 'slug' => 'agency-two']);

        Carriage::create([
            'agency_id' => $agency1->id,
            'carriage_id' => 'C100',
            'vehicle_id' => 'ENG-1',
        ]);
        Carriage::create([
            'agency_id' => $agency2->id,
            'carriage_id' => 'C200',
            'vehicle_id' => 'ENG-2',
        ]);

        $this->artisan('carriages:remove-vehicle-associations', [
            '--agency' => 'agency-one',
        ])
            ->expectsConfirmation('Are you sure you want to remove vehicle associations for 1 carriage(s)?', 'yes')
            ->expectsOutput('Successfully removed vehicle associations from 1 carriage(s).')
            ->assertSuccessful();

        $this->assertNull(Carriage::where('carriage_id', 'C100')->first()->vehicle_id);
        $this->assertSame('ENG-2', Carriage::where('carriage_id', 'C200')->first()->vehicle_id);
    }

    public function test_it_fails_with_invalid_agency(): void
    {
        $this->artisan('carriages:remove-vehicle-associations', ['--agency' => 'non-existent'])
            ->expectsOutput('Agency [non-existent] not found.')
            ->assertFailed();
    }
}
