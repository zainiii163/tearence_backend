<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CustomerResource\Pages;
use App\Filament\Resources\CustomerResource\RelationManagers;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Group;
use App\Models\Zone;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;

class CustomerResource extends Resource
{

    protected static ?string $navigationLabel = 'Customers';
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'User Management';

    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        // Avoid eager-loading currency on every Filament list row (can break render if relation is odd)
        return parent::getEloquentQuery()->without(['currency']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('customer_uid')
                    ->default(fn () => Str::random(10))
                    ->required()
                    ->maxLength(10)
                    ->hidden(),
                Forms\Components\TextInput::make('first_name')
                    ->required()
                    ->maxLength(100),
                Forms\Components\TextInput::make('last_name')
                    ->required()
                    ->maxLength(100),
                Forms\Components\TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(150),
                Forms\Components\TextInput::make('new_password')
                    ->password()
                    ->label('Password')
                    ->helperText('Leave blank to keep the current password.')
                    ->dehydrated(false)
                    ->maxLength(255),
                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->maxLength(50),
                Forms\Components\Select::make('gender')
                    ->options(['M'=>'M', 'F'=>'F']),
                Forms\Components\DatePicker::make('birthday'),
                Forms\Components\Select::make('address_country')
                    ->label('Country')
                    ->options(fn () => \App\Support\CountrySelectOptions::byId())
                    ->searchable()
                    ->reactive() // Make it reactive to changes
                    ->afterStateUpdated(fn (callable $set) => $set('address_city', null)), // Reset the zone when country changes
                Forms\Components\Select::make('address_city')
                    ->options(function (callable $get) {
                        $countryId = $get('address_country');
                        if ($countryId) {
                            return \App\Support\SafeSelectOptions::get(
                                fn () => Zone::query()->where('country_id', $countryId)->pluck('name', 'zone_id')
                            );
                        }
                        return \App\Support\SafeSelectOptions::get(
                            fn () => Zone::query()->pluck('name', 'zone_id')
                        );
                    })
                    ->searchable(),
                Forms\Components\TextInput::make('address_street')
                    ->maxLength(128),
                Forms\Components\TextInput::make('address_house')
                    ->maxLength(32),
                Forms\Components\TextInput::make('address_flat')
                    ->maxLength(32),
                Forms\Components\Select::make('currency_id')
                    ->label('Currency')
                    ->options(fn () => \App\Support\SafeSelectOptions::get(
                        fn () => Currency::query()->pluck('name', 'currency_id')
                    ))
                    ->searchable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('customer_uid')
                    ->searchable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Name')
                    ->getStateUsing(fn (Customer $record): string => trim(($record->first_name ?? '') . ' ' . ($record->last_name ?? '')) ?: '—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $q) use ($search) {
                            $q->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                    }),
                Tables\Columns\TextColumn::make('email')
                    ->searchable(),
                Tables\Columns\TextColumn::make('phone')
                    ->formatStateUsing(fn ($state): string => is_scalar($state) || $state === null ? (string) ($state ?? '—') : '—')
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_restricted')->label('Restricted'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('openDashboard')
                    ->label('Open dashboard')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->visible(fn (Customer $r) => (bool) (auth()->user()?->is_super_admin) && ! $r->is_restricted)
                    ->requiresConfirmation()
                    ->modalHeading('Open this member\'s dashboard')
                    ->modalDescription('Signs you in as this member on the website for 30 minutes, without their password. Use it for support and checks only; the visit is logged.')
                    ->action(function (Customer $record) {
                        // Re-check on the server: the button is hidden for others, but the action must refuse too
                        abort_unless(auth()->user()?->is_super_admin, 403);

                        $guard = auth('api');
                        $guard->setTTL(30);
                        $token = $guard->login($record);
                        $guard->setTTL((int) config('jwt.ttl', 60));

                        \Illuminate\Support\Facades\Log::info('admin_open_member_dashboard', [
                            'admin_id' => auth()->id(),
                            'admin_email' => auth()->user()?->email,
                            'customer_id' => $record->customer_id,
                        ]);

                        $type = \Illuminate\Support\Facades\DB::table('customer_business')
                            ->where('customer_id', $record->customer_id)->exists() ? 'business' : 'basic';
                        $base = rtrim((string) config('verification.frontend_url'), '/');

                        // The token goes in the URL fragment so it is never sent to a server or written to access logs
                        return redirect()->away($base.'/admin-open#token='.urlencode($token)
                            .'&customer_id='.$record->customer_id.'&type='.$type);
                    }),
                Tables\Actions\Action::make('restrict')
                    ->label('Restrict')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (Customer $r) => ! $r->is_restricted)
                    ->form([Forms\Components\TextInput::make('reason')->label('Reason (internal)')->required()->maxLength(500)])
                    ->requiresConfirmation()
                    ->modalDescription('The member cannot sign in or post anywhere until you unrestrict them.')
                    ->action(function (Customer $record, array $data) {
                        $record->update(['is_restricted' => true, 'restricted_reason' => $data['reason']]);
                        \Filament\Notifications\Notification::make()->title('Member restricted')->success()->send();
                    }),
                Tables\Actions\Action::make('unrestrict')
                    ->label('Unrestrict')
                    ->icon('heroicon-o-lock-open')
                    ->color('success')
                    ->visible(fn (Customer $r) => (bool) $r->is_restricted)
                    ->requiresConfirmation()
                    ->action(function (Customer $record) {
                        $record->update(['is_restricted' => false, 'restricted_reason' => null]);
                        \Filament\Notifications\Notification::make()->title('Restriction removed')->success()->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }
}
