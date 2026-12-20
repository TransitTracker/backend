<?php

namespace App\Actions\Notifications;

use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class SendAdminSlackNotification
{
    public function execute(BaseNotification $notification): void
    {
        $webhookUrl = config('transittracker.slack_webhook_url');

        if (blank($webhookUrl)) {
            Log::error('Skipped admin Slack notification because SLACK_WEBHOOK_URL is not configured.', [
                'notification' => $notification::class,
            ]);

            return;
        }

        Notification::route('slack', $webhookUrl)->notify($notification);
    }
}
