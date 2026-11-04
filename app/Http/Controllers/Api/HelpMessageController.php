<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\HelpMessage;
use Illuminate\Http\Request;

class HelpMessageController extends Controller
{
    public function index()
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);

        return response()->json(['data' => HelpMessage::where('customer_id', $customer->customer_id)
            ->with('replies:id,help_message_id,sender,body,created_at')
            ->latest()->limit(30)
            ->get(['id', 'type', 'category', 'subject', 'message', 'status', 'admin_reply', 'replied_at', 'created_at'])]);
    }

    public function store(Request $request)
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);
        $data = $request->validate([
            'type' => ['required', 'in:suggestion,query,ticket'],
            'category' => ['nullable', 'in:account,kyc,posting,payments,other'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        HelpMessage::create($data + ['customer_id' => $customer->customer_id]);

        return response()->json(['success' => true, 'message' => 'Your message has been sent to the WWA superadmin team.'], 201);
    }

    public function reply(Request $request, int $id)
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);
        $ticket = HelpMessage::where('customer_id', $customer->customer_id)->findOrFail($id);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $ticket->replies()->create(['sender' => 'member', 'body' => $data['body']]);
        $ticket->update(['status' => 'new']);

        return response()->json(['success' => true, 'message' => 'Your reply has been sent.'], 201);
    }
}
