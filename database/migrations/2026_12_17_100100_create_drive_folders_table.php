<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drive_folders', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()->cascadeOnDelete();

            // Ruta lógica: "Dayana Assistant/TERMSA/General/gastos".
            $table->string('path_hash', 64);
            $table->string('path', 500);

            $table->string('folder_id', 128);
            $table->string('parent_folder_id', 128)->nullable();

            $table->timestamps();

            $table->unique(
                ['user_id', 'path_hash'],
                'drive_folders_unique_path'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_folders');
    }
};
