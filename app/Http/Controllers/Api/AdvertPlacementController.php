<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdvertPlacementService;
use Illuminate\Http\Request;

class AdvertPlacementController extends Controller
{
    public function __invoke(Request $request, AdvertPlacementService $placements)
    {
        $data = $request->validate(['seed' => 'nullable|string|max:80', 'vertical' => 'nullable|string|max:40', 'limit' => 'nullable|integer|min:1|max:50']);
        $seed = $data['seed'] ?? date('Y-m-d');
        $rows = \Cache::remember('ad-placements:'.date('Y-m-d-H-i'), 60, fn () => $placements->pool()->all());
        $rows = collect($rows)->sortBy(fn ($r) => (! empty($data['vertical']) && $r['source'] === $data['vertical'] ? '0' : '1').hash('sha256', $seed.$r['id']))->take($data['limit'] ?? 30)->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }
}
