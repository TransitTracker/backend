<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class CleanFolders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $preservedGitignores = [
            'realtime/.gitignore',
            'static/.gitignore',
        ];

        $filesToDelete = collect([
            ...Storage::files('realtime'),
            ...Storage::allFiles('static'),
        ])
            ->reject(fn (string $path): bool => in_array($path, $preservedGitignores, true))
            ->values()
            ->all();

        if ($filesToDelete !== []) {
            Storage::delete($filesToDelete);
        }

        collect(Storage::directories('static'))->each(function (string $directory): void {
            Storage::deleteDirectory($directory);
        });

        $gitignore = "*\n!.gitignore\n";

        foreach ($preservedGitignores as $path) {
            if (! Storage::exists($path)) {
                Storage::put($path, $gitignore);
            }
        }
    }
}
