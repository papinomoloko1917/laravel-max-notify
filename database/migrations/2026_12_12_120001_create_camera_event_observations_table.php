<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('camera_event_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('camera_event_id')->constrained()->cascadeOnDelete();
            $table->index('camera_event_id');
            $table->foreignId('camera_event_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_name');
            $table->enum('transport', ['legacy_webhook', 'cgi', 'netsdk']);
            $table->enum('analytics_origin', ['recorder', 'camera', 'unknown']);
            $table->integer('source_channel')->nullable();
            $table->string('event_type', 40);
            $table->string('source_rule_code', 100);
            $table->string('object_type', 32)->nullable();
            $table->string('external_event_id', 128)->nullable();
            $table->timestampTz('occurred_at', 6)->nullable();
            $table->smallInteger('occurred_offset_minutes')->nullable();
            $table->smallInteger('occurred_fraction_digits')->nullable();
            $table->timestampTz('received_at', 6);
            $table->jsonb('bounding_box')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->string('request_id', 128)->nullable();
            $table->char('request_fingerprint', 64)->nullable();
            $table->timestampsTz(6);

            // PostgreSQL permits multiple NULL request IDs for a source.
            $table->unique(['camera_event_source_id', 'request_id'], 'camera_observations_source_request_unique');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE camera_event_observations
                ADD CHECK (source_channel > 0),
                ADD CHECK ((request_id IS NULL) = (request_fingerprint IS NULL)),
                ADD CHECK (occurred_offset_minutes BETWEEN -840 AND 840),
                ADD CHECK (occurred_fraction_digits BETWEEN 0 AND 6),
                ADD CHECK ((occurred_at IS NULL) = (occurred_offset_minutes IS NULL)
                    AND (occurred_at IS NULL) = (occurred_fraction_digits IS NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('camera_event_observations');
    }
};
