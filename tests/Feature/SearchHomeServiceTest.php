<?php

namespace Tests\Feature;

use App\Models\Professional;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Filtro "Atende em casa" da busca pública (`home_service`). */
class SearchHomeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_only_professionals_who_serve_at_home(): void
    {
        $mobileVet = $this->professional(['professional_type' => 'vet', 'service_radius_km' => null]);
        $clinicWithVisit = $this->professional(['professional_type' => 'clinic', 'service_radius_km' => null, 'home_visit_available' => true]);
        $mobileGroomer = $this->professional(['professional_type' => 'grooming', 'service_radius_km' => 8]);
        $this->professional(['professional_type' => 'grooming', 'service_radius_km' => null]);
        $this->professional(['professional_type' => 'clinic', 'service_radius_km' => null, 'home_visit_available' => false]);
        // Raio legado em tipo de ponto fixo não significa atendimento em casa.
        $this->professional(['professional_type' => 'petshop', 'service_radius_km' => 10]);

        $this->assertEqualsCanonicalizing(
            [$mobileVet->id, $clinicWithVisit->id, $mobileGroomer->id],
            $this->searchIds('home_service=1'),
        );
    }

    public function test_combines_with_professional_type(): void
    {
        $this->professional(['professional_type' => 'vet']);
        $clinicWithVisit = $this->professional(['professional_type' => 'clinic', 'home_visit_available' => true]);

        $this->assertSame([$clinicWithVisit->id], $this->searchIds('home_service=1&professional_type=clinic'));
    }

    /** Sem o filtro na chave do cache, a segunda busca receberia o resultado da primeira. */
    public function test_filtered_and_unfiltered_searches_do_not_share_cache(): void
    {
        $this->professional(['professional_type' => 'petshop', 'service_radius_km' => null]);

        $this->assertCount(1, $this->searchIds(''));
        $this->assertCount(0, $this->searchIds('home_service=1'));
        $this->assertCount(1, $this->searchIds('home_service=0'));
    }

    public function test_rejects_invalid_value(): void
    {
        $this->getJson('/api/public/search?home_service=talvez')->assertUnprocessable();
    }

    /** @return list<int> */
    private function searchIds(string $query): array
    {
        return $this->getJson("/api/public/search?{$query}")->assertOk()->json('data.*.id');
    }

    private function professional(array $attributes): User
    {
        $user = User::factory()->professional()->create([
            'profile_completed' => true,
            'registration_status' => 'approved',
            'is_suspended' => false,
        ]);
        Professional::factory()->create(['user_id' => $user->id, ...$attributes]);

        return $user;
    }

    /** O app serializa o booleano como texto; as duas formas precisam valer. */
    public function test_boolean_filters_accept_the_text_form_sent_by_the_app(): void
    {
        $this->getJson('/api/public/search?home_service=true')->assertOk();
        $this->getJson('/api/public/search?available_now=true')->assertOk();
        $this->getJson('/api/public/search?home_service=false&available_now=false')->assertOk();
    }
}
