<?php

namespace App\Services;

use App\Helpers\CommunityAuthHelper;
use App\Models\Community;
use App\Models\CommunityFollow;
use App\Models\CommunityMember;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Support\Str;

/**
 * Social Hub pages for businesses: one page per business, owned by the business owner.
 */
class SocialPageService
{
    /**
     * Return the business's page, creating it (owner as page admin) if it does not exist.
     *
     * @return array{0: Community, 1: bool} [page, created]
     */
    public function ensureBusinessPage(CustomerBusiness $business, ?int $ownerUserId = null): array
    {
        if (! $ownerUserId && $business->customer_id) {
            $owner = Customer::find($business->customer_id);
            $ownerUserId = $owner ? CommunityAuthHelper::usersUserId($owner, true) : null;
        }

        $existing = Community::where('business_id', $business->id)->first();
        if ($existing) {
            $updates = [];
            if (! $existing->isPage()) {
                $updates += ['kind' => Community::KIND_PAGE, 'page_type' => 'business'];
            }
            // Older business pages were created without an owner
            if (! $existing->created_by && $ownerUserId) {
                $updates['created_by'] = $ownerUserId;
            }
            if ($updates) {
                $existing->update($updates);
            }
            if ($ownerUserId && (int) $existing->created_by === $ownerUserId) {
                $this->addPageAdmin($existing, $ownerUserId);
            }

            return [$existing, false];
        }

        $name = trim($business->business_name ?: 'Business');

        $page = Community::create([
            'community_id' => (string) Str::uuid(),
            'name' => $name,
            'slug' => $this->uniqueSlug($name, 'business-'.$business->id),
            'description' => $business->business_description
                ?: ('Follow '.$name.' for promotions, services and updates.'),
            'cover_image' => $this->fitColumn($business->cover_image) ?: $this->fitColumn($business->business_logo),
            'scope' => 'global',
            'city' => $business->city,
            'created_by' => $ownerUserId,
            'business_id' => $business->id,
            'members_count' => 0,
            'kind' => Community::KIND_PAGE,
            'page_type' => 'business',
            'cta_label' => $business->business_website ? 'Visit website' : null,
            'cta_url' => $business->business_website ?: null,
            'rules' => ['Only the business posts on this page', 'Be respectful in comments'],
        ]);

        if ($ownerUserId) {
            $this->addPageAdmin($page, $ownerUserId);
        }

        return [$page, true];
    }

    /** Page owner / admins: allowed to post updates on the page. */
    public function addPageAdmin(Community $page, int $userId): void
    {
        CommunityMember::firstOrCreate(
            ['community_id' => $page->community_id, 'user_id' => $userId],
            ['id' => (string) Str::uuid(), 'role' => 'admin']
        );
        CommunityFollow::firstOrCreate(
            ['community_id' => $page->community_id, 'user_id' => $userId],
            ['id' => (string) Str::uuid()]
        );
    }

    /** communities.cover_image is varchar(255); skip URLs that would not fit. */
    private function fitColumn(?string $value, int $max = 255): ?string
    {
        return $value && strlen($value) <= $max ? $value : null;
    }

    public function uniqueSlug(string $name, string $fallback): string
    {
        $base = Str::slug($name) ?: $fallback;
        $slug = $base;
        $counter = 1;
        while (Community::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
