<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeveloperApiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Developer portal (Clive, Oct 2026): API keys for members plus helpers for developer apps.
 */
class DeveloperController extends Controller
{
    private function customer(): Customer
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return $user;
    }

    public function keys(): JsonResponse
    {
        $keys = DeveloperApiKey::active()
            ->where('customer_id', $this->customer()->customer_id)
            ->latest()
            ->get()
            ->map->toPublicArray();

        return response()->json(['success' => true, 'data' => $keys]);
    }

    public function createKey(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80']);
        $customerId = (int) $this->customer()->customer_id;

        if (DeveloperApiKey::active()->where('customer_id', $customerId)->count() >= DeveloperApiKey::MAX_ACTIVE_PER_ACCOUNT) {
            return response()->json([
                'success' => false,
                'message' => 'You can have up to '.DeveloperApiKey::MAX_ACTIVE_PER_ACCOUNT.' keys. Revoke one first.',
            ], 422);
        }

        [$key, $plain] = DeveloperApiKey::issue($customerId, trim($data['name']));

        return response()->json([
            'success' => true,
            'message' => 'Copy this key now. It will not be shown again.',
            'data' => $key->toPublicArray() + ['key' => $plain],
        ], 201);
    }

    public function revokeKey(int $id): JsonResponse
    {
        $key = DeveloperApiKey::active()
            ->where('customer_id', $this->customer()->customer_id)
            ->findOrFail($id);

        $key->update(['revoked_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Key revoked.']);
    }

    public function me(): JsonResponse
    {
        $c = $this->customer();

        return response()->json(['success' => true, 'data' => [
            'customer_id' => $c->customer_id,
            'name' => trim(($c->first_name ?? '').' '.($c->last_name ?? '')),
            'email' => $c->email,
        ]]);
    }

    /**
     * Ready-made share links for an advert or page on the main social platforms.
     * Posting straight into WWA's own Social Hub is POST /developer/social-hub/posts.
     */
    public function shareLinks(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => 'required|url|max:2000',
            'text' => 'nullable|string|max:500',
        ]);

        $url = rawurlencode($data['url']);
        $text = rawurlencode($data['text'] ?? '');

        return response()->json(['success' => true, 'data' => [
            'facebook' => "https://www.facebook.com/sharer/sharer.php?u={$url}",
            'x' => "https://twitter.com/intent/tweet?url={$url}&text={$text}",
            'linkedin' => "https://www.linkedin.com/sharing/share-offsite/?url={$url}",
            'whatsapp' => 'https://wa.me/?text='.rawurlencode(trim(($data['text'] ?? '').' '.$data['url'])),
            'telegram' => "https://t.me/share/url?url={$url}&text={$text}",
            'pinterest' => "https://pinterest.com/pin/create/button/?url={$url}&description={$text}",
            'reddit' => "https://www.reddit.com/submit?url={$url}&title={$text}",
            'email' => "mailto:?subject={$text}&body={$url}",
        ]]);
    }
}
