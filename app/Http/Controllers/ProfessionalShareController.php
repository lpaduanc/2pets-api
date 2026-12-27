<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Profile\PublicPageOverview;
use App\Services\Profile\PublicProfileDetails;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Página de prévia do link compartilhado — ver `routes/web.php`. */
class ProfessionalShareController extends Controller
{
    private const DESCRIPTION_LENGTH = 160;

    public function __invoke(int $id, PublicProfileDetails $details): Response
    {
        $user = User::whereKey($id)
            ->visibleProfessional()
            ->with(['professional', 'media'])
            ->firstOrFail();

        return response()
            ->view('share.professional', [
                'title' => $this->title($user),
                'description' => $this->description($user),
                'image' => $this->image($user),
                'shareUrl' => $details->shareUrl($user),
                'publicUrl' => PublicPageOverview::publicUrl($user),
            ])
            ->header('Cache-Control', 'public, max-age=300');
    }

    private function title(User $user): string
    {
        $name = $user->professional?->business_name ?: $user->name;
        $type = $user->professional?->professional_type?->label();

        return $type ? "{$name} — {$type}" : $name;
    }

    private function description(User $user): string
    {
        $text = Str::squish((string) $user->professional?->description);

        if ($text !== '') {
            return Str::limit($text, self::DESCRIPTION_LENGTH);
        }

        $place = implode('/', array_filter([$user->city, $user->state]));

        return $place === '' ? 'Veja serviços e avaliações e agende pelo 2pets.' : "Atende em {$place}. Veja serviços e avaliações e agende pelo 2pets.";
    }

    private function image(User $user): ?string
    {
        return $user->avatar_url
            ?? ($user->getFirstMediaUrl(User::MEDIA_COVER) ?: null)
            ?? ($user->getFirstMediaUrl(User::MEDIA_GALLERY) ?: null);
    }
}
