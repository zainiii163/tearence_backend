<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Several listing tables (banner adverts, events and venues) point user_id at users.user_id,
 * while the app stores the signed-in customer's id there. A customer with no users row of that id
 * would hit the foreign key, so give them a placeholder row first.
 */
class LinkedUserRow
{
    public static function ensure(int $customerId): int
    {
        if ($customerId > 0 && ! DB::table('users')->where('user_id', $customerId)->exists()) {
            $customer = Customer::find($customerId);
            DB::table('users')->insert([
                'user_id' => $customerId,
                'user_uid' => Str::random(13),
                'first_name' => $customer?->first_name ?: 'Member',
                'last_name' => $customer?->last_name ?: '',
                'email' => 'listing-owner-'.$customerId.'@users.worldwideadverts.invalid',
                'password' => bcrypt(Str::random(40)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $customerId;
    }

    /**
     * Social Hub posts show the name from the linked users row, which was copied from the customer
     * when they first posted. Copy a later name change across too, otherwise new posts keep the old name.
     */
    public static function syncNames(Customer $customer): void
    {
        $emails = array_values(array_filter(array_unique([
            $customer->email,
            $customer->getOriginal('email'),
            'listing-owner-'.$customer->customer_id.'@users.worldwideadverts.invalid',
        ])));

        DB::table('users')->whereIn('email', $emails)->update([
            'first_name' => $customer->first_name ?: 'Member',
            'last_name' => $customer->last_name ?: '',
            'updated_at' => now(),
        ]);
    }
}
