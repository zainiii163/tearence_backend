<?php

namespace App\Filament\Resources\AdvertiserLeadResource\Pages;

use App\Filament\Resources\AdvertiserLeadResource;
use App\Models\AdvertiserLead;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditAdvertiserLead extends EditRecord
{
    protected static string $resource = AdvertiserLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (isset($data['lead_score'])) {
            $data['intent_band'] = AdvertiserLead::intentBandFromScore((int) $data['lead_score']);
        }

        return $data;
    }
}
