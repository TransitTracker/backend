<?php

namespace App\Actions\RealtimeData;

use App\Actions\HandleExpiredGtfs;
use App\Models\Agency;
use App\Models\Gtfs\Trip;

class CheckStaticGtfsFreshness
{
    /**
     * @param  array<int, string>  $reportedTripIds
     */
    public function execute(Agency $agency, array $reportedTripIds): void
    {
        $tripIds = array_values(array_filter(
            array_map(static fn (mixed $id): string => trim((string) $id), $reportedTripIds),
            static fn (string $id): bool => $id !== '',
        ));

        if (empty($tripIds)) {
            return;
        }

        $uniqueTripIds = array_values(array_unique($tripIds));

        $existingTripIds = Trip::query()
            ->where('agency_id', $agency->id)
            ->whereIn('gtfs_trip_id', $uniqueTripIds)
            ->pluck('gtfs_trip_id')
            ->flip()
            ->all();

        $missingCount = 0;

        foreach ($tripIds as $tripId) {
            if (! isset($existingTripIds[$tripId])) {
                $missingCount++;
            }
        }

        $totalCount = count($tripIds);
        $action = new HandleExpiredGtfs($agency);

        if (($missingCount / $totalCount) > 0.5) {
            $action->execute($missingCount, $totalCount);
        } else {
            $action->resolve();
        }
    }
}
