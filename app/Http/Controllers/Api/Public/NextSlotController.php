<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Booking\NextAvailableSlotFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * GET public/professionals/{id}/next-slot — separado do perfil para a página não esperar o
 * cálculo da agenda. Público: revela só o próximo horário, nunca quem ou quantos já marcaram.
 */
class NextSlotController extends Controller
{
    private const CACHE_SECONDS = 60;

    public function __invoke(int $id, NextAvailableSlotFinder $finder): JsonResponse
    {
        $professional = User::whereKey($id)->visibleProfessional()->with('professional.services')->first();
        abort_if($professional === null, 404, 'Professional not found');

        // Em array porque o cache não guarda `null`, e "sem horário" é a resposta mais cara.
        $result = Cache::remember(
            "public-profile:next-slot:{$id}",
            self::CACHE_SECONDS,
            fn (): array => ['starts_at' => $finder->for($professional)?->format('Y-m-d\TH:i')],
        );

        // Hora de Brasília, sem fuso: é a hora que a pessoa vai encontrar na porta.
        return response()->json(['data' => $result]);
    }
}
