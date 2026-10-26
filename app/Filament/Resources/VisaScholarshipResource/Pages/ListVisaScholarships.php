<?php

namespace App\Filament\Resources\VisaScholarshipResource\Pages;

use App\Filament\Resources\VisaScholarshipResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListVisaScholarships extends ListRecords
{
    protected static string $resource = VisaScholarshipResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Post a link'),
        ];
    }
}
