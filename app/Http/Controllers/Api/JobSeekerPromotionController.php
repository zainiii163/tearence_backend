<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\VerifiesClientPayments;
use App\Http\Controllers\Controller;
use App\Models\JobSeeker;
use App\Services\PromoPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JobSeekerPromotionController extends Controller
{
    use VerifiesClientPayments;

    public function plans(PromoPricingService $pricing)
    {
        return response()->json(['success' => true, 'data' => $pricing->allActivePlans('jobs', true)->filter(fn ($p) => in_array($p->tier, ['paid', 'promoted', 'featured', 'sponsored'], true))->values()]);
    }

    public function store(Request $request, PromoPricingService $pricing)
    {
        $data = $request->validate(['profile_id' => 'required|integer', 'tier' => 'required|in:paid,promoted,featured,sponsored']);
        JobSeeker::where('user_id', auth('api')->id())->findOrFail($data['profile_id']);
        $plan = $pricing->findByTier($data['tier'], 'jobs');
        abort_unless($plan && $plan->price_usd >= 0.01, 422, 'This plan is unavailable.');
        $id = DB::table('job_seeker_promotions')->insertGetId([
            'customer_id' => auth('api')->id(), 'job_seeker_id' => $data['profile_id'], 'tier' => $data['tier'],
            'amount' => $plan->price_usd, 'duration_days' => $plan->duration_days, 'currency' => 'USD',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => DB::table('job_seeker_promotions')->find($id)], 201);
    }

    public function pay(Request $request, int $id)
    {
        $order = DB::table('job_seeker_promotions')->where('customer_id', auth('api')->id())->where('id', $id)->first();
        abort_unless($order, 404);
        $profile = JobSeeker::where('user_id', auth('api')->id())->findOrFail($order->job_seeker_id);
        $verified = $this->verifyClientPaymentOrFail($request, (float) $order->amount, 'seeker_promotion', $id, $order->currency);
        if ($verified instanceof JsonResponse) {
            return $verified;
        }
        DB::transaction(function () use ($order, $profile, $verified) {
            $locked = DB::table('job_seeker_promotions')->where('id', $order->id)->lockForUpdate()->first();
            if ($locked->status === 'paid') {
                return;
            }
            $until = now()->addDays($order->duration_days);
            $fields = ['promotion_type' => $order->tier, 'promotion_expires_at' => $until];
            if ($order->tier !== 'paid') {
                $fields['is_'.$order->tier] = true;
                $fields[$order->tier.'_until'] = $until;
            }
            $profile->forceFill($fields)->save();
            DB::table('job_seeker_promotions')->where('id', $order->id)->update(['status' => 'paid', 'payment_reference' => $verified['payment_id'], 'expires_at' => $until, 'updated_at' => now()]);
        });

        return response()->json(['success' => true, 'data' => $profile->fresh()]);
    }
}
