<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('advertiser_leads')) {
            return;
        }

        Schema::create('advertiser_leads', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->index();
            $table->string('phone')->nullable();
            $table->string('business_name')->nullable();
            $table->string('industry')->nullable();
            $table->string('target_audience')->nullable();
            $table->string('location')->nullable();
            $table->string('budget_band')->nullable();
            $table->string('goals')->nullable();
            $table->string('timeline')->nullable();
            $table->unsignedTinyInteger('lead_score')->default(0)->index();
            $table->string('intent_band', 16)->default('cold')->index();
            $table->string('stage', 32)->default('new')->index();
            $table->json('recommended_packages')->nullable();
            $table->text('ai_summary')->nullable();
            $table->string('next_action')->nullable();
            $table->unsignedBigInteger('assigned_admin_id')->nullable()->index();
            $table->boolean('marketing_consent')->default(false);
            $table->boolean('unsubscribed')->default(false);
            $table->timestamp('email_captured_at')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->json('utm')->nullable();
            $table->string('source_page')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('advertiser_lead_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_lead_id')
                ->constrained('advertiser_leads')
                ->cascadeOnDelete();
            $table->string('session_token', 64)->unique();
            $table->string('status', 32)->default('open')->index();
            $table->string('source_page')->nullable();
            $table->json('utm')->nullable();
            $table->string('user_agent')->nullable();
            $table->unsignedSmallInteger('messages_count')->default(0);
            $table->string('last_drop_off_step')->nullable();
            $table->json('packages_shown')->nullable();
            $table->json('packages_clicked')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });

        Schema::create('advertiser_lead_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')
                ->constrained('advertiser_lead_conversations')
                ->cascadeOnDelete();
            $table->string('role', 16);
            $table->text('content');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('advertiser_lead_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_lead_id')
                ->constrained('advertiser_leads')
                ->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('status', 16)->default('scheduled')->index();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('sent_at')->nullable();
            $table->string('subject')->nullable();
            $table->json('payload')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['advertiser_lead_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertiser_lead_follow_ups');
        Schema::dropIfExists('advertiser_lead_messages');
        Schema::dropIfExists('advertiser_lead_conversations');
        Schema::dropIfExists('advertiser_leads');
    }
};
