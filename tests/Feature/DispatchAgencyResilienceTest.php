<?php

namespace Tests\Feature;

use App\Jobs\RealtimeData\DispatchAgency;
use App\Jobs\RealtimeData\JavascriptGtfsRtHandler;
use App\Jobs\RealtimeData\NewGtfsRtHandler;
use App\Models\Agency;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class DispatchAgencyResilienceTest extends TestCase
{
    private function makeAgency(string $realtimeType = 'javascript-gtfsrt'): Agency
    {
        return new Agency([
            'id' => 1,
            'slug' => 'test-agency',
            'cron_schedule' => '* * * * *',
            'refresh_is_active' => true,
            'realtime_url' => 'https://example.com/gtfs-rt',
            'realtime_type' => $realtimeType,
            'headers' => [],
        ]);
    }

    public function test_it_retries_503_and_recovers_on_subsequent_attempt(): void
    {
        Sleep::fake();
        Storage::fake();
        Queue::fake();

        Http::fake([
            'example.com/*' => Http::sequence()
                ->push('Service Unavailable', 503)
                ->push('protobuf-binary-data', 200),
        ]);

        (new DispatchAgency($this->makeAgency(), forceRefresh: true))->handle();

        Http::assertSentCount(2);
        Storage::assertExists('realtime/test-agency');
        Queue::assertPushedOn('realtime-process', JavascriptGtfsRtHandler::class);
    }

    public function test_it_does_not_throw_when_500_or_503_exhausts_retries(): void
    {
        Sleep::fake();
        Storage::fake();
        Queue::fake();

        Http::fake([
            'example.com/*' => Http::response('Internal Server Error', 500),
        ]);

        (new DispatchAgency($this->makeAgency(), forceRefresh: true))->handle();

        Http::assertSentCount(3);
        Storage::assertMissing('realtime/test-agency');
        Queue::assertNothingPushed();
    }

    public function test_it_does_not_retry_404_or_429_and_exits_gracefully(): void
    {
        Sleep::fake();
        Storage::fake();
        Queue::fake();

        Http::fake([
            'example.com/404' => Http::response('Not Found', 404),
            'example.com/429' => Http::response('Too Many Requests', 429, ['Retry-After' => '60']),
        ]);

        $agency404 = $this->makeAgency();
        $agency404->realtime_url = 'https://example.com/404';
        (new DispatchAgency($agency404, forceRefresh: true))->handle();

        $agency429 = $this->makeAgency();
        $agency429->realtime_url = 'https://example.com/429';
        (new DispatchAgency($agency429, forceRefresh: true))->handle();

        Http::assertSentCount(2);
        Storage::assertMissing('realtime/test-agency');
        Queue::assertNothingPushed();
    }

    public function test_it_handles_connection_timeout_exception_gracefully(): void
    {
        Sleep::fake();
        Storage::fake();
        Queue::fake();

        $attempts = 0;

        Http::fake([
            'example.com/*' => function () use (&$attempts) {
                $attempts++;

                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        (new DispatchAgency($this->makeAgency(), forceRefresh: true))->handle();

        $this->assertSame(3, $attempts);
        Storage::assertMissing('realtime/test-agency');
        Queue::assertNothingPushed();
    }

    public function test_it_rejects_empty_or_html_responses_for_gtfsrt(): void
    {
        Storage::fake();
        Queue::fake();

        Http::fake([
            'example.com/empty' => Http::response('', 200),
            'example.com/html' => Http::response('<!DOCTYPE html><html><body>Maintenance</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $agencyEmpty = $this->makeAgency();
        $agencyEmpty->realtime_url = 'https://example.com/empty';
        (new DispatchAgency($agencyEmpty, forceRefresh: true))->handle();

        $agencyHtml = $this->makeAgency();
        $agencyHtml->realtime_url = 'https://example.com/html';
        (new DispatchAgency($agencyHtml, forceRefresh: true))->handle();

        $agencyNewHtml = $this->makeAgency('new-gtfsrt');
        $agencyNewHtml->realtime_url = 'https://example.com/html';
        (new DispatchAgency($agencyNewHtml, forceRefresh: true))->handle();

        Storage::assertMissing('realtime/test-agency');
        Queue::assertNothingPushed();
    }

    public function test_it_dispatches_new_gtfs_rt_handler_for_new_gtfsrt_type(): void
    {
        Storage::fake();
        Queue::fake();

        Http::fake([
            'example.com/*' => Http::response('protobuf-binary-data', 200),
        ]);

        (new DispatchAgency($this->makeAgency('new-gtfsrt'), forceRefresh: true))->handle();

        Storage::assertExists('realtime/test-agency');
        Queue::assertPushedOn('realtime-process', NewGtfsRtHandler::class);
    }

    public function test_it_overwrites_existing_feed_file_without_leaving_temp_files(): void
    {
        Storage::fake();
        Queue::fake();
        Storage::put('realtime/test-agency', 'old-feed-data');

        Http::fake([
            'example.com/*' => Http::response('new-protobuf-data', 200),
        ]);

        (new DispatchAgency($this->makeAgency('new-gtfsrt'), forceRefresh: true))->handle();

        $this->assertSame('new-protobuf-data', Storage::get('realtime/test-agency'));
        $this->assertSame(['realtime/test-agency'], Storage::files('realtime'));
    }

    public function test_it_builds_sto_hash_url_without_mutating_agency_and_exits_when_key_missing(): void
    {
        Storage::fake();
        Queue::fake();

        Http::fake([
            'sto.example.com/*' => Http::response('sto-protobuf-data', 200),
        ]);

        $missingKeyAgency = new Agency([
            'id' => 2,
            'slug' => 'sto',
            'cron_schedule' => '* * * * *',
            'refresh_is_active' => true,
            'realtime_url' => 'https://sto.example.com/feed',
            'realtime_type' => 'new-gtfsrt',
            'headers' => [],
        ]);

        (new DispatchAgency($missingKeyAgency, forceRefresh: true))->handle();

        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $validStoAgency = new Agency([
            'id' => 2,
            'slug' => 'sto',
            'cron_schedule' => '* * * * *',
            'refresh_is_active' => true,
            'realtime_url' => 'https://sto.example.com/feed',
            'realtime_type' => 'new-gtfsrt',
            'headers' => ['sto_private' => 'secret-key'],
        ]);

        (new DispatchAgency($validStoAgency, forceRefresh: true))->handle();

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://sto.example.com/feed?hash='));
        $this->assertSame('https://sto.example.com/feed', $validStoAgency->realtime_url);
        $this->assertSame(['sto_private' => 'secret-key'], $validStoAgency->headers);
        Queue::assertPushedOn('realtime-process', NewGtfsRtHandler::class);
    }
}
