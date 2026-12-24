<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Número do RG Animal emitido pelo SinPatinhas (gov.br). Texto livre: o governo não publica
 * o formato do número, e uma máscara errada recusaria documento válido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pets', function (Blueprint $table) {
            $table->string('animal_registry_number', 50)->nullable()->after('microchip_number');
        });
    }

    public function down(): void
    {
        Schema::table('pets', function (Blueprint $table) {
            $table->dropColumn('animal_registry_number');
        });
    }
};
