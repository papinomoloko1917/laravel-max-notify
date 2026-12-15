<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('camera_event_sources', function (Blueprint $table): void {
            $table->string('mode', 16)->default('disabled');
            $table->unsignedInteger('hardware_channel')->nullable();
            $table->string('image_layout', 16)->nullable();
            $table->string('jpeg_profile', 32)->nullable();
            $table->string('event_code', 32)->nullable();
            $table->unsignedInteger('hardware_rule_id')->nullable();
            $table->string('rule_code', 100)->nullable();
            $table->string('action_policy', 24)->nullable();
        });
        Schema::table('dahua_devices', fn (Blueprint $table) => $table->string('snapshot_jpeg_profile', 32)->nullable());
        DB::statement("UPDATE camera_event_sources SET mode = 'active' WHERE transport = 'legacy_webhook'");
        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX camera_sources_one_active ON camera_event_sources (camera_id) WHERE mode = 'active';
            ALTER TABLE camera_event_sources
                ADD CONSTRAINT camera_source_mode CHECK (mode IN ('disabled', 'diagnostic', 'active')),
                ADD CONSTRAINT camera_source_cgi CHECK (
                    (hardware_channel IS NULL OR hardware_channel >= 0)
                    AND (hardware_rule_id IS NULL OR hardware_rule_id >= 0)
                    AND (image_layout IS NULL OR image_layout IN ('single', 'ranged'))
                    AND (jpeg_profile IS NULL OR jpeg_profile = 'dahua_com_padding_v1')
                    AND (event_code IS NULL OR event_code IN ('CrossLineDetection', 'CrossRegionDetection'))
                    AND (action_policy IS NULL OR action_policy IN ('event_appear', 'event_cross', 'object_appear'))
                    AND (mode <> 'diagnostic' OR transport = 'cgi')
                    AND (transport <> 'cgi' OR mode = 'disabled' OR (
                        dahua_device_id IS NOT NULL AND source_channel IS NOT NULL AND hardware_channel IS NOT NULL
                        AND image_layout IS NOT NULL AND event_code IS NOT NULL
                        AND hardware_rule_id IS NOT NULL AND rule_code IS NOT NULL AND action_policy IS NOT NULL)));
            ALTER TABLE dahua_devices ADD CONSTRAINT dahua_snapshot_jpeg_profile
                CHECK (snapshot_jpeg_profile IS NULL OR snapshot_jpeg_profile = 'dahua_com_padding_v1');
            SQL);
        $this->syncLegacy(withMode: true);
    }

    public function down(): void
    {
        $this->syncLegacy(withMode: false);
        DB::unprepared(<<<'SQL'
            DROP INDEX camera_sources_one_active;
            ALTER TABLE camera_event_sources DROP CONSTRAINT camera_source_mode, DROP CONSTRAINT camera_source_cgi;
            ALTER TABLE dahua_devices DROP CONSTRAINT dahua_snapshot_jpeg_profile;
            SQL);
        Schema::table('camera_event_sources', function (Blueprint $table): void {
            $table->dropColumn(['mode', 'hardware_channel', 'image_layout', 'jpeg_profile', 'event_code', 'hardware_rule_id', 'rule_code', 'action_policy']);
        });
        Schema::table('dahua_devices', fn (Blueprint $table) => $table->dropColumn('snapshot_jpeg_profile'));
    }

    private function syncLegacy(bool $withMode): void
    {
        $column = $withMode ? ', mode' : '';
        $value = $withMode ? ", 'active'" : '';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION sync_legacy_camera_event_source() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                INSERT INTO camera_event_sources (camera_id, name, transport, analytics_origin, source_channel, created_at, updated_at{$column})
                VALUES (NEW.id, 'Системный HTTP GET', 'legacy_webhook', 'unknown',
                    CASE WHEN NEW.channel > 0 THEN NEW.channel END, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP{$value})
                ON CONFLICT (camera_id) WHERE transport = 'legacy_webhook'
                DO UPDATE SET source_channel = EXCLUDED.source_channel, updated_at = EXCLUDED.updated_at;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
