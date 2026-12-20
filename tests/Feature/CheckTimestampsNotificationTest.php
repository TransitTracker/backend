<?php

namespace Tests\Feature;

use App\Jobs\RealtimeData\CheckTimestamps;
use App\Models\Agency;
use App\Models\FailedJob;
use App\Notifications\RealtimeDataExpired;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckTimestampsNotificationTest extends TestCase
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
            $table->string('cron_schedule')->nullable();
            $table->unsignedBigInteger('timestamp')->nullable();
            $table->text('headers')->nullable();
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_notifies_on_demand_when_active_agency_timestamp_is_stale(): void
    {
        Notification::fake();
        $now = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($now);

        $agency = Agency::create([
            'slug' => 'stale-agency',
            'short_name' => 'STALE',
            'cron_schedule' => '* * * * *',
            'timestamp' => $now->copy()->subMinutes(10)->getTimestamp(),
        ]);

        (new CheckTimestamps)->handle();

        $incident = FailedJob::firstWhere([
            'name' => CheckTimestamps::class,
            'agency_id' => $agency->id,
            'exception' => 'expiredRealtimeData',
        ]);

        $this->assertNotNull($incident);
        $this->assertTrue($incident->snooze->equalTo($now->copy()->addHour()));

        Notification::assertSentOnDemand(
            RealtimeDataExpired::class,
            function (RealtimeDataExpired $notification, array $channels, AnonymousNotifiable $notifiable) use ($agency, $incident): bool {
                $this->assertInstanceOf(ShouldQueue::class, $notification);
                $this->assertSame(['slack'], $channels);
                $this->assertSame(['slack' => 'notifications'], $notification->viaQueues());
                $this->assertSame(self::WEBHOOK_URL, $notifiable->routes['slack']);
                $this->assertTrue($notification->agency->is($agency));
                $this->assertTrue($notification->failedJob->is($incident));

                $message = $notification->toSlack($notifiable);
                $this->assertStringContainsString('STALE', $message->content);
                $actionTexts = collect($message->attachments[0]->actions)->pluck('text')->all();
                $this->assertContains('Open Horizon', $actionTexts);
                $this->assertContains('Snooze 3 hours', $actionTexts);
                $this->assertContains('Snooze 24 hours', $actionTexts);

                return true;
            },
        );
    }

    public function test_it_treats_null_or_zero_timestamps_as_stale_without_crashing(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 12, 0, 0));

        Agency::create([
            'slug' => 'null-agency',
            'short_name' => 'NULLA',
            'cron_schedule' => '* * * * *',
            'timestamp' => null,
        ]);

        Agency::create([
            'slug' => 'zero-agency',
            'short_name' => 'ZEROA',
            'cron_schedule' => '* * * * *',
            'timestamp' => 0,
        ]);

        (new CheckTimestamps)->handle();

        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 2);
        Notification::assertSentOnDemand(
            RealtimeDataExpired::class,
            function (RealtimeDataExpired $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                $message = $notification->toSlack($notifiable);

                return str_contains($message->content, 'never been updated');
            },
        );
    }

    public function test_cooldown_does_not_roll_forward_and_renotifies_after_one_hour(): void
    {
        Notification::fake();
        $start = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($start);

        $agency = Agency::create([
            'slug' => 'rolling-test',
            'short_name' => 'ROLL',
            'cron_schedule' => '* * * * *',
            'timestamp' => $start->copy()->subMinutes(10)->getTimestamp(),
        ]);

        (new CheckTimestamps)->handle();
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        $expectedInitialSnooze = $start->copy()->addHour();

        foreach ([3, 15, 45] as $minutes) {
            Carbon::setTestNow($start->copy()->addMinutes($minutes));
            (new CheckTimestamps)->handle();

            $incident = FailedJob::firstWhere('agency_id', $agency->id);
            $this->assertTrue(
                $incident->snooze->equalTo($expectedInitialSnooze),
                "Snooze was unexpectedly extended at +{$minutes}m."
            );
        }

        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        Carbon::setTestNow($start->copy()->addMinutes(61));
        (new CheckTimestamps)->handle();

        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 2);
        $this->assertTrue(
            FailedJob::firstWhere('agency_id', $agency->id)
                ->snooze
                ->equalTo($start->copy()->addMinutes(121))
        );
    }

    public function test_it_respects_manual_snooze_window(): void
    {
        Notification::fake();
        $start = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($start);

        $agency = Agency::create([
            'slug' => 'manual-snooze',
            'short_name' => 'SNOOZ',
            'cron_schedule' => '* * * * *',
            'timestamp' => $start->copy()->subMinutes(10)->getTimestamp(),
        ]);

        (new CheckTimestamps)->handle();
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        $incident = FailedJob::firstWhere('agency_id', $agency->id);
        $incident->update(['snooze' => $start->copy()->addHours(3)]);

        Carbon::setTestNow($start->copy()->addHours(2));
        (new CheckTimestamps)->handle();
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        Carbon::setTestNow($start->copy()->addHours(3)->addMinute());
        (new CheckTimestamps)->handle();
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 2);
    }

    public function test_it_respects_agency_cron_schedule(): void
    {
        Notification::fake();

        // Daytime-only agency at 02:00 with timestamp from 22:59 should NOT be stale
        $overnight = Carbon::create(2026, 6, 2, 2, 0, 0);
        Carbon::setTestNow($overnight);

        Agency::create([
            'slug' => 'daytime-agency',
            'short_name' => 'DAY',
            'cron_schedule' => '* 6-22 * * *',
            'timestamp' => Carbon::create(2026, 6, 1, 22, 59, 0)->getTimestamp(),
        ]);

        // Every-10-minute agency checked at 02:08 with timestamp from 02:00 should NOT be stale
        Agency::create([
            'slug' => 'ten-min-agency',
            'short_name' => 'TEN',
            'cron_schedule' => '*/10 * * * *',
            'timestamp' => Carbon::create(2026, 6, 2, 2, 0, 0)->getTimestamp(),
        ]);

        Carbon::setTestNow(Carbon::create(2026, 6, 2, 2, 8, 0));
        (new CheckTimestamps)->handle();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('failed_jobs_histories', 0);
    }

    public function test_it_deletes_incident_without_sending_recovery_notification_when_fresh_again(): void
    {
        Notification::fake();
        $start = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($start);

        $agency = Agency::create([
            'slug' => 'recover-agency',
            'short_name' => 'REC',
            'cron_schedule' => '* * * * *',
            'timestamp' => $start->copy()->subMinutes(10)->getTimestamp(),
        ]);

        (new CheckTimestamps)->handle();
        $this->assertDatabaseCount('failed_jobs_histories', 1);
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        $recoveredAt = $start->copy()->addMinutes(20);
        Carbon::setTestNow($recoveredAt);
        Agency::withoutEvents(function () use ($agency, $recoveredAt): void {
            $agency->update(['timestamp' => $recoveredAt->getTimestamp()]);
        });

        (new CheckTimestamps)->handle();

        $this->assertDatabaseCount('failed_jobs_histories', 0);
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 1);

        // Subsequent outage notifies immediately since incident was cleared
        $newOutageAt = $recoveredAt->copy()->addMinutes(15);
        Carbon::setTestNow($newOutageAt);
        (new CheckTimestamps)->handle();

        $this->assertDatabaseCount('failed_jobs_histories', 1);
        Notification::assertSentOnDemandTimes(RealtimeDataExpired::class, 2);
    }

    public function test_it_skips_gracefully_when_slack_webhook_url_is_blank(): void
    {
        Notification::fake();
        Log::spy();
        Config::set('transittracker.slack_webhook_url', '');
        $now = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($now);

        Agency::create([
            'slug' => 'no-webhook',
            'short_name' => 'NOWEB',
            'cron_schedule' => '* * * * *',
            'timestamp' => $now->copy()->subMinutes(10)->getTimestamp(),
        ]);

        (new CheckTimestamps)->handle();

        Notification::assertNothingSent();
        Log::shouldHaveReceived('error')->once();
    }
}
