<?php

namespace App\Jobs\RealtimeData;

use App\Actions\HandleExpiredRealtimeData;
use App\Models\Agency;
use Carbon\Carbon;
use Cron\CronExpression;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CheckTimestamps implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 180;

    public function uniqueId(): string
    {
        return 'check-timestamps';
    }

    public function handle(): void
    {
        $now = now();
        $agenciesToCheck = Agency::where('refresh_is_active', true)->where('is_active', true)->get();

        foreach ($agenciesToCheck as $agency) {
            $cutoff = $this->stalenessCutoff($agency, $now);
            $isStale = ! is_numeric($agency->timestamp)
                || (int) $agency->timestamp <= 0
                || Carbon::createFromTimestamp((int) $agency->timestamp)->isBefore($cutoff);

            $action = new HandleExpiredRealtimeData($agency);

            if ($isStale) {
                $action->execute();
            } else {
                $action->resolve();
            }
        }
    }

    private function stalenessCutoff(Agency $agency, Carbon $now): Carbon
    {
        if (filled($agency->cron_schedule) && CronExpression::isValidExpression($agency->cron_schedule)) {
            $lastDue = Carbon::instance((new CronExpression($agency->cron_schedule))->getPreviousRunDate($now, 0, true));

            return $lastDue->copy()->subMinutes(5);
        }

        return $now->copy()->subMinutes(5);
    }
}
