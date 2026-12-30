<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('camera_client', fn (Blueprint $table) => $table->bigInteger('after_event_id')->default(0));
        // Applies to the wizard, both relationship editors and bulk assignment.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fence_camera_recipient() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM 1 FROM cameras WHERE id = NEW.camera_id FOR KEY SHARE;
                SELECT COALESCE(max(id), 0) INTO NEW.after_event_id FROM camera_events;
                RETURN NEW;
            END $$;
            CREATE TRIGGER fence_camera_recipient BEFORE INSERT ON camera_client
            FOR EACH ROW EXECUTE FUNCTION fence_camera_recipient();
        SQL);
        Schema::create('camera_operations', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('operator_id');
            $table->string('operation', 24);
            $table->jsonb('camera_ids');
            $table->jsonb('client_ids');
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (DB::table('camera_operations')->exists() || DB::table('camera_client')->where('after_event_id', '>', 0)->exists()) {
            throw new RuntimeException('Rollback would discard camera audit or recipient safeguards.');
        }
        DB::statement('DROP TRIGGER fence_camera_recipient ON camera_client');
        DB::statement('DROP FUNCTION fence_camera_recipient()');
        Schema::drop('camera_operations');
        Schema::table('camera_client', fn (Blueprint $table) => $table->dropColumn('after_event_id'));
    }
};
