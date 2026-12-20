<?php

namespace Tests\Feature;

use App\Jobs\RealtimeData\NewGtfsRtHandler;
use App\Listeners\SendUpdatedVehicleNotification;
use App\Models\Agency;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class NewGtfsRtHandlerResilienceTest extends TestCase
{
    private function makeAgency(int $timestamp = 1700000000): Agency
    {
        return new Agency([
            'id' => 1,
            'slug' => 'test-agency',
            'timestamp' => $timestamp,
        ]);
    }

    public function test_it_configures_both_uniqueness_and_without_overlapping_for_30_seconds(): void
    {
        $handler = new NewGtfsRtHandler($this->makeAgency(), 1700000100);

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $handler);
        $this->assertSame('realtime-process:test-agency', $handler->uniqueId());
        $this->assertSame(30, $handler->uniqueFor);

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
        app()->call([new NewGtfsRtHandler($agency, 1700000100), 'handle']);

        Storage::put('realtime/test-agency', '');
        app()->call([new NewGtfsRtHandler($agency, 1700000100), 'handle']);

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
        app()->call([new NewGtfsRtHandler($agency, 1700000100), 'handle']);

        Process::assertRan(['/usr/local/bin/print-gtfs-rt', '-s', '-a']);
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
        app()->call([new NewGtfsRtHandler($agency, 1700000100), 'handle']);

        $this->assertSame(1700000000, $agency->timestamp);
    }

    public function test_send_updated_vehicle_notification_is_queued(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new SendUpdatedVehicleNotification);
    }

    public function test_vehicle_first_appearance_today_uses_last_seen_at_without_mutating_it(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 8, 0, 0, 'America/Toronto'));

        $yesterday = Carbon::create(2026, 12, 19, 20, 0, 0, 'America/Toronto');
        $today = Carbon::create(2026, 12, 20, 8, 0, 0, 'America/Toronto');

        $vehicle = new Vehicle;
        $vehicle->setRawAttributes([
            'last_seen_at' => $yesterday->toDateTimeString(),
        ], sync: true);
        $vehicle->last_seen_at = $today->copy();

        $this->assertTrue($vehicle->isFirstAppearanceToday());
        $this->assertSame('2026-12-20 08:00:00', $vehicle->last_seen_at->toDateTimeString());

        // Second appearance the same day should return false
        $vehicle->setRawAttributes([
            'last_seen_at' => Carbon::create(2026, 12, 20, 7, 0, 0, 'America/Toronto')->toDateTimeString(),
        ], sync: true);
        $vehicle->last_seen_at = $today->copy();

        $this->assertFalse($vehicle->isFirstAppearanceToday());

        Carbon::setTestNow();
    }

    public function test_forget_vehicle_response_cache_deletes_matching_hashed_keys_in_batch(): void
    {
        Config::set('responsecache.enabled', true);
        Config::set('responsecache.cache.store', 'array');
        Config::set('responsecache.cache.tag', '');

        $store = Cache::store('array');
        $keys = [
            'responsecache-'.md5('/v2/vehicles/42-GET/en'),
            'responsecache-'.md5('/v2/vehicles/42-GET/fr'),
            'responsecache-'.md5('/v2/vehicles/99-GET/en'),
            'responsecache-'.md5('/v2/vehicles/99-GET/fr'),
        ];

        foreach ($keys as $key) {
            $store->put($key, 'cached-payload', 60);
        }

        $untouchedKey = 'responsecache-'.md5('/v2/vehicles/100-GET/en');
        $store->put($untouchedKey, 'keep-me', 60);

        $handler = new NewGtfsRtHandler($this->makeAgency(), 1700000100);
        $method = new ReflectionMethod(NewGtfsRtHandler::class, 'forgetVehicleResponseCache');
        $method->invoke($handler, [42, 99]);

        foreach ($keys as $key) {
            $this->assertFalse($store->has($key));
        }

        $this->assertTrue($store->has($untouchedKey));
    }
}
