<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Novedades de la campana (§14.4): avisos dirigidos a una persona concreta
 * («llegó tu paciente», «resultados listos», «pago recibido»).
 *
 * Lo que «requiere atención» (vacunas atrasadas, stock bajo…) no se guarda:
 * se calcula en vivo y desaparece solo cuando se resuelve.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('title', 160);
            $table->string('body', 255)->nullable();
            $table->string('url', 255)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'company_id', 'read_at']);
            $table->index(['user_id', 'company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
