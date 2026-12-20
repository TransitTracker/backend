<?php

namespace Tests\Feature;

use App\Actions\RealtimeData\CheckStaticGtfsFreshness;
use App\Jobs\RealtimeData\NewGtfsRtHandler;
use App\Models\Agency;
use App\Models\FailedJob;
use App\Models\Gtfs\Trip;
use App\Notifications\StaticGtfsExpired;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StaticGtfsExpirationNotificationTest extends TestCase
{
    private const WEBHOOK_URL = 'https://hooks.slack.test/services/test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'transittracker.slack_webhook_url' => self::WEBHOOK_URL,
        ]);

        Schema::create('agencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('Test Agency');
            $table->string('short_name')->default('TEST');
            $table->string('slug')->unique();
            $table->boolean('is_active')->default(true);
            $table->boolean('refresh_is_active')->default(true);
            $table->unsignedBigInteger('timestamp')->nullable();
            $table->text('headers')->nullable();
            $table->timestamps();
        });

        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('gtfs_trip_id');
            $table->string('gtfs_route_id')->nullable();
            $table->timestamps();
        });

        Schema::create('failed_jobs_histories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('agency_id')->nullable();
            $table->string('exception');
            $table->dateTime('snooze')->nullable();
            $table->timestamps();
        });

        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('vehicle_id');
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'vehicle_id']);
        });

        Schema::create('stats', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
            $table->json('data');
            $table->timestamps();
        });

        Schema::create('links', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        Schema::create('agency_link', function (Blueprint $table): void {
            $table->unsignedInteger('agency_id');
            $table->unsignedInteger('link_id');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_sends_static_gtfs_expired_when_more_than_half_of_trips_are_missing(): void
    {
        Notification::fake();
        $now = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($now);

        $agency = Agency::create([
            'slug' => 'expired-static',
            'short_name' => 'EXP',
        ]);

        Trip::create(['agency_id' => $agency->id, 'gtfs_trip_id' => 'TRIP-1', 'gtfs_route_id' => 'R1']);

        (new CheckStaticGtfsFreshness)->execute($agency, ['TRIP-1', 'TRIP-2', 'TRIP-3']);

        Notification::assertSentOnDemand(
            StaticGtfsExpired::class,
            function (StaticGtfsExpired $notification, array $channels, AnonymousNotifiable $notifiable) use ($agency): bool {
                $this->assertInstanceOf(ShouldQueue::class, $notification);
                $this->assertSame(['slack'], $channels);
                $this->assertSame(['slack' => 'notifications'], $notification->viaQueues());
                $this->assertSame(self::WEBHOOK_URL, $notifiable->routes['slack']);
                $this->assertTrue($notification->agency->is($agency));
                $this->assertSame(2, $notification->missingTripsCount);
                $this->assertSame(3, $notification->totalTripsCount);

                $message = $notification->toSlack($notifiable);
                $this->assertStringContainsString('2/3', $message->content);
                $actionTexts = collect($message->attachments[0]->actions)->pluck('text')->all();
                $this->assertContains('Update static data', $actionTexts);
                $this->assertContains('Snooze 24 hours', $actionTexts);
                $this->assertContains('Snooze 7 days', $actionTexts);

                return true;
            },
        );
    }

    public function test_it_does_not_alert_when_half_or_fewer_trips_are_missing_or_empty(): void
    {
        Notification::fake();

        $agency = Agency::create([
            'slug' => 'healthy-static',
            'short_name' => 'OK',
        ]);

        Trip::create(['agency_id' => $agency->id, 'gtfs_trip_id' => 'TRIP-1', 'gtfs_route_id' => 'R1']);

        $checker = new CheckStaticGtfsFreshness;
        $checker->execute($agency, []);
        $checker->execute($agency, ['TRIP-1', 'TRIP-2']);
        $checker->execute($agency, ['TRIP-1']);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('failed_jobs_histories', 0);
    }

    public function test_cooldown_is_24_hours_non_rolling_and_clears_incident_on_recovery(): void
    {
        Notification::fake();
        $start = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($start);

        $agency = Agency::create([
            'slug' => 'static-lifecycle',
            'short_name' => 'LIFE',
        ]);

        $checker = new CheckStaticGtfsFreshness;
        $checker->execute($agency, ['MISSING-1', 'MISSING-2']);
        Notification::assertSentOnDemandTimes(StaticGtfsExpired::class, 1);

        $expectedSnooze = $start->copy()->addDay();

        Carbon::setTestNow($start->copy()->addHours(6));
        $checker->execute($agency, ['MISSING-1', 'MISSING-2']);
        Notification::assertSentOnDemandTimes(StaticGtfsExpired::class, 1);
        $this->assertTrue(FailedJob::firstWhere('agency_id', $agency->id)->snooze->equalTo($expectedSnooze));

        Carbon::setTestNow($start->copy()->addHours(25));
        $checker->execute($agency, ['MISSING-1', 'MISSING-2']);
        Notification::assertSentOnDemandTimes(StaticGtfsExpired::class, 2);

        Trip::create(['agency_id' => $agency->id, 'gtfs_trip_id' => 'MISSING-1', 'gtfs_route_id' => 'R1']);
        Trip::create(['agency_id' => $agency->id, 'gtfs_trip_id' => 'MISSING-2', 'gtfs_route_id' => 'R1']);

        Carbon::setTestNow($start->copy()->addHours(26));
        $checker->execute($agency, ['MISSING-1', 'MISSING-2']);

        $this->assertDatabaseCount('failed_jobs_histories', 0);
        Notification::assertSentOnDemandTimes(StaticGtfsExpired::class, 2);
    }

    public function test_new_gtfs_rt_handler_triggers_static_expiration_for_unmatched_trips(): void
    {
        Notification::fake();
        Storage::fake();
        Storage::put('realtime/rt-agency', 'valid-feed');
        Config::set('transittracker.print_gtfs_rt_bin', '/usr/local/bin/print-gtfs-rt');

        $now = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($now);

        $agency = Agency::create([
            'slug' => 'rt-agency',
            'short_name' => 'RTA',
            'timestamp' => $now->getTimestamp(),
        ]);

        Process::fake([
            '*' => Process::result(
                output: json_encode([
                    'header' => ['timestamp' => ['low' => $now->getTimestamp()]],
                    'entity' => [
                        [
                            'vehicle' => [
                                'trip' => ['trip_id' => 'UNKNOWN-1', 'route_id' => '10'],
                                'vehicle' => ['id' => 'V1'],
                                'position' => ['latitude' => 45.5, 'longitude' => -73.5],
                                'timestamp' => ['low' => $now->getTimestamp()],
                            ],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                exitCode: 0,
            ),
        ]);

        // Avoid failing on missing Vehicle/Position columns in minimal SQLite schema by checking handler directly with no new vehicle insert error
        Agency::withoutEvents(function () use ($agency, $now): void {
            app()->call([new NewGtfsRtHandler($agency, $now->getTimestamp()), 'handle']);
        });

        Notification::assertSentOnDemand(StaticGtfsExpired::class);
    }
}
