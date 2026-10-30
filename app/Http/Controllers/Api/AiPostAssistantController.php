<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdvertDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chat assistant helper (Clive, Oct 2026): a member describes what they sell in a sentence or two
 * and gets a pre-filled Buy & Sell advert draft to review, edit and submit themselves.
 * Nothing is posted here.
 */
class AiPostAssistantController extends Controller
{
    public function draft(Request $request, AdvertDraftService $drafts): JsonResponse
    {
        $data = $request->validate(['brief' => 'required|string|min:5|max:2000']);

        $customer = auth('api')->user();
        $draft = $drafts->draft($data['brief']);

        if (($draft['supported'] ?? false) && $customer) {
            $draft['fields']['sellerName'] = trim(($customer->first_name ?? '').' '.($customer->last_name ?? ''));
            $draft['fields']['seller_email'] = $draft['fields']['seller_email'] ?? $customer->email;
        }

        return response()->json(['success' => true, 'data' => $draft]);
    }
}
