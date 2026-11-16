<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Social Media Management & Growth group for Online Services (Clive, Nov 2026):
 * growth options per platform plus website and app traffic. Providers describe
 * how they deliver the work in their own listing.
 */
return new class extends Migration
{
    private const GROUP = ['social-media-growth', 'Social Media & Growth', '📣', 8,
        'Social media management, page and group growth, and website or app traffic'];

    /** child slug => [name, sort] */
    private const CHILDREN = [
        'page-growth' => ['Page Growth', 1],
        'group-growth' => ['Group Growth', 2],
        'facebook-growth' => ['Facebook Growth', 3],
        'instagram-growth' => ['Instagram Growth', 4],
        'tiktok-growth' => ['TikTok Growth', 5],
        'youtube-growth' => ['YouTube Growth', 6],
        'x-growth' => ['X (Twitter) Growth', 7],
        'other-platform-growth' => ['Other Platforms Growth', 8],
        'web-traffic' => ['Website Traffic', 9],
        'app-traffic' => ['App Traffic', 10],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('service_categories')) {
            return;
        }

        $now = now();
        [$slug, $name, $icon, $sort, $description] = self::GROUP;

        $groupValues = ['parent_id' => null, 'name' => $name, 'icon' => $icon, 'sort_order' => $sort,
            'description' => $description, 'is_active' => true, 'updated_at' => $now];
        if (DB::table('service_categories')->where('slug', $slug)->exists()) {
            DB::table('service_categories')->where('slug', $slug)->update($groupValues);
        } else {
            DB::table('service_categories')->insert($groupValues + ['slug' => $slug, 'created_at' => $now]);
        }
        $groupId = DB::table('service_categories')->where('slug', $slug)->value('id');

        foreach (self::CHILDREN as $childSlug => [$childName, $childSort]) {
            $values = ['parent_id' => $groupId, 'name' => $childName, 'sort_order' => $childSort,
                'is_active' => true, 'updated_at' => $now];
            if (DB::table('service_categories')->where('slug', $childSlug)->exists()) {
                DB::table('service_categories')->where('slug', $childSlug)->update($values);
            } else {
                DB::table('service_categories')->insert($values + ['slug' => $childSlug, 'icon' => null, 'created_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('service_categories')) {
            return;
        }
        DB::table('service_categories')
            ->whereIn('slug', array_merge([self::GROUP[0]], array_keys(self::CHILDREN)))
            ->update(['is_active' => false]);
    }
};
