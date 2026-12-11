<?php

namespace Tests\Feature;

use App\Helpers\CommunityAuthHelper;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Social Hub: following another member, and the friend request flow around it. */
class MemberFollowAndFriendRequestTest extends TestCase
{
    use DatabaseTransactions;

    private function member(string $first = 'T'): Customer
    {
        return Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => $first, 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
    }

    private function asUser(Customer $c): array
    {
        // Two different JWT users in one test: reset the singletons so the second request reads the second token.
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function makePost(int $authorUserId, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('community_posts')->insert(['post_id' => $id, 'user_id' => $authorUserId, 'post_type' => 'discussion_thread', 'title' => $title, 'content' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_follow_then_unfollow(): void
    {
        $a = $this->member('A');
        $b = $this->member('B');
        $bId = CommunityAuthHelper::usersUserId($b);

        $this->postJson("/api/v1/follows/{$bId}", [], $this->asUser($a))->assertOk()->assertJsonPath('data.following', true)->assertJsonPath('data.followers_count', 1);
        // A double tap is harmless
        $this->postJson("/api/v1/follows/{$bId}", [], $this->asUser($a))->assertOk()->assertJsonPath('data.followers_count', 1);

        $this->deleteJson("/api/v1/follows/{$bId}", [], $this->asUser($a))->assertOk()->assertJsonPath('data.following', false)->assertJsonPath('data.followers_count', 0);
    }

    public function test_cannot_follow_yourself_or_a_missing_member(): void
    {
        $a = $this->member('A');
        $aId = CommunityAuthHelper::usersUserId($a);

        $this->postJson("/api/v1/follows/{$aId}", [], $this->asUser($a))->assertStatus(422)->assertJsonPath('message', 'You cannot follow yourself.');
        $this->postJson('/api/v1/follows/99999999', [], $this->asUser($a))->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_status_for_many_members_in_one_call(): void
    {
        $a = $this->member('A');
        $b = $this->member('B');
        $c = $this->member('C');
        $bId = CommunityAuthHelper::usersUserId($b);
        $cId = CommunityAuthHelper::usersUserId($c);
        $aId = CommunityAuthHelper::usersUserId($a);
        $this->postJson("/api/v1/follows/{$bId}", [], $this->asUser($a))->assertOk();

        $r = $this->getJson("/api/v1/follows/status?ids={$aId},{$bId},{$cId}", $this->asUser($a))->assertOk();
        $r->assertJsonPath("data.{$bId}.following", true)
            ->assertJsonPath("data.{$cId}.following", false)
            ->assertJsonPath("data.{$aId}.is_self", true);
    }

    public function test_following_feed_shows_posts_by_followed_members_only(): void
    {
        $a = $this->member('A');
        $b = $this->member('B');
        $c = $this->member('C');
        $bId = CommunityAuthHelper::usersUserId($b);
        $cId = CommunityAuthHelper::usersUserId($c);
        CommunityAuthHelper::usersUserId($a);
        $this->makePost($bId, 'From followed B');
        $this->makePost($cId, 'From stranger C');

        $this->getJson('/api/v1/community-posts/following', $this->asUser($a))->assertOk()->assertJsonCount(0, 'data.data');

        $this->postJson("/api/v1/follows/{$bId}", [], $this->asUser($a))->assertOk();
        $titles = collect($this->getJson('/api/v1/community-posts/following', $this->asUser($a))->assertOk()->json('data.data'))->pluck('title');

        $this->assertTrue($titles->contains('From followed B'));
        $this->assertFalse($titles->contains('From stranger C'));
    }

    public function test_friend_request_can_be_sent_cancelled_and_resent(): void
    {
        $a = $this->member('A');
        $b = $this->member('B');
        $bId = CommunityAuthHelper::usersUserId($b);

        $sent = $this->postJson("/api/v1/friendships/send/{$bId}", [], $this->asUser($a))->assertStatus(201);
        $id = $sent->json('data.id');
        $this->postJson("/api/v1/friendships/send/{$bId}", [], $this->asUser($a))->assertStatus(422)->assertJsonPath('message', 'A friend request already exists.');
        $this->postJson("/api/v1/friendships/{$id}/cancel", [], $this->asUser($a))->assertOk();
        $this->postJson("/api/v1/friendships/send/{$bId}", [], $this->asUser($a))->assertOk()->assertJsonPath('data.status', 'pending');
    }

    public function test_recipient_can_accept_a_friend_request(): void
    {
        $a = $this->member('A');
        $b = $this->member('B');
        $bId = CommunityAuthHelper::usersUserId($b);
        $id = $this->postJson("/api/v1/friendships/send/{$bId}", [], $this->asUser($a))->json('data.id');

        $this->postJson("/api/v1/friendships/{$id}/accept", [], $this->asUser($b))->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->getJson('/api/v1/friendships/friends', $this->asUser($a))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_losing_the_race_to_create_the_linked_user_row_still_returns_the_id(): void
    {
        $a = $this->member('A');
        $winnerId = null;

        // A parallel request inserts the same member's row just before ours does.
        User::creating(function () use ($a, &$winnerId) {
            static $done = false;
            if (! $done) {
                $done = true;
                $winnerId = DB::table('users')->insertGetId(['user_uid' => Str::random(13), 'first_name' => 'Winner', 'last_name' => '', 'email' => $a->email, 'password' => bcrypt('x'), 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $id = CommunityAuthHelper::usersUserId($a);

        $this->assertNotNull($winnerId);
        $this->assertSame((int) $winnerId, $id);
        $this->assertSame(1, User::where('email', $a->email)->count());
    }
}
