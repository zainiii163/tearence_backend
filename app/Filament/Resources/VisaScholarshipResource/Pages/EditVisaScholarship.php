<?php

namespace App\Filament\Resources\VisaScholarshipResource\Pages;

use App\Filament\Resources\VisaScholarshipResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditVisaScholarship extends EditRecord
{
    protected static string $resource = VisaScholarshipResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
