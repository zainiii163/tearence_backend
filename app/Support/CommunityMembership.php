<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Social Hub membership rules: members take part (post, comment, review);
 * followers only see a community's trending posts in their Following feed.
 * IDs are users.user_id (see CommunityAuthHelper::usersUserId).
 */
class CommunityMembership
{
    public static function findCommunity(string $idOrSlug): ?Community
    {
        return Community::where('community_id', $idOrSlug)->orWhere('slug', $idOrSlug)->first();
    }

    public static function isMember(?int $usersUserId, string $communityId): bool
    {
        if (! $usersUserId) {
            return false;
        }

        return CommunityMember::where('community_id', $communityId)->where('user_id', $usersUserId)->exists()
            || Community::where('community_id', $communityId)->where('created_by', $usersUserId)->exists();
    }

    /** Community ids (from the given list) the user has joined or created. */
    public static function memberOf(?int $usersUserId, array $communityIds): array
    {
        if (! $usersUserId || ! $communityIds) {
            return [];
        }

        $joined = CommunityMember::where('user_id', $usersUserId)
            ->whereIn('community_id', $communityIds)
            ->pluck('community_id')
            ->all();
        $created = Community::where('created_by', $usersUserId)
            ->whereIn('community_id', $communityIds)
            ->pluck('community_id')
            ->all();

        return array_values(array_unique(array_merge($joined, $created)));
    }

    /** Viewer state for one or many communities: is_joined / is_following / is_liked. */
    public static function viewerFlags(?int $usersUserId, array $communityIds): array
    {
        $flags = array_fill_keys($communityIds, ['is_joined' => false, 'is_following' => false, 'is_liked' => false]);
        if (! $usersUserId || ! $communityIds) {
            return $flags;
        }

        foreach (self::memberOf($usersUserId, $communityIds) as $id) {
            $flags[$id]['is_joined'] = true;
        }
        if (Schema::hasTable('community_follows')) {
            foreach (DB::table('community_follows')->where('user_id', $usersUserId)->whereIn('community_id', $communityIds)->pluck('community_id') as $id) {
                $flags[$id]['is_following'] = true;
            }
        }
        if (Schema::hasTable('community_likes')) {
            foreach (DB::table('community_likes')->where('user_id', $usersUserId)->whereIn('community_id', $communityIds)->pluck('community_id') as $id) {
                $flags[$id]['is_liked'] = true;
            }
        }

        return $flags;
    }

    /**
     * Posts a follower (not member) gets to see: the community's top posts by engagement
     * over the last 60 days.
     */
    public static function trendingPostIds(array $communityIds, int $perCommunity = 5): array
    {
        if (! $communityIds) {
            return [];
        }

        $ids = [];
        foreach (array_slice($communityIds, 0, 100) as $communityId) {
            $ids = array_merge($ids, DB::table('community_posts as p')
                ->join('community_post_communities as pc', 'pc.post_id', '=', 'p.post_id')
                ->where('pc.community_id', $communityId)
                ->whereNull('p.deleted_at')
                ->where('p.created_at', '>=', now()->subDays(60))
                ->orderByRaw('(COALESCE(p.reactions_count, 0) * 2 + COALESCE(p.comments_count, 0) * 3 + COALESCE(p.views_count, 0) * 0.05) DESC')
                ->limit($perCommunity)
                ->pluck('p.post_id')
                ->all());
        }

        return array_values(array_unique($ids));
    }
}
