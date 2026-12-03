<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UUID que genera la app de escritorio al crear sin conexión: reintentar el
     * mismo POST devuelve la fila que ya existe en vez de duplicarla.
     */
    public function up(): void
    {
        foreach (['kids', 'contacts'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('client_id', 36)->nullable()->unique()->after('id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['kids', 'contacts'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropUnique(['client_id']);
                $table->dropColumn('client_id');
            });
        }
    }
};
