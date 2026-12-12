<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('camera_events', function (Blueprint $table): void {
            $table->enum('ingestion_status', ['capturing', 'queued', 'failed'])->nullable();
            $table->timestampTz('ingestion_expires_at', 6)->nullable();
        });

        DB::statement('CREATE INDEX camera_events_ingestion_expiry ON camera_events (ingestion_expires_at) WHERE ingestion_expires_at IS NOT NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE camera_events ADD CONSTRAINT camera_events_ingestion_expiry_check
                CHECK ((ingestion_status IS DISTINCT FROM 'capturing' OR ingestion_expires_at IS NOT NULL)
                    AND (ingestion_expires_at IS NULL OR (ingestion_status IS NOT NULL AND ingestion_status IN ('capturing', 'failed'))))
            SQL);

        Schema::create('camera_event_legacy_claims', function (Blueprint $table): void {
            $table->foreignId('camera_event_source_id')->constrained()->cascadeOnDelete();
            $table->integer('channel');
            $table->string('rule', 100);
            // Keep the five-second claim even if the event is removed from history.
            $table->unsignedBigInteger('camera_event_id')->nullable()->index();
            $table->timestampTz('expires_at', 6)->index();
            $table->primary(['camera_event_source_id', 'channel', 'rule'], 'camera_event_legacy_claims_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('camera_event_legacy_claims');

        DB::statement('ALTER TABLE camera_events DROP CONSTRAINT camera_events_ingestion_expiry_check');
        DB::statement('DROP INDEX camera_events_ingestion_expiry');

        Schema::table('camera_events', function (Blueprint $table): void {
            $table->dropColumn(['ingestion_status', 'ingestion_expires_at']);
        });
    }
};
