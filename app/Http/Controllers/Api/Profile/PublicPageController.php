<?php

namespace App\Http\Controllers\Api\Profile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\ShowcasePhotoRequest;
use App\Http\Requests\Profile\UpdateWhatsAppRequest;
use App\Models\User;
use App\Services\Profile\ProfileShowcaseService;
use App\Services\Profile\PublicPageOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Minha página". Toda ação responde a página inteira: a tela troca o estado pela resposta e o
 * indicador de perfil completo já vem atualizado.
 */
class PublicPageController extends Controller
{
    public function __construct(
        private readonly ProfileShowcaseService $showcase,
        private readonly PublicPageOverview $overview,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->respond($this->professional($request));
    }

    public function updateCover(ShowcasePhotoRequest $request): JsonResponse
    {
        $user = $this->professional($request);
        $this->showcase->updateCover($user, $request->file('photo'));

        return $this->respond($user);
    }

    public function destroyCover(Request $request): JsonResponse
    {
        $user = $this->professional($request);
        $this->showcase->removeCover($user);

        return $this->respond($user);
    }

    public function storePhoto(ShowcasePhotoRequest $request): JsonResponse
    {
        $user = $this->professional($request);
        $this->showcase->addPhoto($user, $request->file('photo'), $request->validated('caption'));

        return $this->respond($user);
    }

    public function updateCaption(Request $request, int $mediaId): JsonResponse
    {
        $user = $this->professional($request);
        $data = $request->validate(['caption' => ['nullable', 'string', 'max:'.ShowcasePhotoRequest::MAX_CAPTION]]);
        $this->showcase->updateCaption($user, $mediaId, $data['caption'] ?? null);

        return $this->respond($user);
    }

    public function reorder(Request $request): JsonResponse
    {
        $user = $this->professional($request);
        $data = $request->validate([
            'photo_ids' => ['required', 'array'],
            'photo_ids.*' => ['integer', 'distinct'],
        ]);
        $this->showcase->reorder($user, array_map(intval(...), $data['photo_ids']));

        return $this->respond($user);
    }

    public function destroyPhoto(Request $request, int $mediaId): JsonResponse
    {
        $user = $this->professional($request);
        $this->showcase->removePhoto($user, $mediaId);

        return $this->respond($user);
    }

    public function updateWhatsApp(UpdateWhatsAppRequest $request): JsonResponse
    {
        $user = $this->professional($request);
        $user->professional->update($request->validated());

        return $this->respond($user);
    }

    /** Tutor e membro de equipe sem cadastro profissional não têm página pública. */
    private function professional(Request $request): User
    {
        $user = $request->user();
        abort_if($user->professional === null, 403, 'Esta conta não tem página pública.');

        return $user;
    }

    private function respond(User $user): JsonResponse
    {
        return response()->json(['data' => $this->overview->for($user)]);
    }
}
