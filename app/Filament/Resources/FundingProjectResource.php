<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FundingProjectResource\Pages;
use App\Models\FundingProject;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use App\Filament\Forms\Components\CountrySelect;

class FundingProjectResource extends Resource
{
    protected static ?string $model = FundingProject::class;

    protected static ?string $navigationIcon = 'heroicon-o-rocket-launch';

    protected static ?string $navigationGroup = 'Fundraising';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Project Type & Basic Information')
                    ->schema([
                        Forms\Components\Select::make('customer_id')
                            ->label('Creator (customer)')
                            ->relationship('customer', 'email')
                            ->getOptionLabelFromRecordUsing(
                                fn ($record) => trim(($record->first_name ?? '') . ' ' . ($record->last_name ?? '')) . ' (' . $record->email . ')'
                            )
                            ->searchable(['first_name', 'last_name', 'email'])
                            ->preload()
                            ->required(),
                        Forms\Components\Select::make('project_type')
                            ->options([
                                'personal' => 'Personal Project',
                                'startup' => 'Startup / Business Project',
                                'community' => 'Community / Charity Project',
                                'creative' => 'Creative / Innovation Project',
                            ])
                            ->required()
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set) => $set('category', null)),
                        Forms\Components\TextInput::make('title')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Project title should be catchy and descriptive'),
                        Forms\Components\TextInput::make('tagline')
                            ->maxLength(80)
                            ->helperText('Short tagline (max 80 characters)'),
                        Forms\Components\Select::make('category')
                            ->options([
                                'technology' => 'Technology',
                                'creative_arts' => 'Creative Arts',
                                'community_social_impact' => 'Community & Social Impact',
                                'health_wellness' => 'Health & Wellness',
                                'education' => 'Education',
                                'real_estate' => 'Real Estate',
                                'environment' => 'Environment',
                                'startups_business' => 'Startups & Business',
                                'other' => 'Other',
                            ])
                            ->required(),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Project Story & Vision')
                    ->schema([
                        Forms\Components\RichEditor::make('description')
                            ->required()
                            ->columnSpanFull()
                            ->helperText('Detailed project description'),
                        Forms\Components\RichEditor::make('problem_solving')
                            ->columnSpanFull()
                            ->helperText('What problem are you solving?'),
                        Forms\Components\RichEditor::make('vision_mission')
                            ->columnSpanFull()
                            ->helperText('Your vision and mission'),
                        Forms\Components\RichEditor::make('why_now')
                            ->columnSpanFull()
                            ->helperText('Why this matters now'),
                        Forms\Components\Repeater::make('team_members')
                            ->schema([
                                Forms\Components\TextInput::make('name')->required(),
                                Forms\Components\TextInput::make('role')->required(),
                                Forms\Components\FileUpload::make('photo')
                                    ->image()
                                    ->directory('team-photos')
                                    ->maxSize(1024)
                                    ->nullable(),
                            ])
                            ->columns(3)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Media & Assets')
                    ->schema([
                        Forms\Components\FileUpload::make('cover_image')
                            ->image()
                            ->directory('funding-covers')
                            ->required()
                            ->maxSize(2048)
                            ->helperText('Project cover image (required)'),
                        Forms\Components\FileUpload::make('additional_images')
                            ->image()
                            ->directory('funding-gallery')
                            ->multiple()
                            ->maxFiles(5)
                            ->maxSize(1024)
                            ->helperText('Additional images (optional, up to 5)'),
                        Forms\Components\TextInput::make('pitch_video')
                            ->url()
                            ->helperText('Pitch video URL (YouTube, Vimeo, etc.)'),
                        Forms\Components\FileUpload::make('documents')
                            ->directory('funding-docs')
                            ->multiple()
                            ->maxFiles(10)
                            ->maxSize(5120)
                            ->helperText('Documents (pitch deck, financials, etc.)'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Funding Details')
                    ->schema([
                        Forms\Components\TextInput::make('funding_goal')
                            ->numeric()
                            ->required()
                            ->step(0.01)
                            ->prefix('$'),
                        Forms\Components\Select::make('currency')
                            ->options(['USD' => 'USD', 'GBP' => 'GBP', 'EUR' => 'EUR'])
                            ->default('USD')
                            ->required(),
                        Forms\Components\TextInput::make('minimum_contribution')
                            ->numeric()
                            ->required()
                            ->step(0.01)
                            ->prefix('$')
                            ->helperText('Minimum contribution amount'),
                        Forms\Components\Select::make('funding_model')
                            ->options([
                                'donation' => 'Donation',
                                'reward' => 'Reward-based',
                                'equity' => 'Equity / shares',
                                'loan' => 'Loan-based',
                                'hybrid' => 'Hybrid',
                            ])
                            ->required()
                            ->live(),
                        Forms\Components\Fieldset::make('What backers get (shares)')
                            ->visible(fn (Forms\Get $get) => in_array($get('funding_model'), ['equity', 'hybrid'], true))
                            ->schema([
                                Forms\Components\TextInput::make('equity_offered_percent')
                                    ->label('Equity offered')
                                    ->numeric()->minValue(0.01)->maxValue(100)->step(0.01)->suffix('%'),
                                Forms\Components\TextInput::make('pre_money_valuation')
                                    ->label('Pre-money valuation')->numeric()->prefix('$'),
                                Forms\Components\TextInput::make('share_price')
                                    ->label('Price per share')->numeric()->step(0.01)->prefix('$'),
                            ])
                            ->columns(3)
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('investor_returns')
                            ->label('What backers get in return')
                            ->helperText('Shown on the project page, e.g. shares, interest, perks or a thank-you.')
                            ->rows(3)
                            ->maxLength(3000)
                            ->columnSpanFull(),
                        Forms\Components\Repeater::make('use_of_funds')
                            ->schema([
                                Forms\Components\TextInput::make('item')->required(),
                                Forms\Components\TextInput::make('amount')
                                    ->numeric()
                                    ->required()
                                    ->prefix('$'),
                            ])
                            ->columns(2)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['item'] ?? null)
                            ->columnSpanFull()
                            ->helperText('Breakdown of how funds will be used'),
                        Forms\Components\Repeater::make('milestones')
                            ->schema([
                                Forms\Components\TextInput::make('milestone')->required(),
                                Forms\Components\DatePicker::make('expected_date')->required(),
                            ])
                            ->columns(2)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['milestone'] ?? null)
                            ->columnSpanFull()
                            ->helperText('Project timeline and milestones'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Location & Contact')
                    ->schema([
                        CountrySelect::make('country')->required(),
                        Forms\Components\TextInput::make('city'),
                        Forms\Components\TextInput::make('website')
                            ->url()
                            ->helperText('Project website'),
                        Forms\Components\Repeater::make('social_links')
                            ->schema([
                                Forms\Components\Select::make('platform')
                                    ->options([
                                        'facebook' => 'Facebook',
                                        'twitter' => 'Twitter',
                                        'linkedin' => 'LinkedIn',
                                        'instagram' => 'Instagram',
                                        'youtube' => 'YouTube',
                                        'other' => 'Other',
                                    ])
                                    ->required(),
                                Forms\Components\TextInput::make('url')
                                    ->url()
                                    ->required(),
                            ])
                            ->columns(2)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['platform'] ?? null)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Verification & Trust')
                    ->schema([
                        Forms\Components\FileUpload::make('identity_verification')
                            ->directory('verification-docs')
                            ->maxSize(2048)
                            ->helperText('ID verification document'),
                        Forms\Components\TextInput::make('business_registration_number')
                            ->helperText('Business registration number (if applicable)'),
                        Forms\Components\FileUpload::make('business_registration_document')
                            ->directory('business-docs')
                            ->maxSize(2048)
                            ->helperText('Business registration document'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Escrow (funds held by WWA)')
                    ->description('Backers pay Worldwide Adverts. Use the Release funds / Refund backers actions on the projects list to move the money.')
                    ->schema([
                        Forms\Components\Placeholder::make('funds_held_now')
                            ->label('Held now')
                            ->content(fn (?FundingProject $record) => $record ? '$' . number_format($record->heldAmount(), 2) : '—'),
                        Forms\Components\Placeholder::make('funds_status_label')
                            ->label('Status')
                            ->content(fn (?FundingProject $record) => self::fundsStatusLabel($record?->funds_status)),
                        Forms\Components\Placeholder::make('funds_released_summary')
                            ->label('Released')
                            ->content(fn (?FundingProject $record) => $record?->funds_released_at
                                ? '$' . number_format((float) $record->funds_released_amount, 2) . ' on ' . $record->funds_released_at->format('d M Y') . ' by ' . $record->funds_released_by . ' (ref ' . $record->payout_reference . ')'
                                : '—'),
                    ])
                    ->columns(3)
                    ->visibleOn(['edit', 'view']),

                Forms\Components\Section::make('Project Status & Promotion')
                    ->schema([
                        Forms\Components\DatePicker::make('funding_starts_at')
                            ->default(now())
                            ->helperText('When funding starts'),
                        Forms\Components\DatePicker::make('funding_ends_at')
                            ->helperText('When funding ends (optional)'),
                        Forms\Components\Toggle::make('is_active')
                            ->default(true)
                            ->helperText('Project is active and visible'),
                        Forms\Components\Toggle::make('is_verified')
                            ->helperText('Project is verified'),
                        Forms\Components\Toggle::make('is_featured')
                            ->helperText('Featured project'),
                        Forms\Components\Toggle::make('is_promoted')
                            ->helperText('Promoted project'),
                        Forms\Components\Toggle::make('is_sponsored')
                            ->helperText('Sponsored project'),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->limit(50),
                Tables\Columns\TextColumn::make('tagline')
                    ->searchable()
                    ->limit(30)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('project_type')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'personal' => 'gray',
                        'startup' => 'blue',
                        'community' => 'green',
                        'creative' => 'purple',
                        default => 'gray',
                    })
                    ->toggleable(),
                Tables\Columns\TextColumn::make('category')
                    ->badge()
                    ->color('primary'),
                Tables\Columns\TextColumn::make('customer.first_name')
                    ->label('Creator')
                    ->formatStateUsing(fn (FundingProject $record): string => $record->customer?->name
                        ?? $record->user?->name
                        ?? '—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('funding_goal')
                    ->money()
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount_raised')
                    ->money()
                    ->getStateUsing(fn (FundingProject $record): float => (float) $record->amount_raised),
                Tables\Columns\TextColumn::make('funding_percentage')
                    ->label('Funded %')
                    ->getStateUsing(fn (FundingProject $record): string =>
                        round((float) $record->funding_percentage, 1) . '%'
                    )
                    ->color(fn (FundingProject $record): string =>
                        $record->funding_percentage >= 100 ? 'success' :
                        ($record->funding_percentage >= 50 ? 'warning' : 'danger')
                    ),
                Tables\Columns\TextColumn::make('funds_held')
                    ->label('Held by WWA')
                    ->money()
                    ->getStateUsing(fn (FundingProject $record): float => $record->heldAmount()),
                Tables\Columns\TextColumn::make('funds_status')
                    ->label('Funds')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => self::fundsStatusLabel($state))
                    ->color(fn (?string $state): string => match ($state) {
                        FundingProject::FUNDS_TARGET_REACHED => 'warning',
                        FundingProject::FUNDS_RELEASED => 'success',
                        FundingProject::FUNDS_REFUNDED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('backer_count')
                    ->numeric()
                    ->getStateUsing(fn (FundingProject $record): int => (int) $record->backer_count)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('days_remaining')
                    ->getStateUsing(fn (FundingProject $record): ?int => $record->days_remaining)
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_verified')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_featured')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_promoted')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_sponsored')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('funding_ends_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('funds_status')
                    ->label('Funds')
                    ->options([
                        FundingProject::FUNDS_COLLECTING => 'Collecting',
                        FundingProject::FUNDS_TARGET_REACHED => 'Target reached – ready to release',
                        FundingProject::FUNDS_RELEASED => 'Released',
                        FundingProject::FUNDS_REFUNDED => 'Refunded',
                    ]),
                Tables\Filters\SelectFilter::make('project_type')
                    ->options([
                        'personal' => 'Personal Project',
                        'startup' => 'Startup',
                        'community' => 'Community/Charity',
                        'creative' => 'Creative/Innovation',
                    ]),
                Tables\Filters\SelectFilter::make('category')
                    ->options([
                        'technology' => 'Technology',
                        'creative_arts' => 'Creative Arts',
                        'community_social_impact' => 'Community & Social Impact',
                        'health_wellness' => 'Health & Wellness',
                        'education' => 'Education',
                        'real_estate' => 'Real Estate',
                        'environment' => 'Environment',
                        'startups_business' => 'Startups & Business',
                        'other' => 'Other',
                    ]),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active Projects')
                    ->trueLabel('Only Active')
                    ->falseLabel('Only Inactive')
                    ->nullable(),
                Tables\Filters\TernaryFilter::make('is_verified')
                    ->label('Verified Projects')
                    ->trueLabel('Only Verified')
                    ->falseLabel('Only Unverified')
                    ->nullable(),
                Tables\Filters\SelectFilter::make('funding_model')
                    ->options([
                        'donation' => 'Donation',
                        'reward' => 'Reward-based',
                        'equity' => 'Equity',
                        'loan' => 'Loan-based',
                        'hybrid' => 'Hybrid',
                    ]),
                Tables\Filters\Filter::make('funding_goal_range')
                    ->form([
                        Forms\Components\TextInput::make('min_goal')
                            ->numeric()
                            ->prefix('$'),
                        Forms\Components\TextInput::make('max_goal')
                            ->numeric()
                            ->prefix('$'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['min_goal'] ?? null,
                                fn (Builder $query, $amount): Builder => $query->where('funding_goal', '>=', $amount)
                            )
                            ->when(
                                $data['max_goal'] ?? null,
                                fn (Builder $query, $amount): Builder => $query->where('funding_goal', '<=', $amount)
                            );
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('release_funds')
                    ->label('Release funds')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (FundingProject $record) => $record->canReleaseFunds())
                    ->modalHeading(fn (FundingProject $record) => 'Release $' . number_format($record->heldAmount(), 2) . ' to the creator?')
                    ->modalDescription('Only do this after you have paid the creator. It marks every held pledge as released and cannot be undone.')
                    ->form([
                        Forms\Components\TextInput::make('payout_reference')
                            ->label('Payout reference (bank / PayPal transaction)')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\Textarea::make('notes')->rows(2),
                    ])
                    ->action(function (FundingProject $record, array $data) {
                        $amount = $record->releaseFunds(
                            auth()->user()?->email ?? 'admin',
                            $data['payout_reference'],
                            $data['notes'] ?? null
                        );
                        \Filament\Notifications\Notification::make()
                            ->title('Released $' . number_format($amount, 2))
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('refund_backers')
                    ->label('Refund backers')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn (FundingProject $record) => $record->canRefundBackers())
                    ->modalHeading(fn (FundingProject $record) => 'Refund $' . number_format($record->heldAmount(), 2) . ' to backers?')
                    ->modalDescription('Use when the target was missed or the campaign is cancelled. Refund each backer in PayPal first; this records the refunds and closes the campaign.')
                    ->form([
                        Forms\Components\Textarea::make('notes')->label('Reason')->required()->rows(2),
                    ])
                    ->action(function (FundingProject $record, array $data) {
                        $amount = $record->refundBackers(auth()->user()?->email ?? 'admin', $data['notes']);
                        \Filament\Notifications\Notification::make()
                            ->title('Recorded refunds of $' . number_format($amount, 2))
                            ->success()
                            ->send();
                    }),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->before(function (FundingProject $record) {
                        // Check if project has pledges
                        if ($record->pledges()->count() > 0) {
                            // Prevent deletion if there are completed pledges
                            $completedPledges = $record->pledges()->where('status', 'completed')->count();
                            if ($completedPledges > 0) {
                                throw new \Exception('Cannot delete project with completed pledges. Consider archiving instead.');
                            }
                        }
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->before(function (Collection $records) {
                            foreach ($records as $record) {
                                if ($record->pledges()->where('status', 'completed')->count() > 0) {
                                    throw new \Exception('Cannot delete projects with completed pledges.');
                                }
                            }
                        }),
                    Tables\Actions\BulkAction::make('mark_verified')
                        ->label('Mark Verified')
                        ->icon('heroicon-o-check-badge')
                        ->action(fn (Collection $records) => $records->each->update(['is_verified' => true]))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\BulkAction::make('mark_featured')
                        ->label('Mark Featured')
                        ->icon('heroicon-o-star')
                        ->action(fn (Collection $records) => $records->each->update(['is_featured' => true]))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->emptyStateActions([
                Tables\Actions\CreateAction::make(),
            ]);
    }

    public static function fundsStatusLabel(?string $status): string
    {
        return match ($status) {
            FundingProject::FUNDS_TARGET_REACHED => 'Target reached – ready to release',
            FundingProject::FUNDS_RELEASED => 'Released to creator',
            FundingProject::FUNDS_REFUNDED => 'Refunded to backers',
            default => 'Collecting (held)',
        };
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\FundingProjectResource\RelationManagers\RewardsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFundingProjects::route('/'),
            'create' => Pages\CreateFundingProject::route('/create'),
            'edit' => Pages\EditFundingProject::route('/{record}/edit'),
        ];
    }
}
