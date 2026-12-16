<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_connections', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->unique()
                ->constrained()->cascadeOnDelete();

            $table->string('google_email')->nullable();

            // Cifrados con APP_KEY (cast "encrypted").
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();

            $table->dateTime('expires_at')->nullable();
            $table->string('scope', 255)->nullable();

            // connected | revoked | needs_reauth
            $table->string('status', 20)->default('connected');
            $table->dateTime('connected_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_connections');
    }
};
