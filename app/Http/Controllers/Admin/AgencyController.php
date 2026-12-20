<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;

class AgencyController extends Controller
{
    public function update(Agency $agency): RedirectResponse
    {
        Artisan::call('static:update', [
            'agency' => $agency->slug,
        ]);

        return redirect()
            ->route('filament.admin.pages.dashboard')
            ->with('status', "Static GTFS update for {$agency->short_name} launched!");
    }
}
