<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Records that a signed-in member accepted the standard NDA for a business-for-sale advert or a service. */
class NdaAcceptanceController extends Controller
{
    public const VERSION = '1.0';

    private function customerId(): int
    {
        $user = auth('api')->user();

        return (int) ($user->customer_id ?? $user->id);
    }

    private function rules(): array
    {
        return [
            'advert_type' => 'required|string|in:sponsored,service',
            'advert_id' => 'required|integer|min:1',
        ];
    }

    public function show(Request $request)
    {
        $data = $request->validate($this->rules());

        $accepted = DB::table('nda_acceptances')
            ->where('customer_id', $this->customerId())
            ->where('advert_type', $data['advert_type'])
            ->where('advert_id', $data['advert_id'])
            ->where('version', self::VERSION)
            ->exists();

        return response()->json(['success' => true, 'data' => ['accepted' => $accepted, 'version' => self::VERSION]]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + ['accepted' => 'required|accepted']);

        DB::table('nda_acceptances')->insertOrIgnore([
            'customer_id' => $this->customerId(),
            'advert_type' => $data['advert_type'],
            'advert_id' => $data['advert_id'],
            'version' => self::VERSION,
            'ip_address' => $request->ip(),
            'accepted_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => ['accepted' => true, 'version' => self::VERSION]]);
    }
}
