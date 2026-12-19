<?php

namespace App\Jobs\RealtimeData;

use App\Models\Agency;
use App\Models\Carriage;
use App\Models\Stat;
use App\Models\Vehicle;
use Carbon\Carbon;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use MatanYadaev\EloquentSpatial\Objects\Point;

class JavascriptGtfsRtHandler implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(private Agency $agency, private int $time) {}

    private array $activeArray = [];

    /**
     * Get the middleware the job should pass through.
     *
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

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $storagePath = "realtime/{$this->agency->slug}";
        $printGtfsRt = config('transittracker.print_gtfs_rt_bin');

        if (! Storage::exists($storagePath)) {
            Log::warning("Missing GTFS-RT feed file for {$this->agency->slug}");

            return;
        }

        $feedContents = Storage::get($storagePath);

        if (blank($feedContents) || blank($printGtfsRt)) {
            Log::warning("Empty GTFS-RT feed or missing decoder binary for {$this->agency->slug}");

            return;
        }

        // Convert protobuf to PHP object
        try {
            $result = Process::timeout(30)
                ->input($feedContents)
                ->run([$printGtfsRt, '-s']);
        } catch (Exception $e) {
            Log::error("Error while decoding GTFS-RT feed from {$this->agency->slug}: {$e->getMessage()}");

            return;
        }

        if (! $result->successful()) {
            Log::error("Failed to decode GTFS-RT feed from {$this->agency->slug}", [
                'exit_code' => $result->exitCode(),
                'error' => Str::limit($result->errorOutput(), 500),
            ]);

            return;
        }

        try {
            $decoded = json_decode($result->output(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            Log::warning("Invalid JSON from GTFS-RT decoder for {$this->agency->slug}: {$e->getMessage()}");

            return;
        }

        if (! is_array($decoded)) {
            Log::warning("Unexpected GTFS-RT decoder output type for {$this->agency->slug}");

            return;
        }

        $collection = collect($decoded);
        $count = $collection->count();

        $carriagesToUpsert = [];
        $vehicleCarriageMap = [];
        $seenVehicleIds = [];

        // Go through each vehicle
        // Where not null to exclude alerts and trip updates
        $collection->whereNotNull('vehicle')->each(function ($entity) use (&$carriagesToUpsert, &$vehicleCarriageMap, &$seenVehicleIds) {
            /*
             * Check if entity has vehiclePosition or if is not valid
             */
            if (
                ! isset($entity->vehicle->trip, $entity->vehicle->position, $entity->vehicle->vehicle->id)
                || ! filled($entity->vehicle->vehicle->id)
            ) {
                return;
            }
            $vehicle = $entity->vehicle;
            $lastSeenAt = $this->processField($vehicle->timestamp ?? null, 'timestamp');

            /*
             * Prepare a new array to update the vehicle model
             */
            $newVehicle = [
                'is_active' => true,
                'gtfs_trip_id' => $this->processField($vehicle->trip->trip_id ?? null),
                'gtfs_route_id' => $this->processField($vehicle->trip->route_id ?? null),
                'start_time' => $this->processField($vehicle->trip->start_time ?? null),
                'schedule_relationship' => $this->processField($vehicle->trip->schedule_relationship ?? null),
                'position' => $this->processField(['lat' => $vehicle->position->latitude ?? null, 'lon' => $vehicle->position->longitude ?? null], 'position'),
                'current_stop_sequence' => $this->processField($vehicle->current_stop_sequence ?? null),
                'current_status' => $this->processField($vehicle->current_status ?? null),
                'timestamp' => $lastSeenAt->getTimestamp(),
                'gtfs_stop_id' => $this->processField($vehicle->stop_id ?? null),
                'last_seen_at' => $lastSeenAt,
            ];

            // Skip if outdated
            if ($newVehicle['last_seen_at']->diffInMinutes() > 3) {
                return;
            }

            // Add vehicle ID to seen vehicles after the outdated check
            $seenVehicleIds[] = $vehicle->vehicle->id;

            /*
             * Update vehicles carriage
             */
            if (property_exists($vehicle, 'multi_carriage_details') && is_iterable($vehicle->multi_carriage_details)) {
                // Cast every carriage and vehicle IDs to string. Otherwise, queries will fail if one of them is passed as an integer from JSON.
                $vehicleIdStr = (string) $vehicle->vehicle->id;
                $vehicleCarriageMap[$vehicleIdStr] = [];

                foreach ($vehicle->multi_carriage_details as $item) {
                    $carriageIdStr = isset($item->id) ? (string) $item->id : null;

                    $carriagesToUpsert[] = [
                        'agency_id' => $this->agency->id,
                        'carriage_id' => $carriageIdStr,
                        'vehicle_id' => $vehicleIdStr,
                        'label' => $item->label ?? null,
                        'occupancy_status' => $item->occupancy_status ?? null,
                        'sequence' => $item->carriage_sequence ?? null,
                    ];

                    if ($carriageIdStr !== null) {
                        $vehicleCarriageMap[$vehicleIdStr][] = $carriageIdStr;
                    }
                }
            }

            /*
             * Create or update the vehicle model
             */
            try {
                $vehicleModel = Vehicle::updateOrCreate(['agency_id' => $this->agency->id, 'vehicle_id' => $vehicle->vehicle->id], $newVehicle);

                $this->activeArray[] = $vehicleModel->id;
            } catch (Exception $e) {
                Log::warning('Vehicle in the refresh failed', [
                    'agency' => $this->agency->slug,
                    'exception' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]);
            }
        });

        // Mass Upsert Carriages
        if (! empty($carriagesToUpsert)) {
            Carriage::upsert(
                $carriagesToUpsert,
                ['agency_id', 'carriage_id'],
                ['label', 'occupancy_status', 'sequence', 'vehicle_id']
            );
        }

        // Disassociate carriages that are no longer attached to vehicles reporting multi_carriage_details
        foreach ($vehicleCarriageMap as $vehicleId => $reportedCarriageIds) {
            $query = Carriage::where('agency_id', $this->agency->id)
                ->where('vehicle_id', (string) $vehicleId);

            if (! empty($reportedCarriageIds)) {
                $query->whereNotIn('carriage_id', $reportedCarriageIds);
            }

            $query->update([
                'vehicle_id' => null,
                'sequence' => null,
                'occupancy_status' => null,
            ]);
        }

        // Mark unseen vehicles as inactive in a single query
        if (! empty($seenVehicleIds)) {
            Vehicle::where('agency_id', $this->agency->id)
                ->where('is_active', true)
                ->whereNotIn('vehicle_id', $seenVehicleIds)
                ->update(['is_active' => false]);
        }

        // Replace timestamp
        $this->agency->timestamp = $this->time;
        $this->agency->save();

        // Add statistics
        Stat::create([
            'type' => 'vehicleTotal',
            'data' => [
                'count' => $count,
                'agency' => $this->agency->slug,
                'time' => $this->time,
            ],
        ]);
    }

    private function processField(mixed $value, ?string $transformer = null): mixed
    {
        if ($transformer === 'timestamp') {
            // Sometimes timestamp can have high and low value, or just be direct
            $candidate = is_object($value) ? ($value->low ?? null) : $value;
            $timestamp = (is_numeric($candidate) && (int) $candidate > 0) ? (int) $candidate : $this->time;

            return Carbon::createFromTimestamp($timestamp, 'America/Toronto');
        }

        if (! filled($value)) {
            return null;
        }

        if ($transformer === 'label' && in_array($this->agency->slug, ['go', 'up', 'la', 'vr', 'lr', 'lasso', 'sju', 'so', 'hsl', 'pi', 'rous', 'sv', 'tm', 'crc'])) {
            return null;
        }

        if ($transformer === 'position') {
            $lat = $value['lat'] ?? null;
            $lon = $value['lon'] ?? null;

            if (is_numeric($lat) && is_numeric($lon) && $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180) {
                return new Point(round((float) $lat, 5), round((float) $lon, 5));
            }

            return null;
        }

        return $value;
    }
}
