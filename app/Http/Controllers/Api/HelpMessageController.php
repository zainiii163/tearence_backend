<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\HelpMessage;
use Illuminate\Http\Request;

class HelpMessageController extends Controller
{
    public function store(Request $request)
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);
        $data = $request->validate([
            'type' => ['required', 'in:suggestion,query'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        HelpMessage::create($data + ['customer_id' => $customer->customer_id]);

        return response()->json(['success' => true, 'message' => 'Your message has been sent to the WWA superadmin team.'], 201);
    }
}
