<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FailedJob;
use Illuminate\Http\RedirectResponse;

class FailedJobController extends Controller
{
    public function snooze(FailedJob $failedJob, int $hours): RedirectResponse
    {
        $failedJob->snooze = now()->addHours(max(1, $hours));
        $failedJob->save();

        return redirect()->route('filament.admin.pages.dashboard');
    }
}
