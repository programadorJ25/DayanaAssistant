<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva: solo agrega dos columnas nulas. Los registros anteriores siguen
// funcionando (se calcula su ruta como antes).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drive_files', function (Blueprint $table) {
            // Nombre con el que quedó en Drive (el original sigue en original_name).
            $table->string('drive_name', 255)->nullable()->after('original_name');

            // Ruta de carpetas (JSON) donde se guardó.
            $table->text('drive_path')->nullable()->after('drive_folder_id');
        });
    }

    public function down(): void
    {
        Schema::table('drive_files', function (Blueprint $table) {
            $table->dropColumn(['drive_name', 'drive_path']);
        });
    }
};
