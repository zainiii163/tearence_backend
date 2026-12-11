<?php

namespace App\Http\Controllers\Api;

use App\Helpers\CommunityAuthHelper;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/** Follow / unfollow another Social Hub member. One way, no approval needed. */
class UserFollowController extends Controller
{
    protected function actorId(): ?int
    {
        return CommunityAuthHelper::usersUserId(null, true);
    }

    protected function payload(int $targetId, int $actorId): array
    {
        return [
            'following' => UserFollow::where('follower_id', $actorId)->where('followed_id', $targetId)->exists(),
            'followers_count' => UserFollow::where('followed_id', $targetId)->count(),
        ];
    }

    public function follow(Request $request, $userId)
    {
        $actorId = $this->actorId();
        if (! $actorId) {
            return response()->json(['success' => false, 'message' => 'Please log in to follow members.'], 401);
        }
        $userId = (int) $userId;
        if ($userId === $actorId) {
            return response()->json(['success' => false, 'message' => 'You cannot follow yourself.'], 422);
        }
        if (! User::where('user_id', $userId)->exists()) {
            return response()->json(['success' => false, 'message' => 'Member not found.'], 422);
        }

        try {
            UserFollow::firstOrCreate(['follower_id' => $actorId, 'followed_id' => $userId]);
        } catch (UniqueConstraintViolationException $e) {
            // A double tap created it a moment ago: same end result.
        }

        return response()->json(['success' => true, 'message' => 'You are now following this member.', 'data' => $this->payload($userId, $actorId)]);
    }

    public function unfollow(Request $request, $userId)
    {
        $actorId = $this->actorId();
        if (! $actorId) {
            return response()->json(['success' => false, 'message' => 'Please log in to follow members.'], 401);
        }

        UserFollow::where('follower_id', $actorId)->where('followed_id', (int) $userId)->delete();

        return response()->json(['success' => true, 'message' => 'You unfollowed this member.', 'data' => $this->payload((int) $userId, $actorId)]);
    }

    /**
     * Status for many members in one call (GET /follows/status?ids=1,2,3), so a feed
     * of posts asks once instead of once per post.
     */
    public function status(Request $request)
    {
        $actorId = $this->actorId();
        if (! $actorId) {
            return response()->json(['success' => false, 'message' => 'Please log in to follow members.'], 401);
        }

        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn ($v) => (int) trim($v))
            ->filter(fn ($v) => $v > 0)
            ->unique()
            ->take(100)
            ->values();

        $followed = UserFollow::where('follower_id', $actorId)->whereIn('followed_id', $ids)->pluck('followed_id')->flip();
        $counts = UserFollow::whereIn('followed_id', $ids)->selectRaw('followed_id, count(*) as c')->groupBy('followed_id')->pluck('c', 'followed_id');

        $data = [];
        foreach ($ids as $id) {
            $data[$id] = [
                'following' => $followed->has($id),
                'followers_count' => (int) ($counts[$id] ?? 0),
                'is_self' => $id === $actorId,
            ];
        }

        return response()->json(['success' => true, 'data' => $data]);
    }
}
