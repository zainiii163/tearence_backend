<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AnalyticsAttribution
{
    /** Client-declared attribution, not identity, authorization or device proof. */
    public static function platform(Request $request): string
    {
        $value = $request->header('X-Analytics-Platform', 'website');
        if (! in_array($value, ['website', 'app'], true)) {
            throw ValidationException::withMessages(['platform' => 'Platform must be website or app.']);
        }

        return $value;
    }
}
