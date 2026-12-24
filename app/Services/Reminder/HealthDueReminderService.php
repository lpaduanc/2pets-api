<?php

namespace App\Services\Reminder;

use App\DataTransferObjects\HealthDueNotice;
use App\Enums\ReminderType;
use App\Models\PetDeworming;
use App\Models\ReminderPreference;
use App\Models\Vaccination;
use App\Support\BusinessClock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisos de próxima dose de vacina e de vermífugo.
 *
 * O `Reminder` só nasce na hora do envio. Agendá-lo antes deixaria um lembrete pendente velho
 * quando a dose é aplicada, muda de data ou é excluída.
 */
final class HealthDueReminderService
{
    private const DEFAULT_DAYS_BEFORE = 7;

    /** Teto aceito em `PUT /reminders/preferences`: limita o que a consulta precisa varrer. */
    private const MAX_DAYS_BEFORE = 90;

    private const CHUNK_SIZE = 200;

    public function __construct(private readonly HealthDueNoticeSender $sender) {}

    /** @return int quantos avisos saíram */
    public function sendVaccinations(): int
    {
        return $this->sendDue(
            Vaccination::query()->latestPerType(),
            'next_dose_date',
            ReminderType::VACCINATION,
            fn (Vaccination $vaccination): HealthDueNotice => HealthDueNotice::forVaccination($vaccination),
        );
    }

    /** @return int quantos avisos saíram */
    public function sendDewormings(): int
    {
        return $this->sendDue(
            PetDeworming::query()->latestPerPet(),
            'next_date',
            ReminderType::DEWORMING,
            fn (PetDeworming $deworming): HealthDueNotice => HealthDueNotice::forDeworming($deworming),
        );
    }

    private function sendDue(Builder $latestRecords, string $dueColumn, ReminderType $type, Closure $toNotice): int
    {
        $sent = 0;

        $this->withinLongestWindow($latestRecords, $dueColumn)
            ->chunkById(self::CHUNK_SIZE, function (Collection $records) use (&$sent, $dueColumn, $type, $toNotice): void {
                $sent += $this->insideTutorWindow($records, $dueColumn, $type)
                    ->filter(fn (Model $record): bool => $this->sendSafely($record, $toNotice))
                    ->count();
            });

        return $sent;
    }

    /** Conta desativada fica de fora sem gravar a trava: se voltar dentro da janela, é avisada. */
    private function withinLongestWindow(Builder $query, string $dueColumn): Builder
    {
        $today = BusinessClock::today();

        return $query
            ->whereDate($dueColumn, '>=', $today->toDateString())
            ->whereDate($dueColumn, '<=', $today->addDays(self::MAX_DAYS_BEFORE)->toDateString())
            ->whereHas('pet.user', fn (Builder $user) => $user->whereNull('deactivated_at'))
            ->with('pet.user');
    }

    /** Janela, não um dia exato: se o comando falhar num dia, o aviso sai no seguinte. */
    private function insideTutorWindow(Collection $records, string $dueColumn, ReminderType $type): Collection
    {
        $daysBefore = ReminderPreference::query()
            ->whereIn('user_id', $records->pluck('pet.user_id')->unique())
            ->where('type', $type->value)
            ->pluck('days_before', 'user_id');

        return $records->filter(fn (Model $record): bool => $record->{$dueColumn}->lte(
            BusinessClock::today()->addDays($daysBefore->get($record->pet->user_id, self::DEFAULT_DAYS_BEFORE)),
        ));
    }

    private function sendSafely(Model $record, Closure $toNotice): bool
    {
        try {
            return $this->sender->sendOnce($toNotice($record));
        } catch (Throwable $exception) {
            Log::error('Health due reminder failed', [
                'record' => $record::class,
                'record_id' => $record->getKey(),
                'pet_id' => $record->pet_id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
