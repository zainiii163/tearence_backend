<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerPromoCredit;
use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three-tier membership (Clive, Oct 2026).
 *
 * - Basic / Standard / Premium, paid monthly or yearly through the dashboard.
 * - Every month the plan's advert allowance (paid / promoted / featured / sponsored) is granted
 *   as promo credits, which the existing posting checkouts already accept instead of payment.
 * - Templates, calculators and marketing tools unlock per plan; subscribers get advert slots
 *   on their business page.
 *
 * user_subscriptions.user_id holds the customer_id (JWT accounts are customers).
 */
class SubscriptionMembershipService
{
    public const CYCLES = ['monthly', 'yearly'];

    private const CREDIT_TIERS = [
        'paid_posts' => 'paid',
        'promoted_posts' => 'promoted',
        'featured_posts' => 'featured',
        'sponsored_posts' => 'sponsored',
        'banner_posts' => 'banner',
    ];

    /** How long an advert posted with a membership credit stays up. */
    private const CREDIT_AD_DAYS = 30;

    public function activeFor(int $customerId): ?UserSubscription
    {
        if (! Schema::hasTable('user_subscriptions')) {
            return null;
        }

        return UserSubscription::query()
            ->where('user_id', $customerId)
            ->whereIn('status', ['active', 'cancelled']) // cancelled keeps access until it ends
            ->where('expires_at', '>', now())
            ->with('plan')
            ->latest('expires_at')
            ->first();
    }

    public function priceFor(SubscriptionPlan $plan, string $cycle): float
    {
        return $cycle === 'yearly' && $plan->price_yearly !== null
            ? (float) $plan->price_yearly
            : (float) $plan->price;
    }

    /** Features the customer's current plan unlocks (all false without a membership). */
    public function features(?UserSubscription $sub): array
    {
        $plan = $sub?->plan;

        return [
            'templates' => (bool) ($plan->templates ?? false),
            'calculators' => (bool) ($plan->calculators ?? false),
            'marketing_tools' => (bool) ($plan->marketing_toolkit ?? false),
            'business_page_ads' => (int) ($plan->business_page_ads ?? 0),
            'banner_posts' => (int) ($plan->banner_posts ?? 0),
        ];
    }

    public function hasFeature(int $customerId, string $feature): bool
    {
        return (bool) ($this->features($this->activeFor($customerId))[$feature] ?? false);
    }

    /**
     * Start (or replace) a membership after the payment has been verified.
     */
    /**
     * Applies a verified payment to a membership exactly once. The same payment can reach us twice (the app
     * confirms it and Stripe's webhook reports it), and a second run must not add another month.
     * Returns the membership and whether this payment had already been applied.
     *
     * @return array{0: UserSubscription, 1: bool}
     */
    public function applyVerifiedPayment(Customer $customer, SubscriptionPlan $plan, string $cycle, array $payment): array
    {
        $paymentId = (string) ($payment['payment_id'] ?? '');

        return DB::transaction(function () use ($customer, $plan, $cycle, $payment, $paymentId) {
            $reference = $paymentId !== ''
                ? \App\Models\VerifiedPaymentReference::where('payment_id', $paymentId)->lockForUpdate()->first()
                : null;

            // Already applied: recorded on the payment, or this payment id sits on one of the customer's memberships
            $appliedId = $reference?->meta['applied_subscription_id'] ?? null;
            $existing = $appliedId
                ? UserSubscription::query()->with('plan')->find($appliedId)
                : ($paymentId !== ''
                    ? UserSubscription::query()->with('plan')->where('user_id', $customer->customer_id)->where('payment_id', $paymentId)->first()
                    : null);
            if ($existing) {
                return [$existing, true];
            }

            $sub = $this->subscribe($customer, $plan, $cycle, $payment);

            if ($reference) {
                $reference->update(['meta' => array_merge((array) $reference->meta, ['applied_subscription_id' => $sub->id])]);
            }

            return [$sub, false];
        });
    }

    public function subscribe(Customer $customer, SubscriptionPlan $plan, string $cycle, array $payment): UserSubscription
    {
        $cycle = in_array($cycle, self::CYCLES, true) ? $cycle : 'monthly';
        $start = CarbonImmutable::now();
        $end = $cycle === 'yearly' ? $start->addYear() : $start->addMonth();

        // Renewing the same plan and billing adds the paid time on top of what is left
        $current = $this->activeFor((int) $customer->customer_id);
        if ($current && (int) $current->plan_id === (int) $plan->id && ($current->billing_cycle ?: 'monthly') === $cycle) {
            $from = CarbonImmutable::parse($current->expires_at);
            $current->update([
                'status' => 'active',
                'cancelled_at' => null,
                'expires_at' => $cycle === 'yearly' ? $from->addYear() : $from->addMonth(),
                'payment_id' => $payment['payment_id'] ?? $current->payment_id,
                'payment_method' => $payment['payment_method'] ?? $current->payment_method,
                'amount_paid' => (float) $current->amount_paid + $this->priceFor($plan, $cycle),
            ]);

            return $current->fresh('plan');
        }

        return DB::transaction(function () use ($customer, $plan, $cycle, $payment, $start, $end) {
            // One membership at a time: switching plan ends the old one and its unused credits
            $old = UserSubscription::query()->where('user_id', $customer->customer_id)
                ->whereIn('status', ['active', 'cancelled'])->where('expires_at', '>', now())->get();
            foreach ($old as $o) {
                $o->update(['status' => 'expired', 'expires_at' => now()]);
                CustomerPromoCredit::query()->where('user_subscription_id', $o->id)
                    ->where('quantity_remaining', '>', 0)->update(['expires_at' => now()]);
            }

            $sub = UserSubscription::create([
                'user_id' => $customer->customer_id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'billing_cycle' => $cycle,
                'starts_at' => $start,
                'expires_at' => $end,
                'payment_id' => $payment['payment_id'] ?? null,
                'payment_method' => $payment['payment_method'] ?? null,
                'amount_paid' => $this->priceFor($plan, $cycle),
                'currency' => $plan->currency ?: 'USD',
            ]);

            $this->ensureMonthlyCredits($sub->setRelation('plan', $plan));

            return $sub;
        });
    }

    public function ensureMonthlyCreditsForCustomerId(int $customerId): void
    {
        $sub = $this->activeFor($customerId);
        if ($sub) {
            $this->ensureMonthlyCredits($sub);
        }
    }

    /**
     * Grant the allowance for the current monthly period once. Yearly members get a fresh
     * allowance each month; unused credits expire at the end of their month.
     */
    public function ensureMonthlyCredits(UserSubscription $sub, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $plan = $sub->plan;
        if (! $plan || $sub->expires_at === null || $sub->expires_at->lte($now) || ! Schema::hasTable('customer_promo_credits')) {
            return;
        }

        [$periodStart, $periodEnd] = $this->currentPeriod($sub, $now);
        if ($sub->credits_granted_through && CarbonImmutable::parse($sub->credits_granted_through)->gte($periodStart)) {
            $this->ensureBannerCredit($sub, $periodStart, $periodEnd);

            return;
        }

        DB::transaction(function () use ($sub, $plan, $periodStart, $periodEnd) {
            // Re-check under lock so two requests cannot both grant the same month
            $locked = UserSubscription::query()->whereKey($sub->id)->lockForUpdate()->first();
            if ($locked->credits_granted_through && CarbonImmutable::parse($locked->credits_granted_through)->gte($periodStart)) {
                return;
            }

            foreach (self::CREDIT_TIERS as $column => $tier) {
                $qty = (int) ($plan->{$column} ?? 0);
                if ($qty < 1) {
                    continue;
                }
                CustomerPromoCredit::create([
                    'customer_id' => $sub->user_id,
                    'code_snapshot' => "membership:{$plan->slug}:".$periodStart->toDateString(),
                    'platform' => 'wwa',
                    'tier' => $tier,
                    'quantity_total' => $qty,
                    'quantity_remaining' => $qty,
                    'duration_days' => self::CREDIT_AD_DAYS,
                    'source' => 'subscription',
                    'expires_at' => $periodEnd,
                    'user_subscription_id' => $sub->id,
                ]);
            }

            $locked->update(['credits_granted_through' => $periodStart]);
            $sub->credits_granted_through = $periodStart;
        });
    }

    /**
     * Members whose month was granted before banners were part of the plan still get this month's banner credit.
     */
    private function ensureBannerCredit(UserSubscription $sub, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): void
    {
        $qty = (int) ($sub->plan->banner_posts ?? 0);
        if ($qty < 1) {
            return;
        }

        $code = "membership:{$sub->plan->slug}:".$periodStart->toDateString();
        DB::transaction(function () use ($sub, $qty, $code, $periodEnd) {
            // Lock the membership row so two requests cannot both create the credit
            UserSubscription::query()->whereKey($sub->id)->lockForUpdate()->first();
            $exists = CustomerPromoCredit::query()
                ->where('user_subscription_id', $sub->id)
                ->where('tier', 'banner')
                ->where('code_snapshot', $code)
                ->exists();
            if ($exists) {
                return;
            }
            CustomerPromoCredit::create([
                'customer_id' => $sub->user_id,
                'code_snapshot' => $code,
                'platform' => 'wwa',
                'tier' => 'banner',
                'quantity_total' => $qty,
                'quantity_remaining' => $qty,
                'duration_days' => self::CREDIT_AD_DAYS,
                'source' => 'subscription',
                'expires_at' => $periodEnd,
                'user_subscription_id' => $sub->id,
            ]);
        });
    }

    /** [start, end) of the monthly allowance period containing $now. */
    public function currentPeriod(UserSubscription $sub, CarbonImmutable $now): array
    {
        $start = CarbonImmutable::parse($sub->starts_at);
        $months = max(0, (int) floor($start->floatDiffInMonths($now)));
        $periodStart = $start->addMonthsNoOverflow($months);
        if ($periodStart->gt($now)) {
            $periodStart = $start->addMonthsNoOverflow(max(0, $months - 1));
        }
        $periodEnd = $periodStart->addMonthNoOverflow();
        $expires = CarbonImmutable::parse($sub->expires_at);

        return [$periodStart, $periodEnd->gt($expires) ? $expires : $periodEnd];
    }

    /** This month's allowance left, per tier. */
    public function allowance(UserSubscription $sub): array
    {
        $rows = CustomerPromoCredit::query()
            ->where('user_subscription_id', $sub->id)
            ->where('expires_at', '>', now())
            ->get();

        $out = [];
        foreach (self::CREDIT_TIERS as $column => $tier) {
            $total = (int) ($sub->plan->{$column} ?? 0);
            if ($total < 1) {
                continue;
            }
            $out[] = [
                'tier' => $tier,
                'total' => $total,
                'remaining' => (int) $rows->where('tier', $tier)->sum('quantity_remaining'),
            ];
        }

        return $out;
    }

    public function format(?UserSubscription $sub): ?array
    {
        if (! $sub) {
            return null;
        }
        $this->ensureMonthlyCredits($sub);
        [$periodStart, $periodEnd] = $this->currentPeriod($sub, CarbonImmutable::now());

        return [
            'id' => $sub->id,
            'plan' => $this->formatPlan($sub->plan),
            'status' => $sub->status,
            'billing_cycle' => $sub->billing_cycle ?: 'monthly',
            'starts_at' => optional($sub->starts_at)->toIso8601String(),
            'expires_at' => optional($sub->expires_at)->toIso8601String(),
            'renews' => $sub->status === 'active',
            'allowance' => $this->allowance($sub),
            'allowance_resets_at' => $periodEnd->toIso8601String(),
            'features' => $this->features($sub),
        ];
    }

    public function formatPlan(?SubscriptionPlan $plan): ?array
    {
        if (! $plan) {
            return null;
        }

        return [
            'id' => $plan->id,
            'slug' => $plan->slug,
            'name' => $plan->name,
            'description' => $plan->description,
            'currency' => $plan->currency ?: 'USD',
            'price_monthly' => (float) $plan->price,
            'price_yearly' => $plan->price_yearly !== null ? (float) $plan->price_yearly : null,
            'monthly_allowance' => [
                'paid' => (int) $plan->paid_posts,
                'promoted' => (int) $plan->promoted_posts,
                'featured' => (int) $plan->featured_posts,
                'sponsored' => (int) $plan->sponsored_posts,
                'banner' => (int) ($plan->banner_posts ?? 0),
            ],
            'templates' => (bool) $plan->templates,
            'calculators' => (bool) $plan->calculators,
            'marketing_tools' => (bool) $plan->marketing_toolkit,
            'business_page_ads' => (int) $plan->business_page_ads,
            'banner_posts' => (int) ($plan->banner_posts ?? 0),
            'monthly_posts' => $plan->monthly_posts !== null ? (int) $plan->monthly_posts : null,
        ];
    }
}
