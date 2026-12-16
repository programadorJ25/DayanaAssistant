<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drive_files', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()->cascadeOnDelete();

            // Misma clave = mismo archivo: evita duplicados en Drive.
            $table->string('idempotency_key', 120);

            $table->foreignId('workspace_id')
                ->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')
                ->nullable()->constrained()->nullOnDelete();
            $table->string('category', 30);

            $table->string('original_name', 255);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);

            // Ruta del temporal en el disco privado (se borra al confirmar).
            $table->string('temp_path', 255)->nullable();

            // pending | uploading | uploaded | failed
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();

            $table->string('drive_file_id', 128)->nullable();
            $table->string('drive_folder_id', 128)->nullable();
            $table->text('web_view_link')->nullable();
            $table->dateTime('uploaded_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['user_id', 'idempotency_key'],
                'drive_files_unique_key'
            );
            $table->index(['user_id', 'status']);
            $table->index(['category', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_files');
    }
};
