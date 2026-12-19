<?php

namespace App\Console\Commands\Vehicles;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\ResponseCache\Facades\ResponseCache;

class RemoveDuplicateVehicleLinks extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vehicles:remove-duplicate-links {--dry-run : Simulate the command without deleting records}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Find and remove duplicate links related to vehicles';

    /**
     * The console command aliases.
     *
     * @var array<int, string>
     */
    protected $aliases = ['links:remove-duplicate-vehicles'];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Scanning for duplicate links related to vehicles...');

        $idsToDelete = DB::table('link_vehicle as lv1')
            ->join('link_vehicle as lv2', function ($join) {
                $join->on('lv1.link_id', '=', 'lv2.link_id')
                    ->on('lv1.vehicle_id', '=', 'lv2.vehicle_id')
                    ->whereColumn('lv1.id', '>', 'lv2.id');
            })
            ->distinct()
            ->pluck('lv1.id');

        $count = $idsToDelete->count();

        if ($count === 0) {
            $this->info('No duplicate links related to vehicles found.');

            return Command::SUCCESS;
        }

        $duplicatePairsCount = DB::table('link_vehicle')
            ->select('vehicle_id', 'link_id')
            ->groupBy('vehicle_id', 'link_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        if ($this->option('dry-run')) {
            $this->warn("Found {$count} duplicate link-vehicle association(s) across {$duplicatePairsCount} vehicle-link pair(s).");
            $this->info('Dry run: no records were deleted.');

            return Command::SUCCESS;
        }

        $idsToDelete->chunk(1000)->each(function ($chunk) {
            DB::table('link_vehicle')->whereIn('id', $chunk)->delete();
        });

        ResponseCache::clear(['links']);

        $this->info("Successfully removed {$count} duplicate link-vehicle association(s) across {$duplicatePairsCount} vehicle-link pair(s).");

        return Command::SUCCESS;
    }
}
