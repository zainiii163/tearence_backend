<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MarketplaceHoldResource\Pages;
use App\Models\MarketplaceHold;
use App\Services\MarketplaceHoldService;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Held seller payments and buyer problem reports: admin can release to the seller or refund the buyer. */
class MarketplaceHoldResource extends Resource
{
    protected static ?string $model = MarketplaceHold::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationGroup = 'Templates';

    protected static ?string $navigationLabel = 'Held payments';

    protected static ?string $modelLabel = 'Held payment';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')->sortable(),
                Tables\Columns\TextColumn::make('title')->searchable(),
                Tables\Columns\TextColumn::make('source_type')->label('Type'),
                Tables\Columns\TextColumn::make('seller_amount')->money('USD'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn (string $state) => match ($state) {
                        'held' => 'warning', 'disputed' => 'danger', 'released' => 'success', default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('release_at')->dateTime()->label('Auto-release'),
                Tables\Columns\TextColumn::make('dispute_reason')->limit(60)->tooltip(fn ($record) => $record->dispute_reason),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'held' => 'Held', 'disputed' => 'Disputed', 'released' => 'Released', 'refunded' => 'Refunded',
                ]),
            ])
            ->actions([
                Tables\Actions\Action::make('release')
                    ->label('Pay seller')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (MarketplaceHold $r) => in_array($r->status, ['held', 'disputed'], true))
                    ->action(function (MarketplaceHold $r) {
                        app(MarketplaceHoldService::class)->release($r);
                        Notification::make()->title('Seller paid')->success()->send();
                    }),
                Tables\Actions\Action::make('refund')
                    ->label('Refund buyer')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The seller will not be paid. Send the buyer\'s money back from the payment provider.')
                    ->visible(fn (MarketplaceHold $r) => in_array($r->status, ['held', 'disputed'], true))
                    ->action(function (MarketplaceHold $r) {
                        app(MarketplaceHoldService::class)->refund($r);
                        Notification::make()->title('Marked as refunded')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListMarketplaceHolds::route('/')];
    }
}
