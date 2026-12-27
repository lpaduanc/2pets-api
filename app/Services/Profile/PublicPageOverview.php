<?php

namespace App\Services\Profile;

use App\Models\Professional;
use App\Models\User;

/**
 * "Minha página" no app do profissional: links, fotos e o que ainda falta preencher.
 */
final class PublicPageOverview
{
    private const MIN_DESCRIPTION_LENGTH = 80;

    private const MIN_GALLERY_PHOTOS = 3;

    public function __construct(private readonly PublicProfileDetails $details) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        // Recarrega sempre: a mesma requisição acabou de incluir ou apagar uma foto.
        $user->load(['media', 'professional.services']);
        $items = $this->checklist($user, $user->professional);
        $done = count(array_filter($items));

        return [
            'name' => $user->professional->business_name ?: $user->name,
            'avatar_url' => $user->avatar_url,
            // Fora do ar (cadastro em análise, conta suspensa) o link responde 404.
            'is_published' => User::whereKey($user->id)->visibleProfessional()->exists(),
            'public_url' => self::publicUrl($user),
            'share_url' => $this->details->shareUrl($user),
            'whatsapp_number' => $user->professional->whatsapp_number,
            'cover_photo_url' => $user->getFirstMediaUrl(User::MEDIA_COVER) ?: null,
            'gallery_photos' => $this->details->gallery($user),
            'gallery_limit' => ProfileShowcaseService::MAX_PHOTOS,
            'completeness' => [
                'percent' => (int) round($done / count($items) * 100),
                'items' => collect($items)
                    ->map(fn (bool $isDone, string $key): array => ['key' => $key, 'done' => $isDone])
                    ->values()
                    ->all(),
            ],
        ];
    }

    public static function publicUrl(User $user): string
    {
        return rtrim((string) config('app.frontend_tutor_url'), '/')."/profissional/{$user->id}";
    }

    /**
     * @return array<string, bool>
     */
    private function checklist(User $user, Professional $professional): array
    {
        return [
            'avatar' => $user->avatar_url !== null,
            'cover' => $user->hasMedia(User::MEDIA_COVER),
            'gallery' => $user->getMedia(User::MEDIA_GALLERY)->count() >= self::MIN_GALLERY_PHOTOS,
            'description' => mb_strlen((string) $professional->description) >= self::MIN_DESCRIPTION_LENGTH,
            'services' => $professional->services->contains('active', true),
            'schedule' => ! empty($professional->working_days) && $professional->opening_hours && $professional->closing_hours,
            'species' => ! empty($professional->species_served),
            'highlights' => $this->details->for($user)['highlights'] !== [],
            'whatsapp' => ! empty($professional->whatsapp_number),
        ];
    }
}
