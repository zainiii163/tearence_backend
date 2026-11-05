<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Allow the "employee" access level next to admin / editor / viewer
        if (Schema::hasTable('staff_management') && DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE staff_management MODIFY role ENUM('admin','editor','viewer','employee') NOT NULL DEFAULT 'viewer'");
        }

        if (! Schema::hasTable('business_department_records')) {
            Schema::create('business_department_records', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('business_id')->index();
                $t->string('department', 40);
                $t->string('area', 40);
                $t->string('title', 200);
                $t->text('details')->nullable();
                $t->string('status', 20)->default('open'); // open, in_progress, done
                $t->date('due_date')->nullable();
                $t->unsignedInteger('created_by')->nullable();
                $t->timestamps();
                $t->index(['business_id', 'department', 'area']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('business_department_records');
    }
};
