<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp da página pública. Separado de `users.phone`, que só aparece para quem está logado:
 * preencher este campo É a autorização para publicar o número.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('professionals', function (Blueprint $table): void {
            $table->string('whatsapp_number', 11)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('professionals', function (Blueprint $table): void {
            $table->dropColumn('whatsapp_number');
        });
    }
};
