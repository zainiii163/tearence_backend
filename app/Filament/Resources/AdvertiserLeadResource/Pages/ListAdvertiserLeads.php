<?php

namespace App\Filament\Resources\AdvertiserLeadResource\Pages;

use App\Filament\Resources\AdvertiserLeadResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAdvertiserLeads extends ListRecords
{
    protected static string $resource = AdvertiserLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
