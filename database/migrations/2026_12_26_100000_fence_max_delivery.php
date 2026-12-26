<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('camera_events', function (Blueprint $table) {
            $table->string('delivery_bot', 80)->nullable();
            $table->bigInteger('delivery_job_id')->nullable();
        });
        Schema::table('clients', fn (Blueprint $table) => $table->bigInteger('delivery_version')->default(0));
        Schema::table('max_deliveries', fn (Blueprint $table) => $table->bigInteger('client_version')->default(0));
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION bump_delivery_version() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.delivery_version := OLD.delivery_version + 1;
                RETURN NEW;
            END $$;
            CREATE TRIGGER bump_delivery_version BEFORE UPDATE OF max_chat_id, is_active ON clients
            FOR EACH ROW WHEN (OLD.max_chat_id IS DISTINCT FROM NEW.max_chat_id OR OLD.is_active IS DISTINCT FROM NEW.is_active)
            EXECUTE FUNCTION bump_delivery_version();
        SQL);
    }

    public function down(): void
    {
        if (DB::table('max_deliveries')->exists() || DB::table('camera_events')->whereNotNull('delivery_check_at')->exists()) {
            throw new RuntimeException('Rollback would remove delivery safeguards.');
        }
        DB::statement('DROP TRIGGER bump_delivery_version ON clients');
        DB::statement('DROP FUNCTION bump_delivery_version()');
        DB::statement('ALTER TABLE max_deliveries DROP client_version');
        DB::statement('ALTER TABLE clients DROP delivery_version');
        DB::statement('ALTER TABLE camera_events DROP delivery_bot, DROP delivery_job_id');
    }
};
