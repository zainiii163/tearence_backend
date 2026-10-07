<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AffiliateMembershipResource\Pages;
use App\Models\AffiliateMembership;
use App\Services\AffiliateMembershipService;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Promoters who joined the affiliate programme from their dashboard; WWA verifies and approves them.
 */
class AffiliateMembershipResource extends Resource
{
    protected static ?string $model = AffiliateMembership::class;

    protected static ?string $navigationLabel = 'Affiliate members';

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Affiliates Hub';

    protected static ?int $navigationSort = 3;

    public static function getNavigationBadge(): ?string
    {
        $pending = AffiliateMembership::where('status', AffiliateMembership::STATUS_PENDING)->count();

        return $pending ? (string) $pending : null;
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Promoter')
                ->schema([
                    Infolists\Components\TextEntry::make('customer.name')->label('Name'),
                    Infolists\Components\TextEntry::make('customer.email')->label('Email'),
                    Infolists\Components\TextEntry::make('status')->badge(),
                    Infolists\Components\TextEntry::make('country')->placeholder('—'),
                    Infolists\Components\TextEntry::make('estimated_monthly_audience')->label('Monthly audience')->numeric()->placeholder('—'),
                    Infolists\Components\TextEntry::make('website_url')->label('Website')->url(fn ($state) => $state, true)->placeholder('—'),
                    Infolists\Components\TextEntry::make('submitted_at')->dateTime(),
                    Infolists\Components\TextEntry::make('rejection_reason')->placeholder('—'),
                ])
                ->columns(2),
            Infolists\Components\Section::make('Where they will promote')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('social_media_links')
                        ->label('Social media pages, groups & channels')
                        ->schema([
                            Infolists\Components\TextEntry::make('platform'),
                            Infolists\Components\TextEntry::make('url')->url(fn ($state) => $state, true),
                            Infolists\Components\TextEntry::make('followers')->numeric()->placeholder('—'),
                        ])
                        ->columns(3),
                    Infolists\Components\TextEntry::make('promotion_methods')->badge()->placeholder('—'),
                    Infolists\Components\TextEntry::make('audience_description')->label('About their audience')->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('customer.name')->label('Promoter')->searchable(['first_name', 'last_name']),
                Tables\Columns\TextColumn::make('customer.email')->label('Email')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        'rejected', 'suspended' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('social_media_links')
                    ->label('Social pages')
                    ->formatStateUsing(fn ($state, AffiliateMembership $record) => count($record->social_media_links ?? [])),
                Tables\Columns\TextColumn::make('estimated_monthly_audience')->label('Audience')->numeric()->toggleable(),
                Tables\Columns\TextColumn::make('submitted_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('reviewed_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'pending' => 'Pending',
                    'approved' => 'Approved',
                    'rejected' => 'Rejected',
                    'suspended' => 'Suspended',
                ]),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Review'),
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateMembership $record) => $record->status !== AffiliateMembership::STATUS_APPROVED)
                    ->action(function (AffiliateMembership $record) {
                        app(AffiliateMembershipService::class)->approve($record, auth()->id());
                        Notification::make()->title('Affiliate approved')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason (shown to the promoter)')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->visible(fn (AffiliateMembership $record) => $record->status === AffiliateMembership::STATUS_PENDING)
                    ->action(function (AffiliateMembership $record, array $data) {
                        app(AffiliateMembershipService::class)->reject($record, $data['reason'] ?? null, auth()->id());
                        Notification::make()->title('Affiliate rejected')->success()->send();
                    }),
                Tables\Actions\Action::make('suspend')
                    ->label('Suspend')
                    ->icon('heroicon-o-no-symbol')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateMembership $record) => $record->status === AffiliateMembership::STATUS_APPROVED)
                    ->action(fn (AffiliateMembership $record) => $record->update([
                        'status' => AffiliateMembership::STATUS_SUSPENDED,
                        'reviewed_by' => auth()->id(),
                        'reviewed_at' => now(),
                    ])),
            ])
            ->defaultSort('submitted_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAffiliateMemberships::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
