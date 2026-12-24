<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PetMedicationResource;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Services\Medical\PrescriptionMedicationPromotionService;
use App\Support\Medication\TreatmentDuration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /prescriptions/{prescriptionId}/items/{itemId}/promote-to-medication` — doc de domínio
 * docs/atendimento-veterinario/02-receituario-dominio.md §5.2. Ação do TUTOR, nunca do
 * profissional: por isso fica fora do prefixo `professional/`, ao contrário do resto do
 * controller de prescrições.
 */
final class PrescriptionItemPromotionController extends Controller
{
    public function __construct(
        private readonly PrescriptionMedicationPromotionService $promotionService,
    ) {}

    public function __invoke(Request $request, int $prescriptionId, int $itemId): JsonResponse
    {
        $item = $this->itemOwnedByTutor($request, $prescriptionId, $itemId);
        $prescription = $item->prescription;

        $this->assertPromotable($prescription, $item);

        $medication = $this->promotionService->promote($item, $prescription);

        return response()->json([
            'data' => new PetMedicationResource($medication->fresh()),
            'message' => $medication->wasRecentlyCreated
                ? 'Medicação adicionada à lista do pet.'
                : 'Esta medicação já está na lista do pet.',
        ], $medication->wasRecentlyCreated ? 201 : 200);
    }

    private function itemOwnedByTutor(Request $request, int $prescriptionId, int $itemId): PrescriptionItem
    {
        $item = PrescriptionItem::with('prescription.pet')
            ->where('prescription_id', $prescriptionId)
            ->findOrFail($itemId);

        $pet = $item->prescription->pet;

        if ($pet === null || $pet->user_id !== $request->user()->id) {
            abort(403, 'Somente o tutor do pet pode adicionar esta medicação à lista.');
        }

        return $item;
    }

    private function assertPromotable(Prescription $prescription, PrescriptionItem $item): void
    {
        // Prescrição não emitida nunca aparece para o tutor (contrato §6) — mesma regra do
        // rascunho de prontuário.
        abort_if(! $prescription->isIssued(), 404);

        abort_if($prescription->isCanceled(), 422, 'Esta receita foi cancelada pelo profissional. A medicação não pode ser adicionada à lista.');

        // Sem uso contínuo e sem número de dias, a medicação ficaria "em uso" para sempre.
        abort_if(
            ! $item->is_continuous_use && TreatmentDuration::days($item->duration_text) === null,
            422,
            'Este item não é de uso contínuo nem tem a duração em dias informada pelo profissional.'
        );
    }
}
