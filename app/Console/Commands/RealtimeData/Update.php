<?php

namespace App\Console\Commands\RealtimeData;

use App\Jobs\RealtimeData\DispatchAgency;
use App\Models\Agency;
use Cron\CronExpression;
use Illuminate\Console\Command;

class Update extends Command
{
    protected $signature = 'realtime:update {agency? : The slug of the agency} {--f|force : Force the refresh (ignore Cron and refresh_is_active)}';

    protected $description = 'Update the realtime data of all agencies or the specified agency';

    public function handle()
    {
        $forceRefresh = (bool) $this->option('force');
        $now = now();

        // Start the query
        $agencies = Agency::query();

        // Only include active agencies if refresh not forced
        if (! $forceRefresh) {
            $agencies->where(['is_active' => true, 'refresh_is_active' => true]);
        }

        // Search for a particular agency if specified
        if ($agencySlug = $this->argument('agency')) {
            $agencies->where('slug', $agencySlug);
        }

        $results = $agencies->get();

        // Throw error if no agency has been found
        if ($results->isEmpty()) {
            $this->error("Unknown agency {$agencySlug}");

            return Command::FAILURE;
        }

        $dispatchedCount = 0;

        foreach ($results as $agency) {
            if (! $forceRefresh && ! (new CronExpression($agency->cron_schedule))->isDue($now)) {
                continue;
            }

            DispatchAgency::dispatch($agency, $forceRefresh)->onQueue('realtime-download');
            $dispatchedCount++;
        }

        $this->newLine();
        $this->info("Refresh launched for {$dispatchedCount} agencies!");

        return Command::SUCCESS;
    }
}
