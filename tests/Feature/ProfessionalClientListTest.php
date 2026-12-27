<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Pet;
use App\Models\ProfessionalClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Lista de clientes: só o que a tela mostra, em páginas, com os totais da carteira inteira. */
class ProfessionalClientListTest extends TestCase
{
    use RefreshDatabase;

    private User $professional;

    protected function setUp(): void
    {
        parent::setUp();
        $this->professional = User::factory()->professional()->create();
        Sanctum::actingAs($this->professional);
    }

    public function test_row_has_what_the_screen_shows_and_nothing_private(): void
    {
        $client = $this->client(['name' => 'Ana']);
        Pet::factory()->create(['user_id' => $client->id, 'name' => 'Rex', 'allergies' => 'Dipirona']);
        $this->appointment($client);
        $this->appointment($client);
        // Atendimento com outro profissional não conta aqui.
        $this->appointment($client, User::factory()->professional()->create());

        $response = $this->getJson('/api/professional/clients')->assertOk()
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonPath('data.0.appointments_count', 2)
            ->assertJsonPath('data.0.pets.0.name', 'Rex')
            ->assertJsonMissingPath('summary');

        $this->assertStringNotContainsString('Dipirona', $response->getContent());
        $this->assertStringNotContainsString('consent', $response->getContent());
    }

    public function test_client_from_two_sources_appears_once(): void
    {
        $client = $this->client();
        $this->appointment($client);

        $this->getJson('/api/professional/clients')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_pages_search_status_and_summary_cover_the_whole_book(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->client(['name' => 'Mesmo Nome']);
        }
        $this->client(['name' => 'Zeca', 'email' => 'contato.zeca@example.test', 'deactivated_at' => now(), 'created_at' => now()->subMonths(3)]);

        $first = $this->getJson('/api/professional/clients?per_page=2&with_summary=1')->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('summary', ['total' => 4, 'active' => 3, 'new_this_month' => 3]);
        $second = $this->getJson('/api/professional/clients?per_page=2&page=2')->assertOk();
        $this->assertCount(4, collect($first->json('data'))->merge($second->json('data'))->pluck('id')->unique());

        $this->getJson('/api/professional/clients?q=contato.zeca')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/professional/clients?status=inactive')->assertJsonPath('data.0.name', 'Zeca')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/professional/clients?status=active')->assertJsonPath('meta.total', 3);
    }

    private function client(array $attributes = []): User
    {
        $client = User::factory()->tutor()->create();
        $client->forceFill($attributes)->save();
        ProfessionalClient::query()->create(['professional_id' => $this->professional->id, 'client_id' => $client->id]);

        return $client;
    }

    private function appointment(User $client, ?User $professional = null): Appointment
    {
        return Appointment::query()->create([
            'professional_id' => ($professional ?? $this->professional)->id,
            'client_id' => $client->id,
            'pet_id' => $client->pets()->value('id') ?? Pet::factory()->create(['user_id' => $client->id])->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '10:00',
            'type' => 'consultation',
            'status' => 'completed',
        ]);
    }
}
