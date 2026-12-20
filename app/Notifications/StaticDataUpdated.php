<?php

namespace App\Notifications;

use App\Models\Agency;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\SlackAttachment;
use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Notifications\Notification;

class StaticDataUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Agency $agency) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['slack'];
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        $agency = $this->agency->loadCount(['routes', 'services', 'trips', 'shapes', 'stops', 'stopTimes']);

        return (new SlackMessage)
            ->success()
            ->from('DownloadStatic')
            ->content("Successfully updated static GTFS data of *{$this->agency->short_name}*")
            ->attachment(function (SlackAttachment $attachment) use ($agency): void {
                $attachment->fields([
                    'Routes' => $agency->routes_count,
                    'Services' => $agency->services_count,
                    'Trips' => $agency->trips_count,
                    'Shapes' => $agency->shapes_count,
                    'Stops' => $agency->stops_count,
                    'StopTimes' => $agency->stop_times_count,
                ]);
            });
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
