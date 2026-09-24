<?php

namespace App\Filament\Resources\AdvertiserLeadResource\Pages;

use App\Filament\Resources\AdvertiserLeadResource;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewAdvertiserLead extends ViewRecord
{
    protected static string $resource = AdvertiserLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Lead')->schema([
                Infolists\Components\TextEntry::make('name'),
                Infolists\Components\TextEntry::make('email')->copyable(),
                Infolists\Components\TextEntry::make('phone'),
                Infolists\Components\TextEntry::make('business_name'),
                Infolists\Components\TextEntry::make('industry'),
                Infolists\Components\TextEntry::make('target_audience'),
                Infolists\Components\TextEntry::make('location'),
                Infolists\Components\TextEntry::make('budget_band'),
                Infolists\Components\TextEntry::make('goals'),
                Infolists\Components\TextEntry::make('timeline'),
                Infolists\Components\TextEntry::make('lead_score'),
                Infolists\Components\TextEntry::make('intent_band')->badge(),
                Infolists\Components\TextEntry::make('stage')->badge(),
                Infolists\Components\TextEntry::make('next_action')->columnSpanFull(),
                Infolists\Components\TextEntry::make('ai_summary')->columnSpanFull()->markdown(),
                Infolists\Components\TextEntry::make('source_page')->columnSpanFull(),
            ])->columns(3),

            Infolists\Components\Section::make('Recommended packages')->schema([
                Infolists\Components\RepeatableEntry::make('recommended_packages')
                    ->schema([
                        Infolists\Components\TextEntry::make('name'),
                        Infolists\Components\TextEntry::make('price_usd')->money('usd'),
                        Infolists\Components\TextEntry::make('duration_days')->suffix(' days'),
                        Infolists\Components\TextEntry::make('cta_url'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]),

            Infolists\Components\Section::make('Conversation transcript')->schema([
                Infolists\Components\ViewEntry::make('transcript')
                    ->view('filament.advertiser-lead-transcript')
                    ->columnSpanFull(),
            ]),
        ]);
    }
}
