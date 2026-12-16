<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Memoria estructurada de largo plazo (etapa 2). Migración aditiva:
 * solo crea tablas nuevas, no toca ninguna existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memories', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()->cascadeOnDelete();

            // NULL = información general del usuario (por ejemplo, una
            // preferencia) que no pertenece a un área concreta.
            $table->foreignId('workspace_id')
                ->nullable()->constrained()->restrictOnDelete();

            // 0 cuando no hay área; permite un índice único que sí
            // distingue "sin área" (MySQL ignora NULL en los únicos).
            $table->unsignedBigInteger('workspace_scope')
                ->default(0);

            $table->foreignId('project_id')
                ->nullable()->constrained()->nullOnDelete();

            // preference, decision, fact, client, supplier, project,
            // technical, other.
            $table->string('category', 30)->default('fact');

            // Cliente, proveedor, equipo o tema al que se refiere.
            $table->string('subject', 160)->nullable();

            $table->text('content');

            // Texto normalizado (minúsculas, sin acentos) para buscar.
            $table->text('search_text')->nullable();

            // Huella del contenido normalizado: evita duplicados.
            $table->char('content_hash', 64);

            // active | forgotten
            $table->string('status', 20)->default('active');

            // Procedencia: de dónde salió y con qué mensaje.
            $table->string('source', 30)->default('telegram');
            $table->unsignedBigInteger('source_update_id')->nullable();
            $table->string('source_excerpt', 500)->nullable();
            $table->unsignedBigInteger('last_source_update_id')
                ->nullable();

            $table->unsignedInteger('version')->default(1);
            $table->dateTime('forgotten_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['user_id', 'workspace_scope', 'content_hash'],
                'memories_unique_content'
            );

            $table->index(
                ['user_id', 'status', 'workspace_scope'],
                'memories_scope_index'
            );
            $table->index(['user_id', 'category']);
            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memories');
    }
};
