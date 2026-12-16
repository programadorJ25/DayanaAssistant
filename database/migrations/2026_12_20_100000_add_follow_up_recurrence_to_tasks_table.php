<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // Recurrencia del seguimiento: "daily" a una hora LOCAL ("09:00").
            // follow_up_at sigue siendo el próximo instante (UTC) programado.
            $table->string('follow_up_every', 10)->nullable()->after('follow_up_at');
            $table->string('follow_up_time', 5)->nullable()->after('follow_up_every');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['follow_up_every', 'follow_up_time']);
        });
    }
};
