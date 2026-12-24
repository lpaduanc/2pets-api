<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Pet;
use App\Models\Prescription;
use App\Services\Report\InvoicePdfService;
use App\Services\Report\MedicalHistoryPdfService;
use App\Services\Report\PrescriptionPdfService;
use App\Services\Report\RevenueReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ReportController extends Controller
{
    public function __construct(
        private readonly InvoicePdfService $invoicePdfService,
        private readonly PrescriptionPdfService $prescriptionPdfService,
        private readonly MedicalHistoryPdfService $medicalHistoryPdfService,
        private readonly RevenueReportService $revenueService
    ) {}

    public function downloadInvoice(Request $request, int $invoiceId): Response
    {
        $invoice = Invoice::findOrFail($invoiceId);
        Gate::forUser($request->user())->authorize('view', $invoice);

        return $this->invoicePdfService->generate($invoice);
    }

    public function downloadPrescription(Request $request, int $prescriptionId): Response
    {
        // `pet` entra no eager load porque o gate abaixo o lê: `Model::preventLazyLoading()`
        // está ativo fora de produção e o acesso lazy aqui derrubava o download com exceção.
        $prescription = Prescription::with('pet')->findOrFail($prescriptionId);

        $user = $request->user();
        $isAuthor = $prescription->professional_id === $user->id;
        $isTutor = $prescription->pet?->user_id === $user->id;

        if (! $isAuthor && ! $isTutor) {
            abort(403, 'Unauthorized');
        }

        // Contrato §6: prescrição não emitida nunca aparece para o tutor — mesma regra do
        // rascunho de prontuário. O autor pode baixar a própria pré-visualização a qualquer
        // momento.
        if ($isTutor && ! $isAuthor && ! $prescription->isIssued()) {
            abort(404);
        }

        return $this->prescriptionPdfService->generate($prescription);
    }

    public function downloadMedicalHistory(Request $request, int $petId): Response
    {
        $pet = Pet::where('id', $petId)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return $this->medicalHistoryPdfService->generate($pet);
    }

    public function getRevenueReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $report = $this->revenueService->generateReport(
            $request->user(),
            \Carbon\Carbon::parse($validated['start_date']),
            \Carbon\Carbon::parse($validated['end_date'])
        );

        return response()->json(['data' => $report]);
    }
}
