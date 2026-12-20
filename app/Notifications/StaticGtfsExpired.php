<?php

namespace App\Notifications;

use App\Models\Agency;
use App\Models\FailedJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\SlackAttachment;
use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Notifications\Notification;

class StaticGtfsExpired extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Agency $agency,
        public FailedJob $failedJob,
        public int $missingTripsCount = 0,
        public int $totalTripsCount = 0,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['slack'];
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        if ($this->totalTripsCount > 0) {
            $content = "The static GTFS data for {$this->agency->short_name} appears expired ({$this->missingTripsCount}/{$this->totalTripsCount} active vehicle trips missing from local GTFS).";
        } else {
            $content = "The static GTFS data for {$this->agency->short_name} might be expired.";
        }

        return (new SlackMessage)
            ->warning()
            ->content($content)
            ->attachment(function (SlackAttachment $attachment): void {
                $attachment->action('Update static data', $this->agency->signedUpdateGtfsUrl());
                $attachment->action('Snooze 24 hours', $this->failedJob->signedSnoozeUrl(24));
                $attachment->action('Snooze 7 days', $this->failedJob->signedSnoozeUrl(24 * 7));
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }

    /**
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return [
            'slack' => 'notifications',
        ];
    }
}
