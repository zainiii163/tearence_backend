<?php

namespace App\Filament\Resources\FeaturedAdvertResource\Pages;

use App\Filament\Resources\FeaturedAdvertResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateFeaturedAdvert extends CreateRecord
{
    protected static string $resource = FeaturedAdvertResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        // Generate slug if not provided
        if (!isset($data['slug']) || empty($data['slug'])) {
            $data['slug'] = \Illuminate\Support\Str::slug($data['title']) . '-' . uniqid();
        }

        // featured_adverts.customer_id is required but the admin form has no owner field, so a
        // featured advert made in the admin belongs to the admin's own customer account
        // (same email), or to the main WWA account. Without this the save failed with a 500.
        if (empty($data['customer_id'])) {
            $emails = array_filter([auth()->user()?->email, 'admin@worldwideadverts.info', 'worldwideadverts@gmail.com']);
            foreach ($emails as $email) {
                $id = \App\Models\Customer::whereRaw('LOWER(email) = ?', [strtolower($email)])->value('customer_id');
                if ($id) {
                    $data['customer_id'] = $id;
                    break;
                }
            }
        }

        if (empty($data['customer_id'])) {
            \Filament\Notifications\Notification::make()
                ->title('No WWA member account to own this advert')
                ->body('Create a member account with your admin email address first, then try again.')
                ->danger()
                ->send();
            $this->halt();
        }

        return parent::handleRecordCreation($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
