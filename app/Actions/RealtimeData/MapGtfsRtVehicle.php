<?php

namespace App\Actions\RealtimeData;

use App\Models\Agency;
use Carbon\Carbon;
use MatanYadaev\EloquentSpatial\Objects\Point;

class MapGtfsRtVehicle
{
    private const EXCLUDED_LABEL_AGENCIES = [
        'go', 'up', 'la', 'vr', 'lr', 'lasso', 'sju', 'so', 'hsl', 'pi', 'rous', 'sv', 'tm', 'crc',
    ];

    private bool $isLabelExcluded;

    public function __construct(private Agency $agency, private int $jobTime)
    {
        $this->isLabelExcluded = in_array($this->agency->slug, self::EXCLUDED_LABEL_AGENCIES, true);
    }

    /**
     * Map a decoded GTFS-RT vehicle entity into Vehicle attributes, or null if invalid/outdated.
     *
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>|null
     */
    public function map(array $entity, ?string $fallbackRouteId = null): ?array
    {
        $vehicle = $entity['vehicle'] ?? null;

        // Skip invalid entities (missing trip, position, or vehicle ID)
        if (
            ! is_array($vehicle)
            || ! isset($vehicle['trip'], $vehicle['position'], $vehicle['vehicle']['id'])
            || ! filled($vehicle['vehicle']['id'])
        ) {
            return null;
        }

        $rawTimestamp = $vehicle['timestamp']['low'] ?? null;
        $timestamp = (is_numeric($rawTimestamp) && (int) $rawTimestamp > 0) ? (int) $rawTimestamp : $this->jobTime;

        // Clamp far-future timestamps (e.g. millisecond timestamps or skewed feed clocks) to job time
        if ($timestamp > ($this->jobTime + 120)) {
            $timestamp = $this->jobTime;
        }

        // Skip stale vehicle reports older than 3 minutes before allocating Carbon
        if (($this->jobTime - $timestamp) > 180) {
            return null;
        }

        $position = $this->processField([
            'lat' => $vehicle['position']['latitude'] ?? null,
            'lon' => $vehicle['position']['longitude'] ?? null,
        ], 'position');

        // Do not import vehicles with invalid or missing coordinates
        if ($position === null) {
            return null;
        }

        $lastSeenAt = Carbon::createFromTimestamp($timestamp, 'America/Toronto');

        // Convert GTFS-RT SI units (meters, m/s) to km and km/h
        $odometer = isset($vehicle['position']['odometer']) && is_numeric($vehicle['position']['odometer'])
            ? round((float) $vehicle['position']['odometer'] / 1000, 0)
            : null;
        $speed = isset($vehicle['position']['speed']) && is_numeric($vehicle['position']['speed'])
            ? round((float) $vehicle['position']['speed'] * 3.6, 0)
            : null;

        return [
            'is_active' => true,
            'gtfs_trip_id' => $this->processField($vehicle['trip']['trip_id'] ?? null),
            'gtfs_route_id' => $this->processField($vehicle['trip']['route_id'] ?? null) ?? $fallbackRouteId,
            'start_time' => $this->processField($vehicle['trip']['start_time'] ?? null),
            'schedule_relationship' => $this->processField($vehicle['trip']['schedule_relationship'] ?? null),
            'label' => $this->processField($vehicle['vehicle']['label'] ?? null, 'label'),
            'license_plate' => $this->processField($vehicle['vehicle']['license_plate'] ?? null),
            'position' => $position,
            'bearing' => $this->processField($vehicle['position']['bearing'] ?? null, 'bearing'),
            'odometer' => $this->processField($odometer, 'odometer'),
            'speed' => $this->processField($speed, 'speed'),
            'current_stop_sequence' => $this->processField($vehicle['current_stop_sequence'] ?? null),
            'current_status' => $this->processField($vehicle['current_status'] ?? null),
            'timestamp' => $timestamp,
            'congestion_level' => $this->processField($vehicle['congestion_level'] ?? null),
            'occupancy_status' => $this->processField($vehicle['occupancy_status'] ?? null),
            'gtfs_stop_id' => $this->processField($vehicle['stop_id'] ?? null),
            'last_seen_at' => $lastSeenAt,
        ];
    }

    /**
     * Normalize and validate a single GTFS-RT field using an optional transformer.
     */
    private function processField(mixed $value, ?string $transformer = null): mixed
    {
        if (! filled($value)) {
            return null;
        }

        if ($transformer === 'label' && $this->isLabelExcluded) {
            return null;
        }

        if ($transformer === 'position') {
            $lat = $value['lat'] ?? null;
            $lon = $value['lon'] ?? null;

            if (
                is_numeric($lat)
                && is_numeric($lon)
                && $lat >= -90 && $lat <= 90
                && $lon >= -180 && $lon <= 180
                && ! ((float) $lat === 0.0 && (float) $lon === 0.0)
            ) {
                return new Point(round((float) $lat, 5), round((float) $lon, 5));
            }

            return null;
        }

        if ($transformer === 'speed') {
            return (is_numeric($value) && $value >= 0 && $value <= 150) ? round((float) $value, 0) : null;
        }

        if ($transformer === 'odometer') {
            return (is_numeric($value) && $value >= 0 && $value <= 10_000_000) ? round((float) $value, 0) : null;
        }

        if ($transformer === 'bearing') {
            return (is_numeric($value) && $value >= 0 && $value <= 360) ? round((float) $value, 0) : null;
        }

        return $value;
    }
}
