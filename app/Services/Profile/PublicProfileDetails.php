<?php

namespace App\Services\Profile;

use App\Enums\PetSpecies;
use App\Enums\Registration\ProfessionalAdditionalField;
use App\Enums\Registration\ProfessionalServiceItem;
use App\Enums\SizeCategory;
use App\Models\Professional;
use App\Models\Service;
use App\Models\User;
use App\Services\Organization\OrganizationTeamService;
use App\Services\Transport\PetTransportService;
use App\Support\Registration\ProfessionalCapabilityRegistry;
use BackedEnum;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * O que só a PÁGINA do profissional mostra (card de busca e favorito não carregam isto).
 *
 * Os rótulos saem prontos daqui, no idioma do pedido, dos mesmos enums do cadastro: a tela do
 * tutor não mantém uma segunda tradução. Só publica o que o tipo do profissional permite —
 * quem trocou de tipo pode ter marcado antes algo que hoje não se aplica.
 */
final class PublicProfileDetails
{
    public function __construct(private readonly OrganizationTeamService $teamService) {}

    /**
     * Exige `professional` e `media` carregados.
     *
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $professional = $user->professional;

        return [
            'verified' => (bool) $professional?->is_crmv_verified,
            'services_offered' => $this->labelled($professional?->services_offered, ProfessionalServiceItem::class),
            'species_served' => $this->labelled($professional?->species_served, PetSpecies::class),
            'sizes_served' => $this->labelled($professional?->sizes_served, SizeCategory::class),
            'highlights' => [...$this->highlights($professional), ...$this->petTransport($user)],
            'languages_spoken' => $this->offers($professional, ProfessionalAdditionalField::LANGUAGES_SPOKEN)
                ? array_values($professional->languages_spoken ?? [])
                : [],
            'certifications' => array_values($professional?->certifications ?? []),
            'training_methodology' => $this->trainingMethodology($professional),
            // `wa.me` exige o código do país.
            'whatsapp' => $professional?->whatsapp_number ? '55'.$professional->whatsapp_number : null,
            'cover_photo_url' => $user->getFirstMediaUrl(User::MEDIA_COVER) ?: null,
            'gallery_photos' => $this->gallery($user),
        ];
    }

    /**
     * Endereço fixo, nunca o do pedido: vai impresso no QR code do balcão, e atrás de proxy o
     * Laravel montaria `http://` com o host interno.
     */
    public function shareUrl(User $user): string
    {
        return rtrim((string) config('app.share_url'), '/').route('professional.share', ['id' => $user->id], false);
    }

    /**
     * @return list<array{id: int, url: string, caption: ?string}>
     */
    public function gallery(User $user): array
    {
        return $user->getMedia(User::MEDIA_GALLERY)
            ->map(fn (Media $photo): array => [
                'id' => $photo->id,
                'url' => $photo->getUrl(),
                'caption' => $photo->getCustomProperty('caption'),
            ])
            ->values()
            ->all();
    }

    /**
     * Facilidades e diferenciais marcados como "sim".
     *
     * @return list<array{value: string, label: string}>
     */
    private function highlights(?Professional $professional): array
    {
        if ($professional?->professional_type === null) {
            return [];
        }

        $capabilities = ProfessionalCapabilityRegistry::for($professional->professional_type);

        return collect([...$capabilities->differentials, ...$capabilities->facilities])
            ->filter(fn (BackedEnum $feature): bool => (bool) $professional->getAttribute($feature->value))
            ->map(fn (BackedEnum $feature): array => ['value' => $feature->value, 'label' => $feature->label()])
            ->values()
            ->all();
    }

    /**
     * O "Leva e traz" nasce como serviço do sistema no primeiro transporte. Para o tutor é uma
     * facilidade do atendimento, não algo que se agenda sozinho.
     *
     * @return list<array{value: string, label: string}>
     */
    private function petTransport(User $user): array
    {
        $organizationId = $this->teamService->resolveOwnedOrganization($user)?->id;

        $isOffered = Service::query()
            ->where('system_key', PetTransportService::SERVICE_KEY)
            ->where('active', true)
            ->where(fn ($query) => $query
                ->where('professional_id', $user->id)
                ->when($organizationId, fn ($q) => $q->orWhere('organization_id', $organizationId)))
            ->exists();

        return $isOffered
            ? [['value' => PetTransportService::SERVICE_KEY, 'label' => __('registration.pet_transport')]]
            : [];
    }

    /**
     * Valor fora do enum (cadastro antigo gravava texto livre, ex.: "banho_tosa") continua
     * aparecendo, em forma legível: sumir com ele apagaria um serviço que a pessoa oferece.
     *
     * @param  array<int, mixed>|null  $values
     * @param  class-string<BackedEnum>  $enum
     * @return list<array{value: string, label: string}>
     */
    private function labelled(?array $values, string $enum): array
    {
        return collect($values ?? [])
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->unique()
            ->map(fn (string $value): array => [
                'value' => $value,
                'label' => $enum::tryFrom($value)?->label() ?? Str::ucfirst(str_replace('_', ' ', $value)),
            ])
            ->values()
            ->all();
    }

    private function trainingMethodology(?Professional $professional): ?string
    {
        if (! $this->offers($professional, ProfessionalAdditionalField::TRAINING_METHODOLOGY)) {
            return null;
        }

        $value = $professional->training_methodology;

        if (! $value) {
            return null;
        }

        $key = "registration.training_methodology.{$value}";

        return Lang::has($key) ? __($key) : $value;
    }

    private function offers(?Professional $professional, ProfessionalAdditionalField $field): bool
    {
        return $professional?->professional_type !== null
            && ProfessionalCapabilityRegistry::for($professional->professional_type)->allowsAdditionalField($field);
    }
}
