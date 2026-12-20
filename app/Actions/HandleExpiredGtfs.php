<?php

namespace App\Actions;

use App\Actions\Notifications\SendAdminSlackNotification;
use App\Models\Agency;
use App\Models\FailedJob;
use App\Notifications\StaticGtfsExpired;

class HandleExpiredGtfs
{
    private const COOLDOWN_HOURS = 24;

    public function __construct(private Agency $agency) {}

    public function execute(int $missingTripsCount = 0, int $totalTripsCount = 0): void
    {
        $failedJob = $this->findActiveIncident();

        if ($failedJob !== null && $failedJob->snooze?->isFuture()) {
            return;
        }

        if ($failedJob !== null) {
            $failedJob->snooze = now()->addHours(self::COOLDOWN_HOURS);
            $failedJob->save();
        } else {
            $failedJob = FailedJob::create([
                'name' => self::class,
                'agency_id' => $this->agency->id,
                'exception' => 'expiredGtfs',
                'snooze' => now()->addHours(self::COOLDOWN_HOURS),
            ]);
        }

        (new SendAdminSlackNotification)->execute(
            new StaticGtfsExpired($this->agency, $failedJob, $missingTripsCount, $totalTripsCount)
        );
    }

    public function resolve(): void
    {
        $failedJob = $this->findActiveIncident();

        if ($failedJob === null) {
            return;
        }

        $failedJob->delete();
    }

    private function findActiveIncident(): ?FailedJob
    {
        return FailedJob::firstWhere([
            'agency_id' => $this->agency->id,
            'exception' => 'expiredGtfs',
        ]);
    }
}
