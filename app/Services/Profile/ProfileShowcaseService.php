<?php

namespace App\Services\Profile;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Capa e galeria da página pública do profissional.
 *
 * Toda foto é buscada pela relação do PRÓPRIO usuário: id de foto alheia dá 404, nunca edita.
 */
final class ProfileShowcaseService
{
    public const MAX_PHOTOS = 12;

    public function __construct(private readonly ShowcaseImageNormalizer $normalizer) {}

    public function updateCover(User $user, UploadedFile $photo): void
    {
        // `singleFile()` apaga a capa anterior só depois que a nova entra.
        $this->store($user, $photo, User::MEDIA_COVER);
    }

    public function removeCover(User $user): void
    {
        $user->clearMediaCollection(User::MEDIA_COVER);
    }

    public function addPhoto(User $user, UploadedFile $photo, ?string $caption): void
    {
        DB::transaction(function () use ($user, $photo, $caption): void {
            // Trava o dono: dois envios ao mesmo tempo passariam juntos pelo limite.
            User::whereKey($user->id)->lockForUpdate()->first();
            $this->assertHasRoom($user);
            $this->store($user, $photo, User::MEDIA_GALLERY, $caption);
        });
    }

    public function updateCaption(User $user, int $mediaId, ?string $caption): void
    {
        $this->findPhoto($user, $mediaId)->setCustomProperty('caption', $caption)->save();
    }

    public function removePhoto(User $user, int $mediaId): void
    {
        $this->findPhoto($user, $mediaId)->delete();
    }

    /**
     * @param  list<int>  $mediaIds
     */
    public function reorder(User $user, array $mediaIds): void
    {
        $current = $this->photos($user)->pluck('id');

        // Lista parcial embaralharia as fotos que ficaram de fora.
        if ($current->sort()->values()->all() !== collect($mediaIds)->sort()->values()->all()) {
            throw ValidationException::withMessages([
                'photo_ids' => 'A galeria mudou. Atualize a página e tente de novo.',
            ]);
        }

        Media::setNewOrder($mediaIds);
    }

    private function photos(User $user)
    {
        return $user->media()->where('collection_name', User::MEDIA_GALLERY);
    }

    private function findPhoto(User $user, int $mediaId): Media
    {
        return $this->photos($user)->findOrFail($mediaId);
    }

    private function assertHasRoom(User $user): void
    {
        if ($this->photos($user)->count() < self::MAX_PHOTOS) {
            return;
        }

        throw ValidationException::withMessages([
            'photo' => 'A galeria aceita até '.self::MAX_PHOTOS.' fotos. Remova uma para enviar outra.',
        ]);
    }

    private function store(User $user, UploadedFile $photo, string $collection, ?string $caption = null): void
    {
        try {
            $path = $this->normalizer->toJpeg($photo);

            $user->addMedia($path)
                ->usingFileName(basename($path))
                ->withCustomProperties(['caption' => $caption])
                ->toMediaCollection($collection);
        } catch (Throwable $e) {
            Log::error('ProfileShowcaseService: falha ao guardar foto', [
                'user_id' => $user->id,
                'collection' => $collection,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'photo' => 'Não foi possível salvar a foto. Tente novamente.',
            ]);
        }
    }
}
