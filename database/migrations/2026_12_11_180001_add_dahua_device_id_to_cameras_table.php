<?php

use App\Services\LegacyDahuaDevices;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', function (Blueprint $table): void {
            $table->foreignId('dahua_device_id')->nullable()->constrained()->restrictOnDelete();
            // The leading device ID also indexes lookups for the foreign key.
            $table->unique(['dahua_device_id', 'channel']);
        });

        app(LegacyDahuaDevices::class)->backfill();
    }

    public function down(): void
    {
        Schema::table('cameras', function (Blueprint $table): void {
            $table->dropForeign(['dahua_device_id']);
            $table->dropUnique(['dahua_device_id', 'channel']);
            $table->dropColumn('dahua_device_id');
        });
    }
};
