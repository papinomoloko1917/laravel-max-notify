<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('camera_event_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dahua_device_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->enum('transport', ['legacy_webhook', 'cgi', 'netsdk']);
            $table->enum('analytics_origin', ['recorder', 'camera', 'unknown']);
            $table->integer('source_channel')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz(6);

            $table->index('camera_id');
            $table->index('dahua_device_id');
        });

        DB::statement("CREATE UNIQUE INDEX camera_event_sources_one_legacy ON camera_event_sources (camera_id) WHERE transport = 'legacy_webhook'");
        DB::statement(<<<'SQL'
            ALTER TABLE camera_event_sources
                ADD CHECK (source_channel > 0),
                ADD CHECK (transport <> 'legacy_webhook' OR
                    (analytics_origin = 'unknown' AND dahua_device_id IS NULL AND is_active))
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO camera_event_sources (camera_id, name, transport, analytics_origin, source_channel, created_at, updated_at)
            SELECT id, 'Системный HTTP GET', 'legacy_webhook', 'unknown',
                CASE WHEN channel > 0 THEN channel END, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM cameras
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION sync_legacy_camera_event_source() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO camera_event_sources (camera_id, name, transport, analytics_origin, source_channel, created_at, updated_at)
                VALUES (NEW.id, 'Системный HTTP GET', 'legacy_webhook', 'unknown',
                    CASE WHEN NEW.channel > 0 THEN NEW.channel END, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ON CONFLICT (camera_id) WHERE transport = 'legacy_webhook'
                DO UPDATE SET source_channel = EXCLUDED.source_channel, updated_at = EXCLUDED.updated_at;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER sync_legacy_camera_event_source
            AFTER INSERT OR UPDATE OF channel ON cameras
            FOR EACH ROW EXECUTE FUNCTION sync_legacy_camera_event_source();
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER sync_legacy_camera_event_source ON cameras');
        DB::statement('DROP FUNCTION sync_legacy_camera_event_source()');
        Schema::dropIfExists('camera_event_sources');
    }
};
