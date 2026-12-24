<?php

namespace App\Support\Audit;

use Illuminate\Support\Str;

/**
 * Nome pt-BR dos campos auditados — fonte única do diff de auditoria, da "Atividade recente" e
 * do e-mail ao tutor. Os do pet repetem `vetAccess.audit.petField_*` do 2pets-tutor.
 */
final class AuditFieldLabels
{
    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'name' => 'Nome',
        'status' => 'Status',
        'notes' => 'Observações',
        'weight' => 'Peso',
        'weight_kg' => 'Peso',
        'price' => 'Preço',
        'total' => 'Total',
        'amount' => 'Valor',
        'amount_cents' => 'Valor',
        'active' => 'Ativo',
        'is_active' => 'Ativo',
        'email' => 'E-mail',
        'phone' => 'Telefone',
        'role' => 'Cargo',
        'organization_id' => 'Organização',
        'user_id' => 'Usuário',
        'cnpj' => 'CNPJ',
        'business_name' => 'Razão social',

        // Cadastro do pet
        'species' => 'Espécie',
        'breed' => 'Raça',
        'breed_id' => 'Raça',
        'birth_date' => 'Data de nascimento',
        'birthday_month' => 'Mês do aniversário',
        'birthday_day' => 'Dia do aniversário',
        'gender' => 'Sexo',
        'size' => 'Porte',
        'color' => 'Cor',
        'coat_colors' => 'Cores da pelagem',
        'neutered' => 'Castrado',
        'neutered_status' => 'Castrado',
        'microchip_number' => 'Número do microchip',
        'animal_registry_number' => 'RG Animal',
        'blood_type' => 'Tipo sanguíneo',
        'allergies' => 'Alergias',
        'food_types' => 'Tipo de alimentação',
        'food_brand' => 'Marca da ração',
        'dietary_restrictions' => 'Restrições alimentares',
        'food_allergies' => 'Alergias alimentares',
        'food_allergies_other' => 'Outras alergias alimentares',
        'chronic_diseases' => 'Doenças crônicas',
        'chronic_conditions' => 'Condições crônicas',
        'surgeries' => 'Cirurgias',
        'previous_hospitalizations' => 'Internações anteriores',
        'current_medications' => 'Medicamentos em uso',
        'temperament' => 'Temperamento',
        'behavior_notes' => 'Notas de comportamento',
        'social_with' => 'Com quem socializa bem',
        'does_exercise' => 'Pratica exercício',
        'exercise_types' => 'Tipos de exercício',
        'exercise_frequency' => 'Frequência de exercício',
        'daily_walk' => 'Passeio diário',
        'docile_with_strangers' => 'Dócil com estranhos',
        'docile_with_animals' => 'Dócil com outros animais',
        'image_url' => 'Foto',
        'public_id' => 'Identificador da carteirinha',
        'is_lost' => 'Pet perdido',
        'lost_alert_message' => 'Mensagem do alerta de perdido',
        'lost_since' => 'Data em que se perdeu',

        // Registros clínicos: vínculos
        'pet_id' => 'Pet',
        'professional_id' => 'Profissional',
        'veterinarian_id' => 'Veterinário',
        'prescribed_by' => 'Prescrito por',
        'appointment_id' => 'Agendamento',
        'inventory_id' => 'Item de estoque',
        'product_id' => 'Produto',
        'product_batch_id' => 'Lote do produto',
        'indicating_medical_record_id' => 'Prontuário de indicação',
        'box_id' => 'Box',
        'exam_type_id' => 'Tipo de exame (código)',

        // Vacina e vermífugo
        'vaccine_name' => 'Vacina',
        'manufacturer' => 'Fabricante',
        'batch_number' => 'Lote',
        'expiry_date' => 'Validade',
        'application_date' => 'Data de aplicação',
        'next_dose_date' => 'Próxima dose',
        'dose_number' => 'Número da dose',
        'adverse_reactions' => 'Reações adversas',
        'product_name' => 'Nome do produto',
        'applied_date' => 'Data de aplicação',
        'next_date' => 'Próxima aplicação',
        'weight_at_application' => 'Peso na aplicação',

        // Medicação
        'dosage' => 'Dosagem',
        'frequency' => 'Frequência',
        'start_date' => 'Início',
        'end_date' => 'Término',
        'deactivation_reason' => 'Motivo da desativação',
        'dose_interval_hours' => 'Intervalo entre doses (horas)',
        'first_dose_time' => 'Horário da primeira dose',
        'reminders_enabled' => 'Lembrete de dose',
        'prescription_item_id' => 'Item da receita',

        // Cirurgia, exame e internação
        'surgery_date' => 'Data da cirurgia',
        'surgery_type' => 'Tipo de cirurgia',
        'pre_op_notes' => 'Observações pré-operatórias',
        'procedure_description' => 'Descrição do procedimento',
        'post_op_notes' => 'Observações pós-operatórias',
        'anesthesia_used' => 'Anestesia utilizada',
        'complications' => 'Complicações',
        'exam_type' => 'Tipo de exame',
        'exam_name' => 'Exame',
        'exam_date' => 'Data do exame',
        'report_html' => 'Laudo',
        'findings' => 'Achados',
        'conclusion' => 'Conclusão',
        'admission_date' => 'Data de admissão',
        'discharge_date' => 'Data da alta',
        'estimated_discharge_date' => 'Previsão de alta',
        'reason' => 'Motivo',
        'risk_level' => 'Nível de risco',
        'discharge_summary' => 'Resumo da alta',
        'medications' => 'Medicações',
    ];

    /**
     * Campo que só repete outro da mesma alteração => o campo que já o representa.
     *
     * @var array<string, string>
     */
    private const REDUNDANT_WITH = [
        'breed_id' => 'breed',
        'neutered' => 'neutered_status',
        'lost_alert_message' => 'is_lost',
        'lost_since' => 'is_lost',
    ];

    public static function labelFor(string $field): ?string
    {
        return self::LABELS[$field] ?? null;
    }

    /**
     * Rótulos para uso no meio de uma frase. Campo sem rótulo fica de fora: nome de coluna não
     * pode chegar ao usuário.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function inlineLabels(array $fields): array
    {
        return collect($fields)
            ->reject(fn (string $field): bool => in_array(self::REDUNDANT_WITH[$field] ?? null, $fields, true))
            ->map(fn (string $field): ?string => self::labelFor($field))
            ->filter()
            ->map(self::lowercaseUnlessAcronym(...))
            ->unique()
            ->values()
            ->all();
    }

    /** "Peso" vira "peso", mas "CNPJ" e "RG Animal" ficam como estão. */
    private static function lowercaseUnlessAcronym(string $label): string
    {
        return preg_match('/^\p{Lu}{2}/u', $label) === 1 ? $label : Str::lcfirst($label);
    }
}
