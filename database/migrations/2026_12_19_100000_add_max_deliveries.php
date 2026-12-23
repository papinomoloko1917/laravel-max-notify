<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->boolean('is_active')->default(true));
        Schema::table('camera_events', function (Blueprint $table) {
            $table->uuid('delivery_owner')->nullable();
            $table->bigInteger('delivery_check_at')->nullable();
            $table->text('max_media_token')->nullable();
            $table->bigInteger('media_expires_at')->nullable();
            $table->string('media_bot_key', 64)->nullable();
        });
        DB::statement('CREATE INDEX max_delivery_recovery ON camera_events (delivery_check_at) WHERE delivery_check_at IS NOT NULL');

        Schema::create('max_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('camera_event_id')->constrained()->cascadeOnDelete();
            // Historical identities must survive client deletion and detachment.
            $table->bigInteger('client_id');
            $table->bigInteger('binding_id');
            $table->bigInteger('chat_id');
            $table->enum('status', ['pending', 'preparing', 'sending', 'retry', 'sent', 'failed', 'unknown', 'cancelled'])->default('pending');
            $table->integer('attempts')->default(0);
            $table->integer('cycle_attempts')->default(0);
            $table->bigInteger('next_attempt_at')->nullable();
            $table->bigInteger('delivered_at')->nullable();
            $table->text('message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->jsonb('decisions')->default('[]');
            $table->timestamps();
            $table->unique(['camera_event_id', 'client_id']);
            $table->unique(['camera_event_id', 'chat_id']);
        });
        DB::statement("ALTER TABLE max_deliveries ADD CHECK (
            (status = 'sent') = (delivered_at IS NOT NULL) AND
            (status = 'retry') = (next_attempt_at IS NOT NULL) AND
            attempts >= cycle_attempts AND cycle_attempts >= 0
        )");
    }

    public function down(): void
    {
        if (DB::table('max_deliveries')->exists() || DB::table('camera_events')->whereNotNull('delivery_check_at')->exists()
            || DB::table('clients')->where('is_active', false)->exists()) {
            throw new RuntimeException('Rollback would lose MAX delivery records, pending work or client opt-outs.');
        }
        Schema::drop('max_deliveries');
        Schema::table('camera_events', fn (Blueprint $table) => $table->dropColumn(['delivery_owner', 'delivery_check_at', 'max_media_token', 'media_expires_at', 'media_bot_key']));
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('is_active'));
    }
};
