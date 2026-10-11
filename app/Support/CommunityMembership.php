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

    /**
     * Who may post in a community: on pages only the owner / page admins (they protect their
     * reputation); in groups any member.
     */
    public static function canPost(?int $usersUserId, Community $community): bool
    {
        if (! $usersUserId) {
            return false;
        }
        if ((int) $community->created_by === $usersUserId) {
            return true;
        }
        if ($community->isPage()) {
            return CommunityMember::where('community_id', $community->community_id)
                ->where('user_id', $usersUserId)
                ->whereIn('role', ['admin', 'moderator'])
                ->exists();
        }

        return self::isMember($usersUserId, $community->community_id);
    }

    /** Ids of pages (not groups) among the given communities. */
    public static function pageIds(array $communityIds): array
    {
        if (! $communityIds || ! Schema::hasColumn('communities', 'kind')) {
            return [];
        }

        return Community::whereIn('community_id', $communityIds)->where('kind', Community::KIND_PAGE)->pluck('community_id')->all();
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
    /**
     * Tell members (and, for pages, followers) that a new post went up, in their dashboard
     * notifications. Group followers only get trending posts, so they are not notified.
     */
    public static function notifyNewPost(Community $community, string $postId, ?string $title, int $authorUsersId, int $limit = 1000): int
    {
        try {
            if (! Schema::hasTable('customer_notifications')) {
                return 0;
            }

            $userIds = CommunityMember::where('community_id', $community->community_id)->pluck('user_id')->all();
            if ($community->created_by) {
                $userIds[] = (int) $community->created_by;
            }
            if ($community->isPage() && Schema::hasTable('community_follows')) {
                $userIds = array_merge($userIds, DB::table('community_follows')->where('community_id', $community->community_id)->pluck('user_id')->all());
            }
            $userIds = array_values(array_diff(array_unique(array_map('intval', $userIds)), [$authorUsersId]));
            if (! $userIds) {
                return 0;
            }

            // Social Hub ids are users.user_id; dashboard notifications are per customer (matched by email)
            $customerIds = DB::table('users')
                ->join('customer', 'customer.email', '=', 'users.email')
                ->whereIn('users.user_id', array_slice($userIds, 0, $limit))
                ->distinct()
                ->pluck('customer.customer_id')
                ->all();
            if (! $customerIds) {
                return 0;
            }

            $now = now();
            $label = $community->isPage() ? 'page' : 'group';
            $message = $title ? \Illuminate\Support\Str::limit($title, 200) : "There is a new post in the {$label}.";
            $data = json_encode([
                'url' => '/community/'.($community->slug ?: $community->community_id),
                'community_id' => $community->community_id,
                'post_id' => $postId,
            ]);
            $rows = array_map(fn ($cid) => [
                'customer_id' => $cid,
                'type' => 'community',
                'title' => \Illuminate\Support\Str::limit('New post in '.$community->name, 250),
                'message' => $message,
                'data' => $data,
                'created_at' => $now,
                'updated_at' => $now,
            ], $customerIds);
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('customer_notifications')->insert($chunk);
            }

            return count($rows);
        } catch (\Throwable $e) {
            \Log::warning('Community post notifications failed', ['community_id' => $community->community_id, 'error' => $e->getMessage()]);

            return 0;
        }
    }
}
