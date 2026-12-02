<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Widen an ENUM column with extra values, keeping its null/default settings. MySQL only. */
    private function widenEnum(string $table, string $column, array $extra): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $col = collect(DB::select("SHOW COLUMNS FROM `{$table}` WHERE Field = ?", [$column]))->first();
        if (! $col || ! preg_match('/^enum\((.*)\)$/i', $col->Type, $m)) {
            return;
        }
        preg_match_all("/'((?:[^']|'')*)'/", $m[1], $matches);
        $values = array_map(fn ($v) => str_replace("''", "'", $v), $matches[1]);
        $merged = array_values(array_unique(array_merge($values, $extra)));
        if (count($merged) === count($values)) {
            return;
        }
        $list = implode(',', array_map(fn ($v) => DB::getPdo()->quote($v), $merged));
        $null = $col->Null === 'YES' ? 'NULL' : 'NOT NULL';
        $default = $col->Default !== null ? 'DEFAULT '.DB::getPdo()->quote($col->Default) : ($col->Null === 'YES' ? 'DEFAULT NULL' : '');
        DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` ENUM({$list}) {$null} {$default}");
    }

    public function up(): void
    {
        // Bed & Breakfast as a property type
        $this->widenEnum('properties', 'property_type', ['bed_and_breakfast']);

        // Resorts & travel: more accommodation, pickup/transfer and tour types
        $this->widenEnum('resorts_travel_adverts', 'accommodation_type', ['apartment', 'hostel']);
        $this->widenEnum('resorts_travel_adverts', 'transport_type', ['airport_pickup', 'private_driver', 'coach_hire', 'luggage_transfer']);
        $this->widenEnum('resorts_travel_adverts', 'experience_type', [
            'guided_tours', 'city_tours', 'safari_wildlife', 'day_trips', 'cultural_experiences', 'water_activities', 'food_tours',
        ]);

        // Venue booking requests (events & venues)
        if (! Schema::hasTable('venue_bookings')) {
            Schema::create('venue_bookings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('venue_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('contact_name');
                $table->string('contact_email');
                $table->string('contact_phone', 40);
                $table->string('event_type', 100)->nullable();
                $table->date('event_date');
                $table->time('start_time')->nullable();
                $table->time('end_time')->nullable();
                $table->unsignedInteger('guests')->default(1);
                $table->text('message')->nullable();
                $table->string('status', 20)->default('pending')->index();
                $table->text('owner_note')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_bookings');
    }
};
