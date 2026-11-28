<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicSeoService;
use Illuminate\Http\Request;

class PublicSeoController extends Controller
{
    public function __invoke(Request $request, PublicSeoService $seo)
    {
        $validated = $request->validate(['path' => 'required|string|max:2048', 'query' => 'nullable|array']);
        $data = $seo->describe($validated['path'], $validated['query'] ?? []);
        unset($data['content']);
        return response()->json($data)->header('Cache-Control', 'no-store');
    }
}
