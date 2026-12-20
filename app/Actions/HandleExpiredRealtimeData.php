<?php

namespace App\Actions;

use App\Actions\Notifications\SendAdminSlackNotification;
use App\Jobs\RealtimeData\CheckTimestamps;
use App\Models\Agency;
use App\Models\FailedJob;
use App\Notifications\RealtimeDataExpired;

class HandleExpiredRealtimeData
{
    private const COOLDOWN_HOURS = 1;

    public function __construct(private Agency $agency) {}

    public function execute(): void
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
                'name' => CheckTimestamps::class,
                'agency_id' => $this->agency->id,
                'exception' => 'expiredRealtimeData',
                'snooze' => now()->addHours(self::COOLDOWN_HOURS),
            ]);
        }

        (new SendAdminSlackNotification)->execute(new RealtimeDataExpired($this->agency, $failedJob));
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
            'name' => CheckTimestamps::class,
            'agency_id' => $this->agency->id,
            'exception' => 'expiredRealtimeData',
        ]);
    }
}
