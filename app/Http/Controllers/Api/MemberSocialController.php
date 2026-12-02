<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models;
use App\Services\PublicSeoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MemberSocialController extends Controller
{
    private const SOURCES = [
        'vehicles' => [Models\Vehicle::class, 'user_id', false],
        'property' => [Models\Property::class, 'user_id', false],
        'buy-sell' => [Models\BuySellAdvert::class, 'user_id', false],
        'services' => [Models\Service::class, 'user_id', true],
        'books' => [Models\Book::class, 'user_id', true],
        'jobs' => [Models\Job::class, 'user_id', false],
        'job-seekers' => [Models\JobSeeker::class, 'user_id', false],
        'events-venues' => [Models\EventsVenuesAdvert::class, 'user_id', false],
        'resorts-travel' => [Models\ResortsTravel::class, 'user_id', false],
        'images' => [Models\ImagesAdvert::class, 'user_id', true],
        'software' => [Models\BusinessTemplate::class, 'user_id', false],
        'funding' => [Models\FundingProject::class, 'customer_id', false],
        'donations' => [Models\Donation::class, 'user_id', false],
        'featured' => [Models\FeaturedAdvert::class, 'customer_id', false],
        'sponsored' => [Models\SponsoredAdvert::class, 'created_by', false],
        'promoted' => [Models\PromotedAdvert::class, 'user_id', true],
        'stores' => [Models\CustomerStore::class, 'customer_id', false],
        'business' => [Models\CustomerBusiness::class, 'customer_id', false],
        'affiliates' => [Models\BusinessAffiliateOffer::class, 'user_id', false],
    ];

    private const PLATFORMS = ['facebook', 'reddit', 'twitter', 'linkedin', 'youtube', 'instagram', 'tiktok', 'website'];

    private const HOSTS = ['facebook' => ['facebook.com', 'fb.com'], 'reddit' => ['reddit.com'], 'twitter' => ['x.com', 'twitter.com'], 'linkedin' => ['linkedin.com'], 'youtube' => ['youtube.com', 'youtu.be'], 'instagram' => ['instagram.com'], 'tiktok' => ['tiktok.com']];

    public function mine()
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Models\Customer, 401);

        return response()->json(['data' => $this->profile($customer)]);
    }

    public function update(Request $request)
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Models\Customer, 401);
        $data = $request->validate([
            'display_name' => 'required|string|max:120', 'social_links' => 'present|array|max:12',
            'social_links.*.platform' => ['required', Rule::in(self::PLATFORMS)],
            'social_links.*.url' => 'required|url:http,https|max:500',
        ]);
        foreach ($data['social_links'] as $link) {
            $host = strtolower(parse_url($link['url'], PHP_URL_HOST) ?? '');
            abort_if(parse_url($link['url'], PHP_URL_USER) !== null || parse_url($link['url'], PHP_URL_PASS) !== null, 422, 'Links must not contain credentials.');
            if (isset(self::HOSTS[$link['platform']])) {
                $valid = collect(self::HOSTS[$link['platform']])->contains(fn ($domain) => $host === $domain || str_ends_with($host, '.'.$domain));
                abort_unless($valid, 422, 'The link must belong to the selected social platform.');
            }
        }
        DB::table('member_public_profiles')->updateOrInsert(['customer_id' => $customer->customer_id], ['display_name' => $data['display_name'], 'social_links' => json_encode(array_values(array_map(fn ($link) => ['platform' => $link['platform'], 'url' => $link['url']], $data['social_links']))), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $this->profile($customer)]);
    }

    public function show(int $id)
    {
        abort_unless(DB::table('member_public_profiles')->where('customer_id', $id)->exists(), 404);

        return response()->json(['data' => $this->profile(Models\Customer::findOrFail($id))]);
    }

    public function owner(Request $request, PublicSeoService $seo)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(self::SOURCES))], 'id' => 'required|string|max:200']);
        [$class, $column, $usersKey] = self::SOURCES[$data['type']];
        $model = new $class;
        $query = in_array($class, [Models\CustomerStore::class, Models\CustomerBusiness::class], true) ? $class::query()->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status')) : $seo->eligible($class);
        if ($class === Models\ImagesAdvert::class) {
            $query->verified();
        }
        $query->where(function ($q) use ($model, $data) {
            $q->where($model->getKeyName(), $data['id']);
            if (\Schema::hasColumn($model->getTable(), 'slug')) {
                $q->orWhere('slug', $data['id']);
            }
        });
        $listing = $query->firstOrFail();
        $owner = $listing->$column;
        if ($usersKey) {
            $email = DB::table('users')->where('user_id', $owner)->value('email');
            $customer = $email ? Models\Customer::where('email', $email)->first() : null;
        } else {
            $customer = Models\Customer::find($owner);
        }
        abort_unless($customer, 404);
        $profile = $this->profile($customer);
        if (! DB::table('member_public_profiles')->where('customer_id', $customer->customer_id)->exists()) {
            $prefixes = ['vehicles' => '/vehicles/', 'property' => '/property/', 'buy-sell' => '/item/', 'services' => '/services/', 'books' => '/books/', 'jobs' => '/jobs/', 'job-seekers' => '/jobs/seekers/', 'events-venues' => '/events-venues/', 'resorts-travel' => '/resorts-travel/', 'images' => '/images/', 'software' => '/software/', 'funding' => '/funding/project/', 'donations' => '/donations/', 'featured' => '/featured-adverts/', 'sponsored' => '/sponsored-adverts/', 'promoted' => '/promoted-adverts/', 'stores' => '/store/', 'business' => '/business/', 'affiliates' => '/affiliates/offer/'];
            $profile['wwa_path'] = $prefixes[$data['type']].($listing->slug ?: $listing->getKey());
            $profile['display_name'] = $customer->first_name;
        }

        return response()->json(['data' => $profile]);
    }

    private function profile(Models\Customer $customer): array
    {
        $saved = DB::table('member_public_profiles')->where('customer_id', $customer->customer_id)->first();

        return ['id' => $customer->customer_id, 'display_name' => $saved?->display_name ?: trim($customer->first_name.' '.$customer->last_name), 'wwa_path' => '/members/'.$customer->customer_id, 'social_links' => $saved ? json_decode($saved->social_links, true) : []];
    }
}
