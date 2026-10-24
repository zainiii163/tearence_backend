<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Online Services categories regrouped like Fiverr / PeoplePerHour (Clive, Oct 2026):
 * 12 top-level tiles become 7 groups with sub-categories. Existing slugs are kept so
 * listings and links stay valid; merged categories move their services first.
 */
return new class extends Migration
{
    /** slug => [name, icon, sort] */
    private const GROUPS = [
        'graphic-design' => ['Graphics & Design', '🎨', 1, 'Logos, branding, illustration, UI/UX and print'],
        'programming-tech' => ['Programming & Tech', '💻', 2, 'Websites, WordPress, apps, software and IT support'],
        'digital-marketing' => ['Digital Marketing', '📈', 3, 'SEO, social media, email, content and paid ads'],
        'writing-translation' => ['Writing & Translation', '✍️', 4, 'Books, editing, proofreading, articles and translation'],
        'video-animation' => ['Video & Animation', '🎬', 5, 'Video editing, animation and motion graphics'],
        'ai-services' => ['AI Services', '🤖', 6, 'Chatbots, automation and AI tools'],
        'business-support' => ['Business', '💼', 7, 'Virtual assistants, admin and business support'],
    ];

    /** child slug => [group slug, name, sort] */
    private const CHILDREN = [
        'logo-design' => ['graphic-design', 'Logo Design', 1],
        'branding' => ['graphic-design', 'Brand Identity', 2],
        'illustration' => ['graphic-design', 'Illustration', 3],
        'ui-ux-design' => ['graphic-design', 'UI/UX Design', 4],
        'print-design' => ['graphic-design', 'Print Design', 5],
        'book-cover-design' => ['graphic-design', 'Book Covers', 6],

        'web-development' => ['programming-tech', 'Website Development', 1],
        'wordpress' => ['programming-tech', 'WordPress', 2],
        'app-software' => ['programming-tech', 'Apps & Software', 3],
        'it-consultancy' => ['programming-tech', 'IT Support & Consultancy', 4],

        'seo' => ['digital-marketing', 'SEO', 1],
        'social-media-marketing' => ['digital-marketing', 'Social Media Marketing', 2],
        'google-ads' => ['digital-marketing', 'Google Ads & PPC', 3],
        'social-ads' => ['digital-marketing', 'Social Media Ads', 4],
        'email-marketing' => ['digital-marketing', 'Email Marketing', 5],
        'content-marketing' => ['digital-marketing', 'Content Marketing', 6],

        'book-writing' => ['writing-translation', 'Book Writing & Ghostwriting', 1],
        'book-editing' => ['writing-translation', 'Editing & Proofreading', 2],
        'book-formatting' => ['writing-translation', 'Book Formatting', 3],
        'writing-content' => ['writing-translation', 'Articles & Blog Posts', 4],
        'translation' => ['writing-translation', 'Translation', 5],

        'video-editing' => ['video-animation', 'Video Editing', 1],
        'animation' => ['video-animation', 'Animation & Motion Graphics', 2],
        'explainer-videos' => ['video-animation', 'Explainer & Promo Videos', 3],

        'ai-chatbots' => ['ai-services', 'AI Chatbots & Agents', 1],
        'ai-automation' => ['ai-services', 'AI Automation', 2],
        'ai-content' => ['ai-services', 'AI Images & Content', 3],

        'virtual-assistants' => ['business-support', 'Virtual Assistants', 1],
        'business-plans' => ['business-support', 'Business Plans & Consulting', 2],
        'data-entry' => ['business-support', 'Data Entry & Admin', 3],
    ];

    /** merged slug => slug it now lives under */
    private const MERGED = [
        'logo-brand-identity' => 'branding',
        'logo-icon-design' => 'logo-design',
        'logo-redesign' => 'logo-design',
        'wordpress-themes' => 'wordpress',
        'wordpress-plugins' => 'wordpress',
        'wordpress-customization' => 'wordpress',
        'ppc' => 'google-ads',
        'advertising' => 'digital-marketing',
        'ghostwriting' => 'book-writing',
        'proofreading' => 'book-editing',
        'photography-video' => 'video-animation',
        'it-computing' => 'programming-tech',
        'marketing-seo' => 'seo',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('service_categories')) {
            return;
        }

        $now = now();
        $idOf = fn (string $slug) => DB::table('service_categories')->where('slug', $slug)->value('id');

        foreach (self::GROUPS as $slug => [$name, $icon, $sort, $description]) {
            $values = ['parent_id' => null, 'name' => $name, 'icon' => $icon, 'sort_order' => $sort,
                'description' => $description, 'is_active' => true, 'updated_at' => $now];
            if ($idOf($slug)) {
                DB::table('service_categories')->where('slug', $slug)->update($values);
            } else {
                DB::table('service_categories')->insert($values + ['slug' => $slug, 'created_at' => $now]);
            }
        }

        foreach (self::CHILDREN as $slug => [$group, $name, $sort]) {
            $values = ['parent_id' => $idOf($group), 'name' => $name, 'sort_order' => $sort,
                'is_active' => true, 'updated_at' => $now];
            if ($idOf($slug)) {
                DB::table('service_categories')->where('slug', $slug)->update($values);
            } else {
                DB::table('service_categories')->insert($values + ['slug' => $slug, 'icon' => null, 'created_at' => $now]);
            }
        }

        foreach (self::MERGED as $old => $into) {
            $oldId = $idOf($old);
            if (! $oldId) {
                continue;
            }
            if (Schema::hasTable('services')) {
                DB::table('services')->where('category_id', $oldId)->update(['category_id' => $idOf($into)]);
            }
            DB::table('service_categories')->where('id', $oldId)->update(['is_active' => false, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Merged services cannot be split back reliably; categories stay regrouped.
    }
};
