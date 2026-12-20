<?php

namespace Tests\Feature;

use App\Jobs\RealtimeData\JavascriptGtfsRtHandler;
use App\Models\Agency;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class JavascriptGtfsRtHandlerResilienceTest extends TestCase
{
    private function makeAgency(int $timestamp = 1700000000): Agency
    {
        return new Agency([
            'id' => 1,
            'slug' => 'test-agency',
            'timestamp' => $timestamp,
        ]);
    }

    public function test_it_configures_without_overlapping_for_30_seconds(): void
    {
        $handler = new JavascriptGtfsRtHandler($this->makeAgency(), 1700000100);

        $middleware = $handler->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame(30, $middleware[0]->expiresAfter);
    }

    public function test_it_returns_early_when_feed_file_is_missing_or_empty(): void
    {
        Storage::fake();
        Process::fake();
        Config::set('transittracker.print_gtfs_rt_bin', '/usr/local/bin/print-gtfs-rt');

        $agency = $this->makeAgency(1700000000);
        (new JavascriptGtfsRtHandler($agency, 1700000100))->handle();

        Storage::put('realtime/test-agency', '');
        (new JavascriptGtfsRtHandler($agency, 1700000100))->handle();

        Process::assertNothingRan();
        $this->assertSame(1700000000, $agency->timestamp);
    }

    public function test_it_returns_early_without_updating_timestamp_when_decoder_fails(): void
    {
        Storage::fake();
        Storage::put('realtime/test-agency', 'corrupt-protobuf-bytes');
        Config::set('transittracker.print_gtfs_rt_bin', '/usr/local/bin/print-gtfs-rt');

        Process::fake([
            '*' => Process::result(
                output: '',
                errorOutput: 'Error: unexpected wire type 7',
                exitCode: 1,
            ),
        ]);

        $agency = $this->makeAgency(1700000000);
        (new JavascriptGtfsRtHandler($agency, 1700000100))->handle();

        Process::assertRan(['/usr/local/bin/print-gtfs-rt', '-s']);
        $this->assertSame(1700000000, $agency->timestamp);
    }

    public function test_it_returns_early_without_updating_timestamp_when_decoder_returns_invalid_json(): void
    {
        Storage::fake();
        Storage::put('realtime/test-agency', 'some-bytes');
        Config::set('transittracker.print_gtfs_rt_bin', '/usr/local/bin/print-gtfs-rt');

        Process::fake([
            '*' => Process::result(
                output: '{not-valid-json',
                exitCode: 0,
            ),
        ]);

        $agency = $this->makeAgency(1700000000);
        (new JavascriptGtfsRtHandler($agency, 1700000100))->handle();

        $this->assertSame(1700000000, $agency->timestamp);
    }
}
