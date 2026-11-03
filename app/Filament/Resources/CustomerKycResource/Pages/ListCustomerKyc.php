<?php

namespace App\Filament\Resources\CustomerKycResource\Pages;

use App\Filament\Resources\CustomerKycResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomerKyc extends ListRecords
{
    protected static string $resource = CustomerKycResource::class;
}
