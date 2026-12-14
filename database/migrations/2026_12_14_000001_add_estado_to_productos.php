<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `productos.estado` (1 = nuevo, 2 = reconstruido) viene de la base del
     * sitio y ninguna migración la creaba: una base armada desde cero (la de
     * pruebas) no la tenía y la portada daba 500. En el servidor ya existe,
     * así que ahí esta migración no hace nada.
     */
    public function up(): void
    {
        if (Schema::hasColumn('productos', 'estado')) {
            return;
        }

        Schema::table('productos', function (Blueprint $table): void {
            $table->tinyInteger('estado')->nullable();
        });
    }

    /** No se borra: en el servidor la columna es anterior a esta migración. */
    public function down(): void
    {
    }
};
