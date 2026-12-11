<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dahua_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->enum('device_type', ['nvr', 'ipc', 'unknown'])->default('unknown');
            $table->string('model')->nullable();
            $table->string('firmware_version')->nullable();
            $table->string('snapshot_base_url', 2048)->unique();
            $table->string('snapshot_username')->nullable();
            $table->text('snapshot_password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dahua_devices');
    }
};
