<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AdvertiserLeadResource\Pages;
use App\Models\AdvertiserLead;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AdvertiserLeadResource extends Resource
{
    protected static ?string $model = AdvertiserLead::class;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationLabel = 'Advertiser Leads';

    protected static ?string $navigationGroup = 'Marketing & Ads';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'Advertiser Lead';

    protected static ?string $pluralModelLabel = 'Advertiser Leads';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Contact')->schema([
                Forms\Components\TextInput::make('name')->maxLength(120),
                Forms\Components\TextInput::make('email')->email()->maxLength(190),
                Forms\Components\TextInput::make('phone')->maxLength(50),
                Forms\Components\Toggle::make('marketing_consent')->disabled(),
                Forms\Components\Toggle::make('unsubscribed'),
            ])->columns(2),

            Forms\Components\Section::make('Qualification')->schema([
                Forms\Components\TextInput::make('business_name')->maxLength(255),
                Forms\Components\TextInput::make('industry')->maxLength(255),
                Forms\Components\TextInput::make('target_audience')->maxLength(255),
                Forms\Components\TextInput::make('location')->maxLength(255),
                Forms\Components\TextInput::make('budget_band')->maxLength(100),
                Forms\Components\TextInput::make('goals')->maxLength(255),
                Forms\Components\TextInput::make('timeline')->maxLength(100),
            ])->columns(2),

            Forms\Components\Section::make('Pipeline')->schema([
                Forms\Components\TextInput::make('lead_score')->numeric()->minValue(0)->maxValue(100),
                Forms\Components\Select::make('intent_band')->options([
                    'cold' => 'Cold',
                    'warm' => 'Warm',
                    'hot' => 'Hot',
                ]),
                Forms\Components\Select::make('stage')->options([
                    'new' => 'New',
                    'qualifying' => 'Qualifying',
                    'qualified' => 'Qualified',
                    'nurturing' => 'Nurturing',
                    'converted' => 'Converted',
                    'lost' => 'Lost',
                ]),
                Forms\Components\TextInput::make('next_action')->maxLength(255)->columnSpanFull(),
                Forms\Components\Textarea::make('ai_summary')->rows(4)->columnSpanFull(),
                Forms\Components\TextInput::make('source_page')->maxLength(500)->columnSpanFull(),
            ])->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('name')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('email')->searchable()->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('business_name')->label('Business')->searchable()->limit(30)->placeholder('—'),
                Tables\Columns\TextColumn::make('budget_band')->label('Budget')->toggleable(),
                Tables\Columns\TextColumn::make('lead_score')->label('Score')->sortable()->alignCenter(),
                Tables\Columns\BadgeColumn::make('intent_band')
                    ->label('Intent')
                    ->colors([
                        'danger' => 'hot',
                        'warning' => 'warm',
                        'gray' => 'cold',
                    ]),
                Tables\Columns\BadgeColumn::make('stage')
                    ->colors([
                        'gray' => 'new',
                        'info' => 'qualifying',
                        'primary' => 'qualified',
                        'warning' => 'nurturing',
                        'success' => 'converted',
                        'danger' => 'lost',
                    ]),
                Tables\Columns\TextColumn::make('next_action')->limit(40)->toggleable(),
                Tables\Columns\TextColumn::make('source_page')->limit(30)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')->dateTime('M j, Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('intent_band')->options([
                    'hot' => 'Hot',
                    'warm' => 'Warm',
                    'cold' => 'Cold',
                ]),
                Tables\Filters\SelectFilter::make('stage')->options([
                    'new' => 'New',
                    'qualifying' => 'Qualifying',
                    'qualified' => 'Qualified',
                    'nurturing' => 'Nurturing',
                    'converted' => 'Converted',
                    'lost' => 'Lost',
                ]),
                Tables\Filters\Filter::make('hot')
                    ->label('Hot only')
                    ->query(fn (Builder $query) => $query->where('intent_band', 'hot')),
                Tables\Filters\Filter::make('has_email')
                    ->label('Has email')
                    ->query(fn (Builder $query) => $query->whereNotNull('email')),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('mark_converted')
                    ->label('Converted')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (AdvertiserLead $record) => $record->stage !== AdvertiserLead::STAGE_CONVERTED)
                    ->action(fn (AdvertiserLead $record) => $record->update([
                        'stage' => AdvertiserLead::STAGE_CONVERTED,
                        'converted_at' => now(),
                        'next_action' => 'Converted — no further nurture',
                    ])),
                Tables\Actions\Action::make('mark_lost')
                    ->label('Lost')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (AdvertiserLead $record) => $record->stage !== AdvertiserLead::STAGE_LOST)
                    ->action(fn (AdvertiserLead $record) => $record->update([
                        'stage' => AdvertiserLead::STAGE_LOST,
                        'next_action' => 'Closed as lost',
                    ])),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAdvertiserLeads::route('/'),
            'view' => Pages\ViewAdvertiserLead::route('/{record}'),
            'edit' => Pages\EditAdvertiserLead::route('/{record}/edit'),
        ];
    }
}
