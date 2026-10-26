<?php

namespace App\Filament\Resources\VisaScholarshipResource\Pages;

use App\Filament\Resources\VisaScholarshipResource;
use Filament\Resources\Pages\CreateRecord;

class CreateVisaScholarship extends CreateRecord
{
    protected static string $resource = VisaScholarshipResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + [
            'posted_by_admin' => true,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ];
    }
}
