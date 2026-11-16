<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comisiones: reglas, comisión devengada por línea de venta (con ajustes
 * negativos al anular o devolver) y liquidaciones que se pagan como un gasto
 * de Finanzas. Producción sin artisan: database/sql/2026_11_13_comisiones.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        // El profesional va por línea; la venta guarda el principal (lo heredan sus líneas).
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('professional_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('professional_id')->nullable()->after('hospitalization_id')->constrained('users')->nullOnDelete();
        });

        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();      // null = todo el equipo
            $table->string('applies_to', 20);                                               // servicios, productos, consultas, laboratorio, hospitalizacion, servicio
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();    // solo con applies_to = servicio
            $table->string('type', 12);                                                     // porcentaje, monto_fijo
            $table->decimal('value', 10, 2);
            $table->boolean('active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'active']);
        });

        Schema::create('commission_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();               // el profesional
            $table->unsignedInteger('number');
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('commissions_count');
            $table->decimal('total', 12, 2);
            $table->string('status', 12)->default('pagada');                                // pagada, anulada
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();      // el gasto con el que se pagó
            $table->timestamp('paid_at');
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
        });

        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();               // quién la ganó
            $table->foreignId('commission_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('commission_settlement_id')->nullable()->constrained()->nullOnDelete();  // null = pendiente
            $table->string('kind', 12)->default('devengada');                               // devengada, ajuste (negativo)
            $table->foreignId('adjusts_commission_id')->nullable()->constrained('commissions')->nullOnDelete();
            $table->string('description');
            $table->decimal('base', 12, 2);
            $table->string('type', 12);                                                     // copia de la regla
            $table->decimal('value', 10, 2);                                                // copia de la regla
            $table->decimal('amount', 12, 2);                                               // negativo en un ajuste
            $table->dateTime('earned_at');
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'earned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
        Schema::dropIfExists('commission_settlements');
        Schema::dropIfExists('commission_rules');
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('professional_id'));
        Schema::table('sales', fn (Blueprint $table) => $table->dropConstrainedForeignId('professional_id'));
    }
};
