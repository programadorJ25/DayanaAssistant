<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de cambios de la memoria (altas, correcciones y olvidos).
 * Migración aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memory_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('memory_id')
                ->constrained()->cascadeOnDelete();

            $table->foreignId('user_id')
                ->constrained()->cascadeOnDelete();

            // created | updated | forgotten
            $table->string('action', 20);

            // Al olvidar, estos campos se vacían: no queda copia.
            $table->text('previous_content')->nullable();
            $table->text('new_content')->nullable();
            $table->string('reason', 300)->nullable();

            $table->unsignedBigInteger('source_update_id')
                ->nullable();

            $table->timestamps();

            $table->index(['memory_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_events');
    }
};
