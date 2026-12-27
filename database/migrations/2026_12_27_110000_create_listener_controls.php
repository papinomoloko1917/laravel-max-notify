<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listener_controls', function (Blueprint $t) {
            $t->foreignId('source_id')->primary()->constrained('camera_event_sources')->cascadeOnDelete();
            $t->enum('desired', ['running', 'stopped'])->default('stopped');
            $t->bigInteger('revision')->default(0);
            $t->bigInteger('applied')->default(0);
            $t->string('signature', 64)->nullable();
            $t->string('state')->default('stopped');
            $t->string('error')->nullable();
            $t->integer('failures')->default(0);
            $t->integer('crashes')->default(0);
            foreach (['until_at', 'started_at', 'connected_at', 'next_at', 'operator_id'] as $name) {
                $t->bigInteger($name)->nullable();
            }
            $t->boolean('first_only')->default(false);
            $t->jsonb('report')->nullable();
            $t->timestamps();
        });
        Schema::create('listener_commands', function (Blueprint $t) {
            $t->id();
            foreach (['source_id', 'operator_id', 'revision'] as $field) {
                $t->bigInteger($field);
            }
            $t->string('action');
            $t->string('previous');
            $t->string('requested');
            $t->string('result');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['source_id', 'revision']);
        });
    }

    public function down(): void
    {
        if (DB::table('listener_controls')->where('desired', 'running')->exists()) {
            throw new RuntimeException('Stop managed listeners before rollback.');
        }
        Schema::drop('listener_commands');
        Schema::drop('listener_controls');
    }
};
