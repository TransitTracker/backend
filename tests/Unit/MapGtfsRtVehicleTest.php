<?php

namespace Tests\Unit;

use App\Actions\RealtimeData\MapGtfsRtVehicle;
use App\Models\Agency;
use Carbon\Carbon;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class MapGtfsRtVehicleTest extends TestCase
{
    private function makeAgency(string $slug = 'stm'): Agency
    {
        return new Agency([
            'id' => 1,
            'slug' => $slug,
        ]);
    }

    public function test_it_maps_all_gtfs_rt_fields_and_converts_units(): void
    {
        $now = now()->getTimestamp();
        $entity = [
            'vehicle' => [
                'trip' => [
                    'trip_id' => 'TRIP-1',
                    'route_id' => 'ROUTE-1',
                    'start_time' => '08:00:00',
                    'schedule_relationship' => 0,
                ],
                'vehicle' => [
                    'id' => 'VEH-1',
                    'label' => '1234',
                    'license_plate' => 'ABC-123',
                ],
                'position' => [
                    'latitude' => 45.5016889,
                    'longitude' => -73.567256,
                    'bearing' => 180.4,
                    'odometer' => 125400,
                    'speed' => 10,
                ],
                'current_stop_sequence' => 5,
                'current_status' => 2,
                'congestion_level' => 1,
                'occupancy_status' => 3,
                'stop_id' => 'STOP-9',
                'timestamp' => ['low' => $now],
            ],
        ];

        $mapped = (new MapGtfsRtVehicle($this->makeAgency('stm'), $now))->map($entity);

        $this->assertIsArray($mapped);
        $this->assertTrue($mapped['is_active']);
        $this->assertSame('TRIP-1', $mapped['gtfs_trip_id']);
        $this->assertSame('ROUTE-1', $mapped['gtfs_route_id']);
        $this->assertSame('1234', $mapped['label']);
        $this->assertSame('ABC-123', $mapped['license_plate']);
        $this->assertInstanceOf(Point::class, $mapped['position']);
        $this->assertSame(180.0, $mapped['bearing']);
        $this->assertSame(125.0, $mapped['odometer']);
        $this->assertSame(36.0, $mapped['speed']);
        $this->assertSame(1, $mapped['congestion_level']);
        $this->assertSame(3, $mapped['occupancy_status']);
        $this->assertSame('STOP-9', $mapped['gtfs_stop_id']);
        $this->assertSame($now, $mapped['timestamp']);
        $this->assertInstanceOf(Carbon::class, $mapped['last_seen_at']);
    }

    public function test_it_excludes_label_for_configured_agencies_and_uses_fallback_route(): void
    {
        $now = now()->getTimestamp();
        $entity = [
            'vehicle' => [
                'trip' => [
                    'trip_id' => 'TRIP-1',
                    'route_id' => '',
                ],
                'vehicle' => [
                    'id' => 'VEH-1',
                    'label' => 'Hidden',
                ],
                'position' => [
                    'latitude' => 43.65,
                    'longitude' => -79.38,
                ],
            ],
        ];

        $mapped = (new MapGtfsRtVehicle($this->makeAgency('go'), $now))->map($entity, 'FALLBACK-ROUTE');

        $this->assertIsArray($mapped);
        $this->assertNull($mapped['label']);
        $this->assertSame('FALLBACK-ROUTE', $mapped['gtfs_route_id']);
    }

    public function test_it_nullifies_out_of_range_telemetry_and_falls_back_invalid_timestamps(): void
    {
        $now = now()->getTimestamp();
        $entity = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => [
                    'latitude' => 45.5,
                    'longitude' => -73.5,
                    'bearing' => 400,
                    'odometer' => -5000,
                    'speed' => 100,
                ],
                'timestamp' => ['low' => 0],
            ],
        ];

        $mapped = (new MapGtfsRtVehicle($this->makeAgency(), $now))->map($entity);

        $this->assertIsArray($mapped);
        $this->assertNull($mapped['bearing']);
        $this->assertNull($mapped['odometer']);
        $this->assertNull($mapped['speed']);
        $this->assertSame($now, $mapped['timestamp']);
        $this->assertSame($now, $mapped['last_seen_at']->getTimestamp());
    }

    public function test_it_returns_null_for_outdated_invalid_or_bad_position_entities(): void
    {
        $now = now()->getTimestamp();
        $outdated = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => ['latitude' => 45.5, 'longitude' => -73.5],
                'timestamp' => ['low' => $now - 300],
            ],
        ];
        $invalidPosition = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => ['latitude' => 95.0, 'longitude' => -73.5],
                'timestamp' => ['low' => $now],
            ],
        ];
        $missingPosition = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => [],
                'timestamp' => ['low' => $now],
            ],
        ];

        $mapper = new MapGtfsRtVehicle($this->makeAgency(), $now);

        $this->assertNull($mapper->map($outdated));
        $this->assertNull($mapper->map($invalidPosition));
        $this->assertNull($mapper->map($missingPosition));
        $this->assertNull($mapper->map(['vehicle' => []]));
    }

    public function test_it_clamps_far_future_and_millisecond_timestamps_to_job_time(): void
    {
        $now = now()->getTimestamp();
        $mapper = new MapGtfsRtVehicle($this->makeAgency(), $now);

        $millisecondEntity = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => ['latitude' => 45.5, 'longitude' => -73.5],
                'timestamp' => ['low' => $now * 1000],
            ],
        ];

        $mapped = $mapper->map($millisecondEntity);

        $this->assertIsArray($mapped);
        $this->assertSame($now, $mapped['timestamp']);
        $this->assertSame($now, $mapped['last_seen_at']->getTimestamp());
    }

    public function test_it_preserves_zero_route_id_and_rejects_null_island_coordinates(): void
    {
        $now = now()->getTimestamp();
        $mapper = new MapGtfsRtVehicle($this->makeAgency(), $now);

        $zeroRouteEntity = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1', 'route_id' => '0'],
                'vehicle' => ['id' => 'VEH-1'],
                'position' => ['latitude' => 45.5, 'longitude' => -73.5],
                'timestamp' => ['low' => $now],
            ],
        ];

        $mapped = $mapper->map($zeroRouteEntity, 'FALLBACK-ROUTE');

        $this->assertIsArray($mapped);
        $this->assertSame('0', $mapped['gtfs_route_id']);

        $nullIslandEntity = [
            'vehicle' => [
                'trip' => ['trip_id' => 'TRIP-1', 'route_id' => '10'],
                'vehicle' => ['id' => 'VEH-2'],
                'position' => ['latitude' => 0.0, 'longitude' => 0.0],
                'timestamp' => ['low' => $now],
            ],
        ];

        $this->assertNull($mapper->map($nullIslandEntity));
    }
}
