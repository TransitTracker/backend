<?php

namespace App\Filament\Resources\Agencies\Pages;

use App\Filament\Resources\Agencies\AgencyResource;
use App\Jobs\SyncIconToMapbox;
use App\Models\Agency;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListAgencies extends ListRecords
{
    protected static string $resource = AgencyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('syncIconsToMapbox')
                    ->label('Sync icons to Mapbox')
                    ->icon('gmdi-sync')
                    ->requiresConfirmation()
                    ->modalDescription('This will sync Mapbox icons for all non-archived agencies using their possible vehicle types.')
                    ->action(function (): void {
                        $agencies = Agency::query()
                            ->where('is_archived', false)
                            ->get();

                        if ($agencies->isEmpty()) {
                            Notification::make()
                                ->title('No agencies to sync')
                                ->body('No non-archived agencies were found.')
                                ->warning()
                                ->send();

                            return;
                        }

                        $jobsCount = SyncIconToMapbox::dispatchInBatches($agencies);
                        $iconsCount = $agencies->sum(fn (Agency $agency): int => count($agency->vehicle_types_enum));

                        Notification::make()
                            ->title('Synchronisation will start soon')
                            ->body("Queued {$jobsCount} job(s) for {$agencies->count()} agencies ({$iconsCount} icons).")
                            ->success()
                            ->send();
                    }),
            ])
                ->label('Tools')
                ->icon('gmdi-build')
                ->button()
                ->color('gray'),
            CreateAction::make(),
        ];
    }
}
