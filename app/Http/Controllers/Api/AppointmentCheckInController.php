<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Services\Booking\Agenda\AgendaTeam;
use App\Services\Booking\AppointmentCheckInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST professional/appointments/{id}/check-in — item 21 do backlog gap-simplesvet.
 * Check-in é recepção: vale para o próprio profissional ou para quem gere a agenda da equipe
 * (`AgendaTeam`). Iniciar o atendimento continua só de quem atende.
 */
class AppointmentCheckInController extends Controller
{
    public function __construct(private readonly AppointmentCheckInService $checkInService, private readonly AgendaTeam $agendaTeam) {}

    public function __invoke(Request $request, int $id): JsonResponse
    {
        $appointment = $this->agendaTeam->findManageable($request->user(), $id);
        $appointment = $this->checkInService->checkIn($appointment);

        return response()->json([
            'message' => 'Check-in realizado.',
            'data' => new AppointmentResource($appointment),
        ]);
    }
}
