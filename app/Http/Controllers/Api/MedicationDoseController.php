<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Medication\ListMedicationDosesRequest;
use App\Http\Requests\Medication\RecordMedicationDoseRequest;
use App\Http\Resources\MedicationDoseResource;
use App\Services\Medication\MedicationDoseAgenda;
use App\Services\Medication\MedicationDoseRecorder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Agenda de remédios do tutor (`/api/me/medication-doses`): só pets do próprio usuário. */
class MedicationDoseController extends Controller
{
    public function index(ListMedicationDosesRequest $request, MedicationDoseAgenda $agenda): AnonymousResourceCollection
    {
        return MedicationDoseResource::collection($agenda->forDay($request->user(), $request->day()));
    }

    public function store(RecordMedicationDoseRequest $request, MedicationDoseRecorder $recorder): MedicationDoseResource
    {
        return new MedicationDoseResource($recorder->record(
            $request->user(),
            $request->medicationId(),
            $request->scheduledAt(),
            $request->status(),
        ));
    }
}
