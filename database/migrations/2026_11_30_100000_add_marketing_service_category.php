<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a "Marketing" group to Online Services (Clive, Nov 2026), next to Digital Marketing.
 * Digital Marketing keeps online channels (SEO, ads, email); Marketing covers strategy,
 * affiliate and influencer work, lead generation, research and PR.
 * Safe to run twice: rows are matched by slug.
 */
return new class extends Migration
{
    private const GROUP = ['marketing', 'Marketing', '🎯', 4, 'Strategy, affiliate and influencer marketing, lead generation, research and PR'];

    /** child slug => [name, sort] */
    private const CHILDREN = [
        'marketing-strategy' => ['Marketing Strategy & Consulting', 1],
        'affiliate-marketing' => ['Affiliate Marketing', 2],
        'influencer-marketing' => ['Influencer Marketing', 3],
        'lead-generation' => ['Lead Generation', 4],
        'market-research' => ['Market Research', 5],
        'public-relations' => ['PR & Press Releases', 6],
    ];

    /** Groups after Marketing move down one place so the tiles keep a clean order. */
    private const LATER_GROUPS = [
        'writing-translation' => 5,
        'video-animation' => 6,
        'ai-services' => 7,
        'business-support' => 8,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('service_categories')) {
            return;
        }

        $now = now();
        [$slug, $name, $icon, $sort, $description] = self::GROUP;

        $values = ['parent_id' => null, 'name' => $name, 'icon' => $icon, 'sort_order' => $sort,
            'description' => $description, 'is_active' => true, 'updated_at' => $now];
        if (DB::table('service_categories')->where('slug', $slug)->exists()) {
            DB::table('service_categories')->where('slug', $slug)->update($values);
        } else {
            DB::table('service_categories')->insert($values + ['slug' => $slug, 'created_at' => $now]);
        }
        $groupId = DB::table('service_categories')->where('slug', $slug)->value('id');

        foreach (self::CHILDREN as $childSlug => [$childName, $childSort]) {
            $childValues = ['parent_id' => $groupId, 'name' => $childName, 'sort_order' => $childSort,
                'is_active' => true, 'updated_at' => $now];
            if (DB::table('service_categories')->where('slug', $childSlug)->exists()) {
                DB::table('service_categories')->where('slug', $childSlug)->update($childValues);
            } else {
                DB::table('service_categories')->insert($childValues + ['slug' => $childSlug, 'icon' => null, 'created_at' => $now]);
            }
        }

        foreach (self::LATER_GROUPS as $laterSlug => $laterSort) {
            DB::table('service_categories')->where('slug', $laterSlug)->whereNull('parent_id')
                ->update(['sort_order' => $laterSort]);
        }
    }

    public function down(): void
    {
        // Leave the category in place: services may already be listed under it.
    }
};
