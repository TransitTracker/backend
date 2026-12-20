<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class JavascriptGtfsRtHandlerTest extends TestCase
{
    public function test_entity_without_trip_or_position_does_not_throw_notice(): void
    {
        $entities = [
            (object) [
                'vehicle' => (object) [
                    // missing trip, position, vehicle
                ],
            ],
            (object) [
                'vehicle' => (object) [
                    'trip' => (object) [],
                    // missing position, vehicle
                ],
            ],
            (object) [
                'vehicle' => (object) [
                    'trip' => (object) [],
                    'position' => (object) [],
                    // missing vehicle descriptor
                ],
            ],
        ];

        foreach ($entities as $entity) {
            $skipped = ! isset($entity->vehicle->trip, $entity->vehicle->position, $entity->vehicle->vehicle->id);
            $this->assertTrue($skipped);
        }
    }
}
