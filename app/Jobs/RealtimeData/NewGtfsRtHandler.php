<?php

namespace App\Jobs\RealtimeData;

use App\Actions\HandleExpiredGtfs;
use App\Actions\RealtimeData\MapGtfsRtVehicle;
use App\Events\VehicleUpdated;
use App\Models\Agency;
use App\Models\Carriage;
use App\Models\Gtfs\Trip;
use App\Models\Stat;
use App\Models\Vehicle;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;

class NewGtfsRtHandler implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const UPSERT_CHUNK_SIZE = 250;

    private const VEHICLE_UPSERT_COLUMNS = [
        'is_active',
        'gtfs_trip_id',
        'gtfs_route_id',
        'start_time',
        'schedule_relationship',
        'label',
        'license_plate',
        'position',
        'bearing',
        'odometer',
        'speed',
        'current_stop_sequence',
        'current_status',
        'timestamp',
        'congestion_level',
        'occupancy_status',
        'gtfs_stop_id',
        'last_seen_at',
    ];

    public int $uniqueFor = 30;

    public function __construct(private Agency $agency, private int $time) {}

    public function uniqueId(): string
    {
        return "realtime-process:{$this->agency->slug}";
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("realtime-process:{$this->agency->slug}"))
                ->dontRelease()
                ->expireAfter(30),
        ];
    }

    public function handle(): void
    {
        // Decode protobuf feed into entities and header
        $feed = $this->decodeFeed();

        if ($feed === null) {
            return;
        }

        $entities = $feed['entities'];
        $vehicleEntityCount = count(array_filter(
            $entities,
            fn (mixed $entity): bool => is_array($entity) && is_array($entity['vehicle'] ?? null)
        ));

        // Preload route IDs only for vehicles missing route_id in the feed
        $tripRoutes = $this->loadTripRoutes($entities);

        $result = $this->syncVehicles($entities, $tripRoutes);

        $this->syncCarriages($result['carriagesToUpsert'], $result['vehicleCarriageMap']);
        $this->deactivateUnseenVehicles($result['seenVehicleIds']);

        // Prefer feed header timestamp, then latest vehicle timestamp, then job dispatch time
        $this->agency->timestamp = $feed['timestamp'] ?? $result['maxVehicleTimestamp'] ?? $this->time;
        $this->agency->save();

        Stat::create([
            'type' => 'vehicleTotal',
            'data' => [
                'count' => $vehicleEntityCount,
                'agency' => $this->agency->slug,
                'time' => $this->time,
            ],
        ]);

        // Notify if more than half of the processed vehicles lack a trip_id (possible expired static GTFS)
        $processedVehicles = $result['processedVehicles'];

        if ($processedVehicles > 0 && ($result['vehiclesWithoutTrip'] / $processedVehicles) > 0.5) {
            (new HandleExpiredGtfs($this->agency))->execute();
        }
    }

    /**
     * Run the external GTFS-RT decoder (-s -a) and return the parsed entities and header timestamp.
     *
     * @return array{entities: array<int, array<string, mixed>>, timestamp: ?int}|null
     */
    private function decodeFeed(): ?array
    {
        $storagePath = "realtime/{$this->agency->slug}";
        $printGtfsRt = config('transittracker.print_gtfs_rt_bin');

        $feedContents = Storage::get($storagePath);

        if ($feedContents === null) {
            Log::warning("Missing GTFS-RT feed file for {$this->agency->slug}");

            return null;
        }

        if (blank($feedContents) || blank($printGtfsRt)) {
            Log::warning("Empty GTFS-RT feed or missing decoder binary for {$this->agency->slug}");

            return null;
        }

        try {
            // Keep well below the 30 seconds WithoutOverlapping lock so two runs never overlap
            $result = Process::timeout(15)
                ->input($feedContents)
                ->run([$printGtfsRt, '-s', '-a']);
        } catch (Exception $e) {
            Log::error("Error while decoding GTFS-RT feed from {$this->agency->slug}: {$e->getMessage()}");

            return null;
        }

        if (! $result->successful()) {
            Log::warning("Failed to decode GTFS-RT feed from {$this->agency->slug}", [
                'exit_code' => $result->exitCode(),
                'error' => Str::limit($result->errorOutput(), 500),
            ]);

            return null;
        }

        try {
            $decoded = json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            Log::warning("Invalid JSON from GTFS-RT decoder for {$this->agency->slug}: {$e->getMessage()}");

            return null;
        }

        if (! is_array($decoded) || ! isset($decoded['entity']) || ! is_array($decoded['entity'])) {
            Log::warning("Unexpected GTFS-RT decoder output type for {$this->agency->slug}");

            return null;
        }

        $headerTimestamp = $decoded['header']['timestamp']['low'] ?? null;

        return [
            'entities' => $decoded['entity'],
            'timestamp' => (is_numeric($headerTimestamp) && (int) $headerTimestamp > 0) ? (int) $headerTimestamp : null,
        ];
    }

    /**
     * Batch-load gtfs_route_id values for vehicles that provide a trip_id without a route_id.
     *
     * @param  array<int, array<string, mixed>>  $entities
     * @return array<string, ?string>
     */
    private function loadTripRoutes(array $entities): array
    {
        $tripIds = [];

        foreach ($entities as $entity) {
            $trip = $entity['vehicle']['trip'] ?? null;

            if (! is_array($trip) || ! blank($trip['route_id'] ?? null)) {
                continue;
            }

            $tripId = $trip['trip_id'] ?? null;

            if (filled($tripId)) {
                // Store the ID as the value: numeric-string array keys become integers in PHP,
                // which MySQL would then compare numerically against the VARCHAR column (no index use)
                $tripIds[(string) $tripId] = (string) $tripId;
            }
        }

        if (empty($tripIds)) {
            return [];
        }

        return Trip::query()
            ->where('agency_id', $this->agency->id)
            ->whereIn('gtfs_trip_id', array_values($tripIds))
            ->pluck('gtfs_route_id', 'gtfs_trip_id')
            ->all();
    }

    /**
     * Preload existing vehicles for this agency in a single query.
     *
     * @param  array<int, array<string, mixed>>  $entities
     * @return Collection<string, Vehicle>
     */
    private function loadExistingVehicles(array $entities): Collection
    {
        $vehicleIds = [];

        foreach ($entities as $entity) {
            $vehicleId = $entity['vehicle']['vehicle']['id'] ?? null;

            if (filled($vehicleId)) {
                $vehicleIds[(string) $vehicleId] = (string) $vehicleId;
            }
        }

        if (empty($vehicleIds)) {
            return collect();
        }

        return Vehicle::query()
            ->where('agency_id', $this->agency->id)
            ->whereIn('vehicle_id', array_values($vehicleIds))
            ->get(['id', 'agency_id', 'vehicle_id', 'last_seen_at'])
            ->keyBy(fn (Vehicle $vehicle): string => (string) $vehicle->vehicle_id);
    }

    /**
     * Bulk-upsert existing vehicles, create new vehicles, and collect carriage details and sync metrics.
     *
     * @param  array<int, array<string, mixed>>  $entities
     * @param  array<string, ?string>  $tripRoutes
     * @return array{
     *     seenVehicleIds: array<int, string>,
     *     carriagesToUpsert: array<int, array<string, mixed>>,
     *     vehicleCarriageMap: array<string, array<int, string>>,
     *     processedVehicles: int,
     *     vehiclesWithoutTrip: int,
     *     maxVehicleTimestamp: ?int,
     * }
     */
    private function syncVehicles(array $entities, array $tripRoutes): array
    {
        $existingVehicles = $this->loadExistingVehicles($entities);
        $connection = DB::connection();
        $mapper = new MapGtfsRtVehicle($this->agency, $this->time);

        $carriagesToUpsert = [];
        $vehicleCarriageMap = [];
        $seenVehicleIds = [];
        $vehiclesToUpsert = [];
        $newVehicles = [];
        $updatedVehicleIds = [];
        $firstAppearanceVehicles = [];
        $vehiclesWithoutTrip = 0;
        $maxVehicleTimestamp = null;

        foreach ($entities as $entity) {
            if (! isset($entity['vehicle']) || ! is_array($entity['vehicle'])) {
                continue;
            }

            $tripId = $entity['vehicle']['trip']['trip_id'] ?? null;

            $attributes = $mapper->map(
                $entity,
                filled($tripId) ? ($tripRoutes[(string) $tripId] ?? null) : null
            );

            if ($attributes === null) {
                continue;
            }

            $vehicle = $entity['vehicle'];
            $vehicleId = (string) $vehicle['vehicle']['id'];
            $seenVehicleIds[$vehicleId] = $vehicleId;

            if (blank($attributes['gtfs_trip_id'])) {
                $vehiclesWithoutTrip++;
            }

            // Track latest valid vehicle timestamp (clamped to job time) as a fallback for agency->timestamp
            if ($attributes['timestamp'] <= $this->time && ($maxVehicleTimestamp === null || $attributes['timestamp'] > $maxVehicleTimestamp)) {
                $maxVehicleTimestamp = $attributes['timestamp'];
            }

            if (isset($vehicle['multi_carriage_details']) && is_array($vehicle['multi_carriage_details'])) {
                // Cast IDs to string so queries don't fail if JSON provides integers.
                $vehicleCarriageMap[$vehicleId] = [];

                foreach ($vehicle['multi_carriage_details'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $carriageId = $item['id'] ?? null;

                    if (! filled($carriageId)) {
                        continue;
                    }

                    $carriageIdStr = (string) $carriageId;

                    $carriagesToUpsert[] = [
                        'agency_id' => $this->agency->id,
                        'carriage_id' => $carriageIdStr,
                        'vehicle_id' => $vehicleId,
                        'label' => $item['label'] ?? null,
                        'occupancy_status' => $item['occupancy_status'] ?? null,
                        'sequence' => $item['carriage_sequence'] ?? null,
                    ];

                    $vehicleCarriageMap[$vehicleId][] = $carriageIdStr;
                }
            }

            $existing = $existingVehicles->get($vehicleId);

            if ($existing !== null) {
                // Mirror Vehicle::isFirstAppearanceToday() using last_seen_at since bulk upsert skips model events
                if (
                    $existing->last_seen_at !== null
                    && ! $existing->last_seen_at->copy()->subHours(4)->isCurrentDay()
                    && $attributes['last_seen_at']->copy()->subHours(4)->isCurrentDay()
                ) {
                    $existing->forceFill($attributes);
                    $firstAppearanceVehicles[$existing->id] = $existing;
                }

                $row = $attributes;
                $row['id'] = $existing->id;
                $row['agency_id'] = $this->agency->id;
                $row['vehicle_id'] = $vehicleId;
                $row['position'] = $attributes['position']->toSqlExpression($connection);
                $row['last_seen_at'] = $attributes['last_seen_at']->toDateTimeString();

                $vehiclesToUpsert[$vehicleId] = $row;
            } else {
                $attributes['agency_id'] = $this->agency->id;
                $attributes['vehicle_id'] = $vehicleId;
                $attributes['vehicle_type'] = $this->agency->default_vehicle_type;

                $newVehicles[$vehicleId] = $attributes;
            }
        }

        // Bulk-upsert existing vehicles by primary key to avoid consuming auto-increment IDs on updates
        foreach (array_chunk(array_values($vehiclesToUpsert), self::UPSERT_CHUNK_SIZE) as $chunk) {
            try {
                Vehicle::upsert($chunk, ['id'], self::VEHICLE_UPSERT_COLUMNS);

                foreach ($chunk as $row) {
                    $updatedVehicleIds[$row['id']] = $row['id'];
                }
            } catch (Exception $e) {
                Log::warning('Vehicle batch upsert failed', [
                    'agency' => $this->agency->slug,
                    'chunk_size' => count($chunk),
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        // Preload agency links once so creating/created listeners do not lazy-load per new vehicle
        if (! empty($newVehicles)) {
            $this->agency->loadMissing('links:id');
        }

        // Create brand-new vehicles through Eloquent so creating/created listeners run
        foreach ($newVehicles as $attributes) {
            try {
                $newVehicle = new Vehicle($attributes);
                $newVehicle->setRelation('agency', $this->agency);
                $newVehicle->save();
            } catch (Exception $e) {
                Log::warning('Vehicle in the refresh failed', [
                    'agency' => $this->agency->slug,
                    'exception' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        foreach ($firstAppearanceVehicles as $vehicleIdKey => $vehicle) {
            if (isset($updatedVehicleIds[$vehicleIdKey])) {
                VehicleUpdated::dispatch($vehicle);
            }
        }

        return [
            'seenVehicleIds' => array_values($seenVehicleIds),
            'carriagesToUpsert' => $carriagesToUpsert,
            'vehicleCarriageMap' => $vehicleCarriageMap,
            'processedVehicles' => count($seenVehicleIds),
            'vehiclesWithoutTrip' => $vehiclesWithoutTrip,
            'maxVehicleTimestamp' => $maxVehicleTimestamp,
        ];
    }

    /**
     * Mass-upsert reported carriages and clear attachments for carriages no longer reported.
     *
     * @param  array<int, array<string, mixed>>  $carriagesToUpsert
     * @param  array<string, array<int, string>>  $vehicleCarriageMap
     */
    private function syncCarriages(array $carriagesToUpsert, array $vehicleCarriageMap): void
    {
        if (! empty($carriagesToUpsert)) {
            foreach (array_chunk($carriagesToUpsert, 500) as $chunk) {
                try {
                    Carriage::upsert(
                        $chunk,
                        ['agency_id', 'carriage_id'],
                        ['label', 'occupancy_status', 'sequence', 'vehicle_id']
                    );
                } catch (Exception $e) {
                    Log::warning('Carriage batch upsert failed', [
                        'agency' => $this->agency->slug,
                        'chunk_size' => count($chunk),
                        'exception' => $e->getMessage(),
                    ]);
                }
            }
        }

        if (empty($vehicleCarriageMap)) {
            return;
        }

        // Load currently attached carriages in one query and detach any missing from the feed
        $attachedCarriages = Carriage::query()
            ->where('agency_id', $this->agency->id)
            ->whereIn('vehicle_id', array_map(strval(...), array_keys($vehicleCarriageMap)))
            ->get(['id', 'vehicle_id', 'carriage_id']);

        $detachedIds = [];

        foreach ($attachedCarriages as $carriage) {
            $reported = $vehicleCarriageMap[(string) $carriage->vehicle_id] ?? [];

            if (! in_array($carriage->carriage_id, $reported, true)) {
                $detachedIds[] = $carriage->id;
            }
        }

        if (! empty($detachedIds)) {
            Carriage::whereIn('id', $detachedIds)->update([
                'vehicle_id' => null,
                'sequence' => null,
                'occupancy_status' => null,
            ]);
        }
    }

    /**
     * Mark vehicles not seen in this refresh as inactive.
     *
     * @param  array<int, string>  $seenVehicleIds
     */
    private function deactivateUnseenVehicles(array $seenVehicleIds): void
    {
        $query = Vehicle::where('agency_id', $this->agency->id)
            ->where('is_active', true);

        if (! empty($seenVehicleIds)) {
            $query->whereNotIn('vehicle_id', $seenVehicleIds);
        }

        $query->update(['is_active' => false]);
    }
}
