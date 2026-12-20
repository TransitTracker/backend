<?php

namespace App\Notifications;

use App\Models\Agency;
use App\Models\FailedJob;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\SlackAttachment;
use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Notifications\Notification;

class RealtimeDataExpired extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Agency $agency, public FailedJob $failedJob) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['slack'];
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        if ($this->agency->timestamp && $this->agency->timestamp > 0) {
            $timeSince = Carbon::createFromTimestamp($this->agency->timestamp)->diffForHumans();
            $content = "The realtime data for {$this->agency->short_name} has expired ({$timeSince}).";
        } else {
            $content = "The realtime data for {$this->agency->short_name} has never been updated.";
        }

        return (new SlackMessage)
            ->warning()
            ->content($content)
            ->attachment(function (SlackAttachment $attachment): void {
                $attachment->action('Open Horizon', route('horizon.index'));
                $attachment->action('Snooze 3 hours', $this->failedJob->signedSnoozeUrl(3));
                $attachment->action('Snooze 24 hours', $this->failedJob->signedSnoozeUrl(24));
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
