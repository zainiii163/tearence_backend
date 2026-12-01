<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_applications', function (Blueprint $table) {
            foreach (['interview_date', 'status_updated_at'] as $column) {
                if (! Schema::hasColumn('job_applications', $column)) {
                    $table->timestamp($column)->nullable();
                }
            }
            foreach (['next_steps', 'interview_notes'] as $column) {
                if (! Schema::hasColumn('job_applications', $column)) {
                    $table->text($column)->nullable();
                }
            }
            if (! Schema::hasColumn('job_applications', 'interview_type')) {
                $table->string('interview_type')->nullable();
            }
        });
        Schema::create('job_seeker_promotions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->unsignedBigInteger('job_seeker_id')->index();
            $table->string('tier', 20);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('USD');
            $table->unsignedInteger('duration_days');
            $table->string('status', 20)->default('pending');
            $table->string('payment_reference')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('dashboard_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->index();
            $table->string('number')->unique();
            $table->string('issuer_name');
            $table->string('recipient_name');
            $table->string('recipient_email')->nullable();
            $table->string('currency', 3);
            $table->json('items');
            $table->decimal('total', 12, 2);
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('issued');
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('job_application_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('application_id')->index();
            $table->unsignedBigInteger('customer_id');
            $table->string('name');
            $table->string('path');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_seeker_promotions');
        Schema::dropIfExists('job_application_documents');
        Schema::dropIfExists('dashboard_invoices');
    }
};
