<?php

namespace App\Console\Commands\StaticData;

use App\Actions\HandleExpiredGtfs;
use App\Actions\Notifications\SendAdminSlackNotification;
use App\Jobs\StaticData\DownloadStatic;
use App\Models\Agency;
use App\Notifications\StaticDataUpdated;
use Illuminate\Bus\Batch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Symfony\Component\Console\Helper\Table;

class Update extends Command
{
    protected $signature = 'static:update
        {agency? : The slug of the agency}
        {--f|force : Force the refresh, only works when agency is specified}
        {--s|select : Select interactively which files to include}
        {--file=* : Directly choose files to include}';

    protected $description = 'Update the static data of all agencies or the specified agency';

    public function __construct()
    {
        parent::__construct();
    }

    private Table $table;

    public function handle()
    {
        $files = [
            'calendar.txt',
            'routes.txt',
            'stops.txt',
            'trips.txt',
            'stop_times.txt',
            'shapes.txt',
        ];

        $this->table = new Table($this->output);
        $this->table->setHeaders(['Agency', 'View on Horizon']);

        if ($chosenFiles = $this->option('file')) {
            $files = $chosenFiles;
        } elseif ($this->option('select')) {
            $files = $this->choice('Please select the files to update', $files, null, null, true);
        }

        if ($agencySlug = $this->argument('agency')) {
            $agency = Agency::where('slug', $agencySlug)->firstOrFail();

            if ($this->option('force')) {
                $this->line('Removing latest etag to force download');
                // Reset etag to force download
                $agency->update(['static_etag' => '']);
            }

            $this->createBatch($agency, $files);

            $this->table->render();

            return;
        }

        foreach (Agency::all() as $agency) {
            // Agency without etag will only update on sunday
            if (! $agency->static_etag && ! now()->isSunday()) {
                $this->line("skipping {$agency->short_name}");

                continue;
            }

            $this->createBatch($agency, $files);
        }

        $this->table->render();
        $this->newLine();
    }

    private function createBatch(Agency $agency, array $files)
    {
        $time = now()->toDateString();

        $batch = Bus::batch([
            new DownloadStatic($agency, $files),
        ])
            ->onQueue('static')
            ->name("{$agency->short_name} static refresh {$time}")
            ->finally(function (Batch $batch) use ($agency): void {
                if ($batch->cancelled() || $batch->hasFailures()) {
                    return;
                }

                (new SendAdminSlackNotification)->execute(new StaticDataUpdated($agency));
                (new HandleExpiredGtfs($agency))->resolve();
            })
            ->dispatch();

        $this->table->addRow([
            $agency->short_name,
            Str::replace('/api', '', route('horizon.jobs-batches.show', [
                'id' => $batch->id,
            ])),
        ]);
    }
}
