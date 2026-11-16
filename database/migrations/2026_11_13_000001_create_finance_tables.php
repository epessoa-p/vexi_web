<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finanzas: cuentas (tesorería) con su historial, gastos por tipo con origen
 * del dinero (cuenta o caja) y anulación, y pagos a proveedores desde una cuenta.
 *
 * Producción sin artisan: database/sql/2026_11_13_finanzas.sql hace lo mismo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('type', 20);                                  // capital, caja_chica, banco, billetera, otro
            $table->string('bank_name', 80)->nullable();
            $table->string('account_number', 40)->nullable();
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);               // solo lo escribe App\Support\Treasury
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();

            $table->index(['company_id', 'active']);
        });

        Schema::create('finance_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('finance_account_id')->constrained()->restrictOnDelete();
            $table->string('type', 10);                                  // ingreso, egreso
            $table->string('origin', 20);                                // manual, apertura, transferencia, gasto, compra, anulacion
            $table->string('concept');
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_after', 14, 2);
            $table->date('occurred_on');
            $table->string('reference', 80)->nullable();
            $table->foreignId('transfer_movement_id')->nullable()->constrained('finance_movements')->nullOnDelete();
            $table->foreignId('reverses_movement_id')->nullable()->constrained('finance_movements')->nullOnDelete();
            $table->nullableMorphs('source');                            // el gasto o el pago de compra que lo originó
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['finance_account_id', 'id']);
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->string('payee', 12)->default('ninguno')->after('name');       // ninguno, proveedor, personal
            $table->boolean('recurring')->default(false)->after('payee');         // servicio básico
            $table->string('frequency', 10)->nullable()->after('recurring');      // mensual, anual
            $table->unsignedInteger('sort_order')->default(0)->after('active');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->unsignedInteger('number')->nullable()->after('branch_id');
            $table->foreignId('supplier_id')->nullable()->after('expense_category_id')->constrained()->nullOnDelete();
            $table->foreignId('personal_id')->nullable()->after('supplier_id')->constrained('personal')->nullOnDelete();
            $table->string('reference', 80)->nullable()->after('spent_at');
            $table->string('source', 10)->nullable()->after('reference');           // account, cash, external
            $table->foreignId('finance_account_id')->nullable()->after('source')->constrained()->nullOnDelete();
            $table->foreignId('finance_movement_id')->nullable()->after('finance_account_id')->constrained()->nullOnDelete();
            $table->foreignId('cash_movement_id')->nullable()->after('cash_session_id')->constrained()->nullOnDelete();
            $table->string('status', 12)->default('registrado')->after('notes');    // registrado, anulado
            $table->timestamp('cancelled_at')->nullable()->after('status');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable()->after('cancelled_by');
        });

        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->foreignId('finance_account_id')->nullable()->after('cash_session_id')->constrained()->nullOnDelete();
            $table->foreignId('finance_movement_id')->nullable()->after('finance_account_id')->constrained()->nullOnDelete();
        });

        // Gastos ya registrados: de la caja si salieron de un turno; si no, «pagado por fuera».
        DB::table('expenses')->whereNotNull('cash_session_id')->update(['source' => 'cash']);
        DB::table('expenses')->whereNull('cash_session_id')->update(['source' => 'external']);

        // Numeración correlativa por veterinaria, en el orden en que se cargaron.
        foreach (DB::table('expenses')->orderBy('company_id')->orderBy('id')->get(['id', 'company_id'])->groupBy('company_id') as $rows) {
            foreach ($rows->values() as $index => $row) {
                DB::table('expenses')->where('id', $row->id)->update(['number' => $index + 1]);
            }
        }

        // Tipo de las categorías que ya existían, por su nombre.
        $kinds = [
            'Alquiler' => ['recurring' => true, 'frequency' => 'mensual'],
            'Sueldos y honorarios' => ['payee' => 'personal'],
        ];
        foreach ($kinds as $name => $attributes) {
            DB::table('expense_categories')->where('name', $name)->update($attributes);
        }
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finance_movement_id');
            $table->dropConstrainedForeignId('finance_account_id');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('cash_movement_id');
            $table->dropConstrainedForeignId('finance_movement_id');
            $table->dropConstrainedForeignId('finance_account_id');
            $table->dropConstrainedForeignId('personal_id');
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn(['number', 'reference', 'source', 'status', 'cancelled_at', 'cancel_reason']);
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropColumn(['payee', 'recurring', 'frequency', 'sort_order']);
        });

        Schema::dropIfExists('finance_movements');
        Schema::dropIfExists('finance_accounts');
    }
};
