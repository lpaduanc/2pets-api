<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lembrete de remédio por dose. A agenda é calculada (`App\Support\Medication\DoseSchedule`):
 * `medication_doses` só tem linha quando a dose foi avisada ou registrada, e o índice único é a
 * trava contra aviso repetido.
 */
return new class extends Migration
{
    private const REMINDERS_INDEX = 'idx_pet_medications_dose_reminders';

    public function up(): void
    {
        Schema::table('pet_medications', function (Blueprint $table): void {
            $table->unsignedSmallInteger('dose_interval_hours')->nullable();
            $table->string('first_dose_time', 5)->nullable()->comment('HH:MM, horário de parede em America/Sao_Paulo');
            $table->boolean('reminders_enabled')->default(false);
            $table->foreignId('prescription_item_id')->nullable()->index()->constrained('prescription_items')->nullOnDelete();
        });

        Schema::create('medication_doses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pet_medication_id')->constrained('pet_medications')->cascadeOnDelete();
            $table->timestamp('scheduled_at');
            $table->enum('status', ['given', 'skipped'])->nullable()->comment('Null = ainda não registrada');
            $table->timestamp('recorded_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['pet_medication_id', 'scheduled_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // `reminders:medication-doses` roda a cada 5 min e só lê estas linhas.
            DB::statement('CREATE INDEX '.self::REMINDERS_INDEX.' ON pet_medications (id) WHERE reminders_enabled AND active AND deleted_at IS NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('medication_doses');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS '.self::REMINDERS_INDEX);
        }

        Schema::table('pet_medications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('prescription_item_id');
            $table->dropColumn(['dose_interval_hours', 'first_dose_time', 'reminders_enabled']);
        });
    }
};
