<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\UserLikesService;
use Illuminate\Http\JsonResponse;

/**
 * "Likes": everything the signed-in account saved or liked, across categories and the Social Hub.
 */
class MyLikesController extends Controller
{
    public function __construct(private UserLikesService $likes) {}

    public function index(): JsonResponse
    {
        $user = auth('api')->user();
        abort_unless($user instanceof Customer, 401, 'Unauthenticated');

        return response()->json(['success' => true, 'data' => $this->likes->forCustomer($user)]);
    }
}
