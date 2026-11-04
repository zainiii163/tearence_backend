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

    protected static ?string $navigationLabel = 'Support tickets & queries';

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
            Tables\Columns\TextColumn::make('category')->badge()->toggleable(),
            Tables\Columns\TextColumn::make('customer.email')->label('From')->searchable(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\IconColumn::make('replied_at')->label('Replied')->boolean()->getStateUsing(fn (HelpMessage $r) => (bool) $r->replied_at),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ])->filters([Tables\Filters\SelectFilter::make('type')->options(['ticket' => 'Ticket', 'query' => 'Query', 'suggestion' => 'Suggestion']), Tables\Filters\SelectFilter::make('status')->options(['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved'])])
            ->actions([Tables\Actions\Action::make('reply')->label('Read & reply')->icon('heroicon-o-arrow-uturn-left')->modalSubmitActionLabel('Send reply')->form([
                Forms\Components\Textarea::make('message')->label('Conversation')->disabled()->dehydrated(false)->rows(10),
                Forms\Components\Textarea::make('admin_reply')->label('Your reply')->required()->rows(5)->maxLength(5000),
            ])->fillForm(fn (HelpMessage $record) => ['message' => self::thread($record), 'admin_reply' => ''])
                ->action(function (HelpMessage $record, array $data) {
                    $record->update(['admin_reply' => $record->admin_reply ?: $data['admin_reply'], 'replied_at' => now(), 'status' => 'resolved']);
                    $record->replies()->create(['sender' => 'admin', 'body' => $data['admin_reply']]);
                    if ($record->customer_id) {
                        try {
                            \App\Models\CustomerNotification::notify($record->customer_id, \App\Models\CustomerNotification::TYPE_SYSTEM, 'We replied to your '.$record->type.': '.$record->subject, 'Reply from WWA support', ['link' => '/support']);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                    $email = $record->customer?->email;
                    if ($email) {
                        try {
                            \Illuminate\Support\Facades\Mail::raw("Hello,\n\nWe replied to your ".$record->type." \"".$record->subject."\":\n\n".$data['admin_reply']."\n\nYou can also see this reply on the Help page when signed in.\n\nWorld Wide Adverts", fn ($m) => $m->to($email)->subject('Re: '.$record->subject));
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                    \Filament\Notifications\Notification::make()->title('Reply saved')->success()->send();
                }),
                Tables\Actions\Action::make('status')->label('Update status')->form([
                    Forms\Components\Select::make('status')->required()->options(['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved']),
                ])->fillForm(fn (HelpMessage $record) => ['status' => $record->status])->action(fn (HelpMessage $record, array $data) => $record->update($data))])->defaultSort('created_at', 'desc');
    }

    private static function thread(HelpMessage $r): string
    {
        $out = "Member: ".$r->message;
        if ($r->admin_reply && $r->replies->where('sender', 'admin')->isEmpty()) {
            $out .= "\n\nWWA: ".$r->admin_reply;
        }
        foreach ($r->replies as $x) {
            $out .= "\n\n".($x->sender === 'admin' ? 'WWA' : 'Member').": ".$x->body;
        }

        return $out;
    }

    public static function getPages(): array
    {
        return ['index' => HelpMessageResource\Pages\ListHelpMessages::route('/')];
    }
}
