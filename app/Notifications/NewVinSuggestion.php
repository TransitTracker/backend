<?php

namespace App\Notifications;

use App\Models\Vin\Suggestion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\SlackAttachment;
use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Notifications\Notification;

class NewVinSuggestion extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Suggestion $suggestion) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['slack'];
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)
            ->info()
            ->content("New VIN suggestion for {$this->suggestion->vin}")
            ->attachment(function (SlackAttachment $attachment): void {
                $attachment->action('View suggestion', route('vin.show', ['vin' => $this->suggestion->vin]));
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
