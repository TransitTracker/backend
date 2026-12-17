<?php

namespace Tests\Feature;

use App\Enums\VehicleType;
use App\Filament\Resources\Agencies\Pages\ListAgencies;
use App\Http\Resources\V2\AgencyResource;
use App\Jobs\SyncIconToMapbox;
use App\Models\Agency;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\TestCase;

class AgencyVehicleTypesTest extends TestCase
{
    public function test_agency_casts_default_vehicle_type_as_enum(): void
    {
        $agency = new Agency;
        $agency->default_vehicle_type = VehicleType::Train;

        $this->assertInstanceOf(VehicleType::class, $agency->default_vehicle_type);
        $this->assertTrue($agency->default_vehicle_type->is(VehicleType::Train()));
    }

    public function test_agency_casts_vehicle_types_to_array(): void
    {
        $agency = new Agency;
        $agency->vehicle_types = [VehicleType::Bus, VehicleType::Tram];

        $this->assertSame([VehicleType::Bus, VehicleType::Tram], $agency->vehicle_types);

        $enums = $agency->vehicle_types_enum;
        $this->assertCount(2, $enums);
        $this->assertTrue($enums[0]->is(VehicleType::Bus()));
        $this->assertTrue($enums[1]->is(VehicleType::Tram()));
    }

    public function test_agency_vehicle_types_enum_falls_back_to_default_vehicle_type(): void
    {
        $agency = new Agency;
        $agency->default_vehicle_type = VehicleType::Tram;
        $agency->vehicle_types = [];

        $enums = $agency->vehicle_types_enum;
        $this->assertCount(1, $enums);
        $this->assertTrue($enums[0]->is(VehicleType::Tram()));
    }

    public function test_agency_resource_preserves_default_vehicle_type_string_and_includes_vehicle_types(): void
    {
        $agency = new Agency([
            'id' => 1,
            'name' => 'Test Transit',
            'short_name' => 'TT',
            'slug' => 'test-transit',
            'cities' => ['Montreal'],
            'color' => '#112233',
            'text_color' => '#FFFFFF',
            'default_vehicle_type' => VehicleType::Train,
            'vehicle_types' => [VehicleType::Train, VehicleType::Bus],
            'license' => [],
            'is_archived' => false,
        ]);
        $agency->setRelation('regions', collect());

        $resource = (new AgencyResource($agency))->toArray(request());

        $this->assertSame('train', $resource['defaultVehicleType']);
        $this->assertSame([VehicleType::Train, VehicleType::Bus], $resource['vehicleTypes']);
    }

    public function test_sync_icon_to_mapbox_targets_all_agency_vehicle_types(): void
    {
        $agency = new Agency([
            'slug' => 'stm',
            'color' => '#00aeef',
            'text_color' => '#ffffff',
            'default_vehicle_type' => VehicleType::Bus,
            'vehicle_types' => [VehicleType::Bus, VehicleType::Tram],
        ]);

        $job = new SyncIconToMapbox(collect([$agency]));

        $method = new ReflectionMethod($job, 'iconTargets');
        $targets = $method->invoke($job);

        $this->assertCount(2, $targets);
        $this->assertSame($agency, $targets[0][0]);
        $this->assertTrue($targets[0][1]->is(VehicleType::Bus()));
        $this->assertSame($agency, $targets[1][0]);
        $this->assertTrue($targets[1][1]->is(VehicleType::Tram()));
    }

    public function test_sync_icon_to_mapbox_targets_forced_vehicle_type_when_specified(): void
    {
        $agency = new Agency([
            'slug' => 'stm',
            'color' => '#00aeef',
            'text_color' => '#ffffff',
            'default_vehicle_type' => VehicleType::Bus,
            'vehicle_types' => [VehicleType::Bus, VehicleType::Tram],
        ]);

        $job = new SyncIconToMapbox(collect([$agency]), VehicleType::Train());

        $method = new ReflectionMethod($job, 'iconTargets');
        $targets = $method->invoke($job);

        $this->assertCount(1, $targets);
        $this->assertSame($agency, $targets[0][0]);
        $this->assertTrue($targets[0][1]->is(VehicleType::Train()));
    }

    public function test_dispatch_in_batches_sends_single_job_within_limit(): void
    {
        Queue::fake();

        $agencies = collect(range(1, 5))->map(fn (int $i) => new Agency([
            'slug' => "agency-{$i}",
            'default_vehicle_type' => VehicleType::Bus,
            'vehicle_types' => [VehicleType::Bus, VehicleType::Tram],
        ]));

        $jobsCount = SyncIconToMapbox::dispatchInBatches($agencies);

        $this->assertSame(1, $jobsCount);
        Queue::assertPushed(SyncIconToMapbox::class, 1);
        Queue::assertPushed(SyncIconToMapbox::class, function (SyncIconToMapbox $job): bool {
            return $job->agencies->count() === 5 && $job->delay === null;
        });
    }

    public function test_dispatch_in_batches_splits_and_delays_jobs_when_exceeding_max_icons(): void
    {
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-07 12:00:00'));

        // 10 agencies * 3 vehicle types = 30 icons -> 2 jobs (24 icons + 6 icons)
        $agencies = collect(range(1, 10))->map(fn (int $i) => new Agency([
            'slug' => "agency-{$i}",
            'default_vehicle_type' => VehicleType::Bus,
            'vehicle_types' => [VehicleType::Bus, VehicleType::Train, VehicleType::Tram],
        ]));

        $jobsCount = SyncIconToMapbox::dispatchInBatches($agencies, 15);

        $this->assertSame(2, $jobsCount);
        Queue::assertPushed(SyncIconToMapbox::class, 2);

        $pushed = Queue::pushed(SyncIconToMapbox::class);
        $this->assertCount(8, $pushed[0]->agencies);
        $this->assertNull($pushed[0]->delay);

        $this->assertCount(2, $pushed[1]->agencies);
        $this->assertNotNull($pushed[1]->delay);
        $this->assertTrue(Carbon::parse('2026-12-07 12:00:15')->equalTo($pushed[1]->delay));
    }

    public function test_dispatch_in_batches_handles_empty_collection(): void
    {
        Queue::fake();

        $jobsCount = SyncIconToMapbox::dispatchInBatches(collect());

        $this->assertSame(0, $jobsCount);
        Queue::assertNothingPushed();
    }

    public function test_list_agencies_header_has_tools_group_with_sync_action(): void
    {
        $page = new ListAgencies;
        $method = new ReflectionMethod($page, 'getHeaderActions');
        $actions = $method->invoke($page);

        $toolsGroup = collect($actions)->first(fn ($action) => $action instanceof ActionGroup);

        $this->assertInstanceOf(ActionGroup::class, $toolsGroup);
        $this->assertSame('Tools', $toolsGroup->getLabel());
        $this->assertSame('gmdi-build', $toolsGroup->getIcon());
        $this->assertTrue($toolsGroup->isVisible());

        $syncAction = collect($toolsGroup->getActions())->first(fn ($action) => $action->getName() === 'syncIconsToMapbox');
        $this->assertNotNull($syncAction);
        $this->assertSame('Sync icons to Mapbox', $syncAction->getLabel());
        $this->assertSame('gmdi-sync', $syncAction->getIcon());
        $this->assertTrue($syncAction->isVisible());
    }
}
