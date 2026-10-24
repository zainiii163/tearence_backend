<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MembershipResource\Pages;
use App\Models\Customer;
use App\Models\UserSubscription;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Who is subscribed, to what, until when; admins can extend or end a membership. */
class MembershipResource extends Resource
{
    protected static ?string $model = UserSubscription::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Memberships';

    protected static ?string $navigationLabel = 'Members';

    protected static ?string $modelLabel = 'membership';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $member = fn (UserSubscription $r) => optional(Customer::find($r->user_id), fn ($c) => trim("{$c->first_name} {$c->last_name}").' · '.$c->email) ?? "Customer #{$r->user_id}";

        return $table
            ->modifyQueryUsing(fn (Builder $q) => $q->with('plan'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('member')->state($member)->wrap(),
                Tables\Columns\TextColumn::make('plan.name')->badge(),
                Tables\Columns\TextColumn::make('billing_cycle')->label('Billing')->formatStateUsing(fn ($s) => ucfirst($s ?: 'monthly')),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->state(fn (UserSubscription $r) => $r->expires_at && $r->expires_at->isPast() ? 'ended' : $r->status)
                    ->color(fn ($state) => match ($state) {
                        'active' => 'success',
                        'cancelled' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('amount_paid')->money('USD'),
                Tables\Columns\TextColumn::make('starts_at')->date()->sortable(),
                Tables\Columns\TextColumn::make('expires_at')->label('Ends')->date()->sortable(),
                Tables\Columns\TextColumn::make('payment_id')->label('Payment ref')->toggleable(isToggledHiddenByDefault: true)->copyable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('plan_id')->relationship('plan', 'name')->label('Plan'),
                Tables\Filters\Filter::make('current')->label('Current members')
                    ->query(fn (Builder $q) => $q->whereIn('status', ['active', 'cancelled'])->where('expires_at', '>', now()))
                    ->default(),
            ])
            ->actions([
                Tables\Actions\Action::make('extend')
                    ->label('Extend')
                    ->icon('heroicon-o-calendar-days')
                    ->form([Forms\Components\TextInput::make('days')->numeric()->minValue(1)->required()->default(30)->suffix('days')])
                    ->action(function (UserSubscription $record, array $data) {
                        $base = $record->expires_at && $record->expires_at->isFuture() ? $record->expires_at : now();
                        $record->update(['expires_at' => $base->copy()->addDays((int) $data['days']), 'status' => 'active']);
                        Notification::make()->title('Membership extended')->success()->send();
                    }),
                Tables\Actions\Action::make('end')
                    ->label('End now')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (UserSubscription $r) => $r->expires_at && $r->expires_at->isFuture())
                    ->action(function (UserSubscription $record) {
                        $record->update(['status' => 'expired', 'expires_at' => now()]);
                        \App\Models\CustomerPromoCredit::query()->where('user_subscription_id', $record->id)
                            ->where('quantity_remaining', '>', 0)->update(['expires_at' => now()]);
                        Notification::make()->title('Membership ended')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListMemberships::route('/')];
    }
}
