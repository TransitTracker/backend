<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\FailedJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminNotificationRoutesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'transittracker.domain.filament' => null,
        ]);

        Schema::create('agencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('Test Agency');
            $table->string('short_name')->default('TEST');
            $table->string('slug')->unique();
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

    public function test_signed_snooze_url_updates_snooze_and_redirects_to_filament_dashboard(): void
    {
        $now = Carbon::create(2026, 6, 1, 12, 0, 0);
        Carbon::setTestNow($now);

        $agency = Agency::create(['slug' => 'snooze-agency', 'short_name' => 'SNZ']);

        $failedJob = FailedJob::create([
            'name' => 'App\\Jobs\\RealtimeData\\CheckTimestamps',
            'agency_id' => $agency->id,
            'exception' => 'expiredRealtimeData',
            'snooze' => $now->copy()->addHour(),
        ]);

        $response = $this->get($failedJob->signedSnoozeUrl(3));

        $response->assertRedirect(route('filament.admin.pages.dashboard'));
        $this->assertTrue($failedJob->fresh()->snooze->equalTo($now->copy()->addHours(3)));
    }

    public function test_unsigned_snooze_url_is_forbidden(): void
    {
        $agency = Agency::create(['slug' => 'unsigned-agency', 'short_name' => 'UNS']);

        $failedJob = FailedJob::create([
            'name' => 'App\\Jobs\\RealtimeData\\CheckTimestamps',
            'agency_id' => $agency->id,
            'exception' => 'expiredRealtimeData',
            'snooze' => now()->addHour(),
        ]);

        $response = $this->get("/ext/internal/failed-job/{$failedJob->id}/snooze/3");

        $response->assertForbidden();
    }
}
