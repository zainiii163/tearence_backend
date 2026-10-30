<?php

namespace App\Support;

/**
 * Job titles a business can give team members (Clive, Oct 2026): marketing team and
 * social media team roles, each with a default access level for the business dashboard.
 * Access levels map onto staff_management.role: admin, editor, viewer.
 */
class BusinessTeamRoles
{
    public const TEAMS = [
        'marketing' => [
            'label' => 'Marketing team',
            'titles' => [
                'brand_manager' => 'Brand Manager',
                'marketing_manager' => 'Marketing Manager',
                'email_marketing_manager' => 'Email Marketing Manager',
                'content_manager' => 'Content Manager',
                'seo_manager' => 'SEO Manager',
                'advertising_manager' => 'Advertising Manager',
            ],
        ],
        'social_media' => [
            'label' => 'Social media team',
            'titles' => [
                'social_media_manager' => 'Social Media Manager',
                'instagram_manager' => 'Instagram Manager',
                'twitter_manager' => 'Twitter / X Manager',
                'linkedin_manager' => 'LinkedIn Manager',
                'reddit_manager' => 'Reddit Manager',
                'facebook_manager' => 'Facebook Manager',
                'youtube_manager' => 'YouTube Manager',
                'tiktok_manager' => 'TikTok Manager',
            ],
        ],
        'operations' => [
            'label' => 'Operations & sales',
            'titles' => [
                'sales_manager' => 'Sales Manager',
                'customer_support' => 'Customer Support',
                'publishing_manager' => 'Publishing / Books Manager',
                'finance_manager' => 'Finance Manager',
                'general_manager' => 'General Manager',
            ],
        ],
    ];

    /** Titles that start with full management access; everyone else starts as an editor. */
    private const ADMIN_TITLES = ['general_manager', 'marketing_manager', 'brand_manager'];

    public static function catalog(): array
    {
        $out = [];
        foreach (self::TEAMS as $key => $team) {
            $titles = [];
            foreach ($team['titles'] as $slug => $label) {
                $titles[] = ['value' => $slug, 'label' => $label, 'default_access' => self::defaultAccess($slug)];
            }
            $out[] = ['value' => $key, 'label' => $team['label'], 'titles' => $titles];
        }

        return $out;
    }

    public static function teamOf(?string $title): ?string
    {
        foreach (self::TEAMS as $key => $team) {
            if ($title && isset($team['titles'][$title])) {
                return $key;
            }
        }

        return null;
    }

    public static function label(?string $title): ?string
    {
        $team = self::teamOf($title);

        return $team ? self::TEAMS[$team]['titles'][$title] : null;
    }

    public static function isValid(?string $title): bool
    {
        return self::teamOf($title) !== null;
    }

    public static function defaultAccess(string $title): string
    {
        return in_array($title, self::ADMIN_TITLES, true) ? 'admin' : 'editor';
    }
}
