<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VisaScholarshipResource\Pages;
use App\Models\VisaScholarship;
use App\Services\VisaScholarshipService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Visas & Scholarships: WWA posts links here; members' posts wait here for approval.
 */
class VisaScholarshipResource extends Resource
{
    protected static ?string $model = VisaScholarship::class;

    protected static ?string $navigationLabel = 'Visas & Scholarships';

    protected static ?string $modelLabel = 'visa / scholarship';

    protected static ?string $pluralModelLabel = 'visas & scholarships';

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?string $navigationGroup = 'Marketplace';

    public static function getNavigationBadge(): ?string
    {
        $pending = VisaScholarship::where('status', VisaScholarship::STATUS_PENDING)->count();

        return $pending ? (string) $pending : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\Select::make('kind')
                    ->options(VisaScholarship::KINDS)
                    ->default('visa')
                    ->required(),
                Forms\Components\Select::make('status')
                    ->options([
                        VisaScholarship::STATUS_APPROVED => 'Approved (live)',
                        VisaScholarship::STATUS_PENDING => 'Pending review',
                        VisaScholarship::STATUS_REJECTED => 'Rejected',
                    ])
                    ->default(VisaScholarship::STATUS_APPROVED)
                    ->required(),
                Forms\Components\TextInput::make('title')->required()->maxLength(200)->columnSpanFull(),
                Forms\Components\TextInput::make('link_url')
                    ->label('Application / service website')
                    ->required()
                    ->rules(['regex:/^https?:\/\//i'])
                    ->url()
                    ->maxLength(500)
                    ->helperText('Official page where people apply or read more.')
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('country')->maxLength(100),
                Forms\Components\TextInput::make('provider')->label('Provider / organisation')->maxLength(150),
                Forms\Components\DatePicker::make('deadline'),
                Forms\Components\FileUpload::make('image')
                    ->image()
                    ->disk('public')
                    ->directory('visas-scholarships')
                    ->visibility('public')
                    ->maxSize(5120),
                Forms\Components\Textarea::make('description')->rows(6)->maxLength(10000)->columnSpanFull(),
                Forms\Components\Textarea::make('rejection_reason')
                    ->label('Reason not approved (shown to the member)')
                    ->rows(2)
                    ->visible(fn (Forms\Get $get) => $get('status') === VisaScholarship::STATUS_REJECTED)
                    ->columnSpanFull(),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')->searchable()->limit(50)->wrap(),
                Tables\Columns\TextColumn::make('kind')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => VisaScholarship::KINDS[$state] ?? $state),
                Tables\Columns\TextColumn::make('country')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        'rejected' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('customer.email')
                    ->label('Posted by')
                    ->getStateUsing(fn (VisaScholarship $record) => $record->posted_by_admin ? 'WWA admin' : ($record->customer?->email ?? '—')),
                Tables\Columns\TextColumn::make('deadline')->date()->sortable()->placeholder('—'),
                Tables\Columns\TextColumn::make('views_count')->label('Views')->numeric()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'pending' => 'Pending',
                    'approved' => 'Approved',
                    'rejected' => 'Rejected',
                ]),
                Tables\Filters\SelectFilter::make('kind')->options(VisaScholarship::KINDS),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (VisaScholarship $record) => $record->status !== VisaScholarship::STATUS_APPROVED)
                    ->action(function (VisaScholarship $record) {
                        app(VisaScholarshipService::class)->approve($record, auth()->id());
                        Notification::make()->title('Approved, now live')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason (shown to the member)')
                            ->maxLength(2000),
                    ])
                    ->visible(fn (VisaScholarship $record) => $record->status === VisaScholarship::STATUS_PENDING)
                    ->action(function (VisaScholarship $record, array $data) {
                        app(VisaScholarshipService::class)->reject($record, $data['reason'] ?? null, auth()->id());
                        Notification::make()->title('Post rejected')->success()->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVisaScholarships::route('/'),
            'create' => Pages\CreateVisaScholarship::route('/create'),
            'edit' => Pages\EditVisaScholarship::route('/{record}/edit'),
        ];
    }
}
