<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfessionalSearchResource;
use App\Models\Favorite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $favorites = Favorite::where('user_id', $request->user()->id)
            ->with(['professional.professional', 'professional.professional.services', 'professional.media'])
            ->latest()
            ->paginate(15);

        // `through()` keeps the paginator shape, nesting items under data.data.data
        // on the client. Flatten to a plain array of items.
        $items = $favorites->getCollection()->map(fn ($fav) => [
            'id' => $fav->id,
            'professional' => new ProfessionalSearchResource($fav->professional),
            'created_at' => $fav->created_at,
        ])->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $favorites->currentPage(),
                'last_page' => $favorites->lastPage(),
                'total' => $favorites->total(),
            ],
        ]);
    }

    public function toggle(Request $request, int $professionalId): JsonResponse
    {
        $userId = $request->user()->id;

        $existing = Favorite::where('user_id', $userId)
            ->where('professional_id', $professionalId)
            ->first();

        if ($existing) {
            $existing->delete();

            return response()->json([
                'favorited' => false,
                'message' => 'Profissional removido dos favoritos',
            ]);
        }

        // O favorito removido fica como excluído e o par é único na tabela: criar outro quebrava
        // quem favoritava de novo.
        Favorite::withTrashed()
            ->firstOrCreate(['user_id' => $userId, 'professional_id' => $professionalId])
            ->restore();

        return response()->json([
            'favorited' => true,
            'message' => 'Profissional adicionado aos favoritos',
        ], 201);
    }

    public function check(Request $request, int $professionalId): JsonResponse
    {
        $favorited = Favorite::where('user_id', $request->user()->id)
            ->where('professional_id', $professionalId)
            ->exists();

        return response()->json(['favorited' => $favorited]);
    }
}
