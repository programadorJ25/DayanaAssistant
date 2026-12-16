<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')
                ->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')
                ->nullable()->constrained()->nullOnDelete();

            // Comprobante original en Drive (el archivo NO vive en MySQL).
            $table->foreignId('drive_file_id')
                ->nullable()->constrained('drive_files')->nullOnDelete();

            // telegram_receipt | manual
            $table->string('source', 20)->default('telegram_receipt');

            // receipt_received | pending_processing | pending_confirmation
            // | confirmed | discarded
            $table->string('status', 30)->default('receipt_received');

            // pending (pendiente de comprobar) | verified (comprobado)
            $table->string('proof_status', 20)->default('pending');

            // Datos del gasto (todos pueden ser desconocidos hasta confirmar).
            $table->string('merchant', 160)->nullable();
            $table->string('concept', 255)->nullable();
            $table->string('category', 40)->nullable();
            $table->string('trip_name', 100)->nullable();
            $table->string('folio', 80)->nullable();

            // Fecha tal como aparece en el comprobante (sin zona horaria).
            $table->date('expense_date')->nullable();
            $table->string('expense_time', 8)->nullable();
            // receipt | assumed | user
            $table->string('date_source', 10)->nullable();

            // Dinero: DECIMAL, nunca float. La moneda original se conserva.
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->decimal('subtotal_amount', 12, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();
            // receipt | assumed | user
            $table->string('currency_source', 10)->nullable();

            // efectivo | tarjeta_empresa | tarjeta_personal | tarjeta (sin definir)
            // | transferencia | otro. De la tarjeta solo se guardan los últimos 4 dígitos.
            $table->string('payment_method', 20)->nullable();
            $table->char('payment_last4', 4)->nullable();

            // null = por definir; true = requiere reembolso al usuario.
            $table->boolean('reimbursable')->nullable();

            // Idempotencia y duplicados.
            $table->unsignedBigInteger('source_update_id')->nullable();
            $table->string('telegram_file_unique_id', 100)->nullable();
            // Permite reintentar la descarga si Drive o la red fallaron.
            $table->string('telegram_file_id', 255)->nullable();
            $table->string('receipt_name', 200)->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->char('receipt_sha256', 64)->nullable();

            // Resultado estructurado y saneado de la lectura (sin texto crudo).
            $table->json('extraction')->nullable();
            $table->unsignedSmallInteger('ocr_attempts')->default(0);
            $table->string('ocr_error', 120)->nullable();

            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'source_update_id'], 'expenses_unique_update');
            $table->unique(['user_id', 'telegram_file_unique_id'], 'expenses_unique_file');
            $table->index(['user_id', 'status', 'proof_status']);
            $table->index(['user_id', 'expense_date']);
            $table->index(['user_id', 'trip_name']);
            $table->index('receipt_sha256');
        });

        // Preferencias de captura: área y viaje activos.
        Schema::create('expense_preferences', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->unique()
                ->constrained()->cascadeOnDelete();

            $table->string('workspace_slug', 40)->nullable();
            $table->string('trip_name', 100)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_preferences');
        Schema::dropIfExists('expenses');
    }
};
