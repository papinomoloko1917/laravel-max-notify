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
            $table->boolean('uses_image_archive')->default(false);
            $table->timestampTz('images_removed_at')->nullable();
            $table->enum('image_cleanup', ['images', 'history'])->nullable();
        });

        Schema::table('camera_event_observations', function (Blueprint $table): void {
            $table->unique(['camera_event_id', 'id'], 'camera_observations_event_id_unique');
        });

        Schema::create('camera_event_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('camera_event_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('camera_event_observation_id')->nullable();
            $table->bigInteger('parent_image_id')->nullable();
            $table->bigInteger('secondary_image_id')->nullable();
            $table->enum('kind', ['overview', 'target', 'digital_crop', 'fallback_snapshot', 'composite']);
            $table->string('storage_path')->unique();
            $table->string('mime_type', 32)->default('image/jpeg');
            $table->integer('width');
            $table->integer('height');
            $table->bigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->boolean('selected_for_max')->default(false);
            $table->timestampsTz(6);

            $table->unique(['camera_event_id', 'id'], 'camera_images_event_id_unique');
            $table->unique(['camera_event_id', 'kind']);
            $table->index(['camera_event_id', 'camera_event_observation_id'], 'camera_images_observation_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE camera_event_images
                ADD CHECK (width > 0 AND height > 0 AND size_bytes > 0),
                ADD CHECK (mime_type = 'image/jpeg' AND sha256 ~ '^[0-9a-f]{64}$'),
                ADD CHECK (storage_path = 'camera-event-images/' || camera_event_id || '/' || kind || '.jpg'),
                ADD CHECK ((parent_image_id IS NOT NULL) = (kind IN ('digital_crop', 'composite'))),
                ADD CHECK (secondary_image_id IS NULL OR (kind = 'composite' AND secondary_image_id <> parent_image_id)),
                ADD CHECK (parent_image_id IS DISTINCT FROM id AND secondary_image_id IS DISTINCT FROM id),
                ADD CONSTRAINT camera_images_observation_fk
                    FOREIGN KEY (camera_event_id, camera_event_observation_id)
                    REFERENCES camera_event_observations (camera_event_id, id) ON DELETE SET NULL (camera_event_observation_id),
                ADD CONSTRAINT camera_images_parent_fk
                    FOREIGN KEY (camera_event_id, parent_image_id) REFERENCES camera_event_images (camera_event_id, id),
                ADD CONSTRAINT camera_images_secondary_fk
                    FOREIGN KEY (camera_event_id, secondary_image_id) REFERENCES camera_event_images (camera_event_id, id)
            SQL);
        DB::statement('CREATE UNIQUE INDEX camera_images_one_max_selection ON camera_event_images (camera_event_id) WHERE selected_for_max');
        DB::statement('CREATE INDEX camera_events_image_cleanup_pending ON camera_events (id) WHERE image_cleanup IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('camera_event_images');
        Schema::table('camera_event_observations', function (Blueprint $table): void {
            $table->dropUnique('camera_observations_event_id_unique');
        });
        DB::statement('DROP INDEX camera_events_image_cleanup_pending');
        Schema::table('camera_events', function (Blueprint $table): void {
            $table->dropColumn(['uses_image_archive', 'images_removed_at', 'image_cleanup']);
        });
    }
};
