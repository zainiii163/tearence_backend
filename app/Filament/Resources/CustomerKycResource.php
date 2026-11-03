<?php

namespace App\Filament\Resources;

use App\Models\Customer;
use App\Services\CustomerKycService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** Review of member ID and business documents (customers, not staff users). */
class CustomerKycResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $slug = 'member-verification';

    protected static ?string $navigationLabel = 'Member verification';

    protected static ?string $modelLabel = 'verification';

    protected static ?string $navigationGroup = 'User Management';

    protected static ?string $navigationIcon = 'heroicon-o-identification';

    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->without(['currency'])
            ->whereIn('kyc_status', ['pending', 'verified', 'rejected']);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) Customer::where('kyc_status', 'pending')->count();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('email')->searchable(),
                Tables\Columns\TextColumn::make('first_name')->label('Name')
                    ->getStateUsing(fn (Customer $r) => trim($r->first_name.' '.$r->last_name)),
                Tables\Columns\TextColumn::make('user_type')->label('Account')->badge(),
                Tables\Columns\TextColumn::make('kyc_status')->label('Status')->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'verified' => 'success', 'rejected' => 'danger', default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('business_kyc_deadline_at')->label('Business deadline')->date()->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('updated_at')->label('Submitted')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kyc_status')->label('Status')->options([
                    'pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected',
                ])->default('pending'),
                Tables\Filters\SelectFilter::make('user_type')->label('Account')->options(['basic' => 'Ordinary', 'business' => 'Business']),
            ])
            ->actions([
                Tables\Actions\Action::make('documents')
                    ->label('View documents')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->modalSubmitAction(false)
                    ->modalContent(function (Customer $record) {
                        $links = '';
                        foreach ((array) $record->kyc_documents as $field => $path) {
                            if ($field === 'verification_type' || ! is_string($path)) {
                                continue;
                            }
                            $url = route('admin.kyc-document', ['customer' => $record->customer_id, 'field' => $field]);
                            $links .= '<li><a class="text-primary-600 underline" target="_blank" href="'.e($url).'">'.e(str_replace('_', ' ', $field)).'</a></li>';
                        }

                        return new HtmlString($links ? '<ul class="space-y-2">'.$links.'</ul>' : '<p>No documents uploaded.</p>');
                    }),
                Tables\Actions\Action::make('approve')
                    ->label('Approve')->icon('heroicon-o-check-circle')->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Customer $r) => $r->kyc_status !== 'verified')
                    ->action(function (Customer $record) {
                        app(CustomerKycService::class)->approve($record);
                        Notification::make()->title('Verified')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')->icon('heroicon-o-x-circle')->color('danger')
                    ->form([Forms\Components\Textarea::make('reason')->label('Reason (shown to the member)')->required()->maxLength(1000)])
                    ->visible(fn (Customer $r) => $r->kyc_status === 'pending')
                    ->action(function (Customer $record, array $data) {
                        app(CustomerKycService::class)->reject($record, $data['reason']);
                        Notification::make()->title('Rejected')->success()->send();
                    }),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => CustomerKycResource\Pages\ListCustomerKyc::route('/')];
    }
}
