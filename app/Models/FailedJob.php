<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use URL;

class FailedJob extends Model
{
    use Prunable;

    protected $table = 'failed_jobs_histories';

    protected $guarded = [];

    protected $casts = [
        'snooze' => 'datetime',
    ];

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<=', now()->subMonth());
    }

    public function signedSnoozeUrl(int $hours): string
    {
        return URL::temporarySignedRoute('internal.failed-jobs.snooze', now()->addHours(24), [
            'failedJob' => $this,
            'hours' => $hours,
        ]);
    }
}
