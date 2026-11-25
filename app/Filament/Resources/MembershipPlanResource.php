<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MembershipPlanResource\Pages;
use App\Models\SubscriptionPlan;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Basic / Standard / Premium membership plans: prices, monthly advert allowance and features. */
class MembershipPlanResource extends Resource
{
    protected static ?string $model = SubscriptionPlan::class;

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationGroup = 'Memberships';

    protected static ?string $navigationLabel = 'Plans';

    protected static ?string $modelLabel = 'membership plan';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Plan')->schema([
                Forms\Components\TextInput::make('name')->required()->maxLength(100),
                Forms\Components\TextInput::make('slug')->required()->maxLength(50)->disabledOn('edit'),
                Forms\Components\Textarea::make('description')->rows(2)->columnSpanFull(),
                Forms\Components\TextInput::make('price')->label('Price per month')->numeric()->required()->prefix('$')->step(0.01),
                Forms\Components\TextInput::make('price_yearly')->label('Price per year')->numeric()->prefix('$')->step(0.01),
                Forms\Components\TextInput::make('sort_order')->numeric()->default(0),
                Forms\Components\Toggle::make('is_active')->label('Available to buy')->default(true),
            ])->columns(2),
            Forms\Components\Section::make('Adverts included every month')
                ->description('Granted as free post credits at the start of each month (yearly members too). Unused credits end with the month.')
                ->schema([
                    Forms\Components\TextInput::make('paid_posts')->label('Paid ads')->numeric()->default(0)->minValue(0),
                    Forms\Components\TextInput::make('promoted_posts')->label('Promoted')->numeric()->default(0)->minValue(0),
                    Forms\Components\TextInput::make('featured_posts')->label('Featured')->numeric()->default(0)->minValue(0),
                    Forms\Components\TextInput::make('sponsored_posts')->label('Sponsored')->numeric()->default(0)->minValue(0),
                    Forms\Components\TextInput::make('banner_posts')->label('Banner adverts')->numeric()->default(0)->minValue(0),
                ])->columns(5),
            Forms\Components\Section::make('Features')->schema([
                Forms\Components\Toggle::make('calculators'),
                Forms\Components\Toggle::make('templates'),
                Forms\Components\Toggle::make('marketing_toolkit')->label('Marketing tools'),
                Forms\Components\TextInput::make('monthly_posts')->label('Adverts a member may post per month')->numeric()->minValue(0),
                Forms\Components\TextInput::make('business_page_ads')->label('Adverts shown on business page')->numeric()->default(4)->minValue(0),
            ])->columns(4),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                Tables\Columns\TextColumn::make('name')->weight('bold'),
                Tables\Columns\TextColumn::make('price')->label('Monthly')->money('USD'),
                Tables\Columns\TextColumn::make('price_yearly')->label('Yearly')->money('USD'),
                Tables\Columns\TextColumn::make('allowance')->label('Ads / month')
                    ->state(fn (SubscriptionPlan $r) => collect([
                        $r->paid_posts ? "{$r->paid_posts} paid" : null,
                        $r->promoted_posts ? "{$r->promoted_posts} promoted" : null,
                        $r->featured_posts ? "{$r->featured_posts} featured" : null,
                        $r->sponsored_posts ? "{$r->sponsored_posts} sponsored" : null,
                        $r->banner_posts ? "{$r->banner_posts} banner" : null,
                    ])->filter()->implode(', ')),
                Tables\Columns\IconColumn::make('marketing_toolkit')->label('Marketing')->boolean(),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMembershipPlans::route('/'),
            'edit' => Pages\EditMembershipPlan::route('/{record}/edit'),
        ];
    }
}
