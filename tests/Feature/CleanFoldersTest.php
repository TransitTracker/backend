<?php

namespace Tests\Feature;

use App\Jobs\CleanFolders;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CleanFoldersTest extends TestCase
{
    public function test_cleans_realtime_and_static_files_without_modifying_existing_gitignore_files(): void
    {
        Storage::fake();

        $realtimeGitignore = "*\n!.gitignore\n# keep realtime\n";
        $staticGitignore = "*\n!.gitignore\n# keep static\n";

        Storage::put('realtime/.gitignore', $realtimeGitignore);
        Storage::put('realtime/stm.pb', 'realtime-payload');
        Storage::put('static/.gitignore', $staticGitignore);
        Storage::put('static/stm-123.zip', 'zip-payload');
        Storage::put('static/agency/routes.txt', 'routes-payload');

        (new CleanFolders)->handle();

        Storage::assertMissing('realtime/stm.pb');
        Storage::assertMissing('static/stm-123.zip');
        Storage::assertMissing('static/agency/routes.txt');
        $this->assertFalse(Storage::directoryExists('static/agency'));
        Storage::assertExists('realtime/.gitignore', $realtimeGitignore);
        Storage::assertExists('static/.gitignore', $staticGitignore);
    }

    public function test_creates_missing_gitignore_files_with_negated_rule(): void
    {
        Storage::fake();

        Storage::put('realtime/stm.pb', 'realtime-payload');
        Storage::put('static/stm-123.zip', 'zip-payload');

        (new CleanFolders)->handle();

        Storage::assertMissing('realtime/stm.pb');
        Storage::assertMissing('static/stm-123.zip');
        Storage::assertExists('realtime/.gitignore', "*\n!.gitignore\n");
        Storage::assertExists('static/.gitignore', "*\n!.gitignore\n");
    }
}
