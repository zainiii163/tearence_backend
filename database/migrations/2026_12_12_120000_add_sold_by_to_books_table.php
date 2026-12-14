<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a book is sold (Clive, Dec 2026):
 *  - wwa:    the buyer pays Worldwide Adverts, WWA keeps the whole price
 *  - seller: the buyer pays on WWA, WWA keeps its commission, the rest goes to the
 *            member or business that listed it (e.g. Book Writting Ltd)
 *  - advert: the buyer is sent to another site to buy (content_kind = advert)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('books') || Schema::hasColumn('books', 'sold_by')) {
            return;
        }

        Schema::table('books', function (Blueprint $table) {
            $table->string('sold_by', 20)->nullable()->after('content_kind')->index();
        });

        DB::table('books')->where('content_kind', 'advert')->update(['sold_by' => 'advert']);
        DB::table('books')->whereNull('sold_by')->update(['sold_by' => 'seller']);
    }

    public function down(): void
    {
        if (Schema::hasTable('books') && Schema::hasColumn('books', 'sold_by')) {
            Schema::table('books', function (Blueprint $table) {
                $table->dropIndex(['sold_by']);
                $table->dropColumn('sold_by');
            });
        }
    }
};
