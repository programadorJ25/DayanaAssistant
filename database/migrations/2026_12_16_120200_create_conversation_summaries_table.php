<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resumen persistente de las conversaciones que ya salieron de la
 * ventana de mensajes recientes. Un resumen "rodante" por usuario.
 * Migración aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_summaries', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->unique()
                ->constrained()->cascadeOnDelete();

            $table->text('summary');

            // Último mensaje (conversation_messages.id) ya resumido.
            $table->unsignedBigInteger('up_to_message_id')
                ->default(0);

            $table->unsignedInteger('messages_summarized')
                ->default(0);

            $table->dateTime('summarized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_summaries');
    }
};
