<?php

namespace App\Filament\Resources;

use App\Models\HelpMessage;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class HelpMessageResource extends Resource
{
    protected static ?string $model = HelpMessage::class;

    protected static ?string $navigationLabel = 'Suggestions & Queries';

    protected static ?string $navigationGroup = 'User Management';

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    public static function canViewAny(): bool
    {
        return (bool) auth('admin-web')->user()?->is_super_admin;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) HelpMessage::where('status', 'new')->count();
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('subject')->searchable()->wrap(),
            Tables\Columns\TextColumn::make('type')->badge(),
            Tables\Columns\TextColumn::make('customer.email')->label('From')->searchable(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ])->filters([Tables\Filters\SelectFilter::make('status')->options(['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved'])])
            ->actions([Tables\Actions\Action::make('read')->label('Read message')->modalSubmitAction(false)->form([
                Forms\Components\Textarea::make('message')->disabled()->rows(10),
            ])->fillForm(fn (HelpMessage $record) => ['message' => $record->message]),
                Tables\Actions\Action::make('status')->label('Update status')->form([
                    Forms\Components\Select::make('status')->required()->options(['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved']),
                ])->fillForm(fn (HelpMessage $record) => ['status' => $record->status])->action(fn (HelpMessage $record, array $data) => $record->update($data))])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => HelpMessageResource\Pages\ListHelpMessages::route('/')];
    }
}
