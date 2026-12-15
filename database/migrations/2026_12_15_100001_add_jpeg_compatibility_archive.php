<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE camera_event_images
                DROP CONSTRAINT camera_event_images_kind_check,
                DROP CONSTRAINT camera_event_images_check3,
                ADD COLUMN validation_status varchar(16) NOT NULL DEFAULT 'valid',
                ADD COLUMN correction_profile varchar(32),
                ADD COLUMN normalization_observation_id bigint GENERATED ALWAYS AS (
                    CASE WHEN kind IN ('normalized_overview', 'normalized_snapshot') THEN camera_event_observation_id END) STORED,
                ADD COLUMN normalization_parent_kind varchar(255) GENERATED ALWAYS AS (
                    CASE kind WHEN 'normalized_overview' THEN 'overview' WHEN 'normalized_snapshot' THEN 'fallback_snapshot' END) STORED,
                ADD COLUMN normalization_parent_status varchar(16) GENERATED ALWAYS AS (
                    CASE WHEN kind IN ('normalized_overview', 'normalized_snapshot') THEN 'quarantined' END) STORED,
                ADD CONSTRAINT camera_event_images_kind_check CHECK (kind IN
                    ('overview', 'target', 'digital_crop', 'fallback_snapshot', 'composite', 'normalized_overview', 'normalized_snapshot')),
                ADD CONSTRAINT camera_images_derivative_parent CHECK (
                    (parent_image_id IS NOT NULL) = (kind IN ('digital_crop', 'composite', 'normalized_overview', 'normalized_snapshot'))),
                ADD CONSTRAINT camera_images_validation CHECK (
                    validation_status IN ('valid', 'quarantined')
                    AND (validation_status <> 'quarantined' OR (
                        kind IN ('overview', 'fallback_snapshot') AND NOT selected_for_max AND camera_event_observation_id IS NOT NULL))
                    AND ((validation_status = 'quarantined' OR kind IN ('normalized_overview', 'normalized_snapshot')) = (correction_profile IS NOT NULL))
                    AND (correction_profile IS NULL OR correction_profile = 'dahua_com_padding_v1')
                    AND (kind NOT IN ('normalized_overview', 'normalized_snapshot') OR camera_event_observation_id IS NOT NULL)),
                ADD CONSTRAINT camera_images_normalization_parent_key UNIQUE (camera_event_id, id, camera_event_observation_id, kind, validation_status),
                ADD CONSTRAINT camera_images_normalization_parent_fk FOREIGN KEY
                    (camera_event_id, parent_image_id, normalization_observation_id, normalization_parent_kind, normalization_parent_status)
                    REFERENCES camera_event_images (camera_event_id, id, camera_event_observation_id, kind, validation_status);
            SQL);
        DB::statement("CREATE INDEX camera_images_quarantine_retention ON camera_event_images (camera_event_id) WHERE validation_status = 'quarantined'");
    }

    public function down(): void
    {
        if (DB::table('camera_event_images')->whereNotNull('correction_profile')->exists()) {
            throw new RuntimeException('Remove compatibility archives through camera-events retention before rollback.');
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE camera_event_images
                DROP CONSTRAINT camera_images_normalization_parent_fk,
                DROP CONSTRAINT camera_images_normalization_parent_key,
                DROP CONSTRAINT camera_images_validation,
                DROP CONSTRAINT camera_images_derivative_parent,
                DROP CONSTRAINT camera_event_images_kind_check,
                DROP COLUMN normalization_observation_id,
                DROP COLUMN normalization_parent_kind,
                DROP COLUMN normalization_parent_status,
                DROP COLUMN validation_status,
                DROP COLUMN correction_profile,
                ADD CONSTRAINT camera_event_images_kind_check CHECK (kind IN
                    ('overview', 'target', 'digital_crop', 'fallback_snapshot', 'composite')),
                ADD CONSTRAINT camera_event_images_check3 CHECK (
                    (parent_image_id IS NOT NULL) = (kind IN ('digital_crop', 'composite')));
            SQL);
    }
};
