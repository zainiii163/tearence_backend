<?php

namespace App\Http\Controllers\Api;

use App\Helpers\CommunityAuthHelper;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardOrdersController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate(['side' => 'nullable|in:buying,selling', 'category' => 'nullable|string|max:40', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);
        $id = (int) $customer->customer_id;
        $usersId = CommunityAuthHelper::usersUserId($customer, false);
        $seller = ($data['side'] ?? 'buying') === 'selling';
        $sources = [
            ['service_orders', 'services', 'buyer_id', 'seller_id', 'total_price', 'local_currency', 'status', '/dashboard?tab=services', null, null, null, false],
            ['buy_sell_purchases', 'buy-sell', 'buyer_id', 'seller_id', 'price', 'currency', 'payment_status', '/dashboard?tab=buy-sell', null, null, null, false],
            ['store_orders', 'stores', 'buyer_id', 'seller_id', 'amount', 'currency', 'payment_status', '/dashboard?tab=store', null, null, null, false],
            ['book_advert_purchases', 'books', 'customer_id', 'seller_id', 'price_paid', 'currency', 'payment_status', '/dashboard?tab=books', null, null, null, true],
            ['image_advert_purchases', 'images', 'customer_id', 'seller_id', 'price_paid', 'currency', 'payment_status', '/dashboard?tab=images', null, null, null, true],
            ['template_purchases', 'software', 'customer_id', 'user_id', 'price_paid', null, 'payment_status', '/dashboard?tab=commerce&sub=sales', 'business_templates', 'business_template_id', 'id', false],
            ['travel_bookings', 'resorts-travel', 'user_id', 'user_id', 'total_price', 'currency', 'status', '/dashboard?tab=resorts-travel&sub=bookings', 'resorts_travel_adverts', 'advert_id', 'id', false],
            ['donation_contributions', 'donations', 'customer_id', 'user_id', 'amount', 'currency', 'payment_status', '/dashboard?tab=donations', 'donations', 'donation_id', 'id', false],
            ['funding_pledges', 'funding', 'customer_id', 'customer_id', 'amount', 'currency', 'status', '/dashboard?tab=funding', 'funding_projects', 'funding_project_id', 'id', false],
        ];
        $union = null;
        foreach ($sources as [$table, $category, $buyerColumn, $sellerColumn, $amount, $currency, $status, $path, $parent, $fk, $pk, $sellerUsers]) {
            if (! empty($data['category']) && $data['category'] !== 'all' && $data['category'] !== $category) {
                continue;
            }
            if (! Schema::hasTable($table)) {
                continue;
            }
            $query = DB::table($table.' as o');
            $owner = 'o.'.($seller ? $sellerColumn : $buyerColumn);
            if ($seller && $parent) {
                $query->join($parent.' as p', 'p.'.$pk, '=', 'o.'.$fk);
                $owner = 'p.'.$sellerColumn;
            }
            $ownerId = $seller && $sellerUsers ? $usersId : $id;
            if (! $ownerId) {
                continue;
            }
            $query->where($owner, $ownerId);
            $title = Schema::hasColumn($table, 'title') ? 'o.title' : ($parent ? 'p.title' : null);
            // Buyer queries need no parent ownership join, but may use a parent title.
            if (! $seller && $parent) {
                $query->leftJoin($parent.' as p', 'p.'.$pk, '=', 'o.'.$fk);
            }
            $query->select(['o.id', 'o.created_at', 'o.'.$amount.' as amount', 'o.'.$status.' as status']);
            $query->selectRaw('? as category, ? as manage_path, '.($title ?: "'Order / booking'").' as title', [$category, $seller ? $path : '/dashboard?tab=purchases']);
            $query->selectRaw(($currency ? 'COALESCE(o.'.$currency.", 'USD')" : "'USD'").' as currency');
            $union = $union ? $union->unionAll($query) : $query;
        }
        if (! $union) {
            return response()->json(['data' => ['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]]);
        }
        $rows = DB::query()->fromSub($union, 'orders')->orderByDesc('created_at')->orderBy('category')->orderByDesc('id')->paginate($data['per_page'] ?? 20);

        return response()->json(['data' => $rows]);
    }
}
