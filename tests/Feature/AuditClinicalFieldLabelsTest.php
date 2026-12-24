<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\Hospitalization;
use App\Models\Pet;
use App\Models\PetDeworming;
use App\Models\PetMedication;
use App\Models\Surgery;
use App\Models\User;
use App\Models\Vaccination;
use App\Notifications\PetUpdatedByVet;
use App\Services\Audit\AuditDiffFormatter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Campo novo no `$fillable` sem rótulo apareceria em inglês para o tutor. */
class AuditClinicalFieldLabelsTest extends TestCase
{
    /** Palavras que são iguais nos dois idiomas. */
    private const SAME_IN_BOTH_LANGUAGES = ['status'];

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    #[DataProvider('auditedModels')]
    public function test_every_audited_field_has_a_portuguese_label(string $model): void
    {
        $fields = array_diff((new $model)->getFillable(), self::SAME_IN_BOTH_LANGUAGES);
        $rows = (new AuditDiffFormatter)->diff([], array_fill_keys($fields, '1'));

        $this->assertCount(count($fields), $rows);
        foreach ($rows as $row) {
            $this->assertNotSame(Str::headline($row['field']), $row['label'], "{$model}: {$row['field']} sem rótulo pt-BR");
        }
    }

    public function test_lost_pet_fields_are_readable(): void
    {
        $rows = (new AuditDiffFormatter)->diff(
            ['is_lost' => false, 'lost_alert_message' => null],
            ['is_lost' => true, 'lost_alert_message' => 'Fugiu no parque'],
        );

        $this->assertSame(
            ['Pet perdido: Não → Sim', 'Mensagem do alerta de perdido: — → Fugiu no parque'],
            array_column($rows, 'text'),
        );
    }

    public function test_email_to_the_tutor_never_lists_column_names(): void
    {
        $changed = ['breed', 'breed_id', 'microchip_number', 'is_lost', 'lost_since', 'coluna_nova'];
        $lines = $this->emailLines($changed);

        $this->assertContains('Campos alterados: raça, número do microchip, pet perdido.', $lines);
        $this->assertStringNotContainsString('Campos alterados', implode(' ', $this->emailLines(['coluna_nova'])));
    }

    /**
     * @param  list<string>  $changedFields
     * @return list<string>
     */
    private function emailLines(array $changedFields): array
    {
        $pet = (new Pet)->forceFill(['id' => 1, 'name' => 'Bella']);
        $vet = (new User)->forceFill(['id' => 2, 'name' => 'Ana']);

        return (new PetUpdatedByVet($pet, $vet, 'pet_info', ['field_summary' => $changedFields]))->toMail($vet)->introLines;
    }

    /** @return array<string, array{class-string}> */
    public static function auditedModels(): array
    {
        $models = [Pet::class, Vaccination::class, PetDeworming::class, PetMedication::class, Surgery::class, Exam::class, Hospitalization::class];

        return array_combine(array_map('class_basename', $models), array_map(fn (string $model): array => [$model], $models));
    }
}
