<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Unsplash removed several legacy photo IDs; replace known dead links in service_media.
     */
    public function up(): void
    {
        $replacements = [
            'photo-1626785774573-4b7993143464' => 'https://images.unsplash.com/photo-1516321318423-f06f85e504b3?w=800&q=80',
            'photo-1626785774573-4b7993141ae5' => 'https://images.unsplash.com/photo-1516321318423-f06f85e504b3?w=800&q=80',
            'photo-1456513080880-7d36d38b9d9f' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=800&q=80',
            'photo-1456513080830-0f3b995a7f55' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=800&q=80',
        ];

        foreach ($replacements as $needle => $replacement) {
            DB::table('service_media')
                ->where('file_path', 'like', '%'.$needle.'%')
                ->update(['file_path' => $replacement]);
        }
    }

    public function down(): void
    {
        // Non-reversible — old Unsplash URLs return 404.
    }
};
