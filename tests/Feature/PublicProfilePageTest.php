<?php

namespace Tests\Feature;

use App\Models\Professional;
use App\Models\Review;
use App\Models\Service;
use App\Models\User;
use App\Services\Transport\PetTransportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** O que o tutor (com ou sem login) recebe na página pública do profissional. */
class PublicProfilePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O `.env` local pode apontar para um túnel; o teste vale para o endereço padrão.
        config(['app.share_url' => config('app.url')]);
        Storage::fake('public');
    }

    private function professional(array $attributes = [], string $type = 'petshop'): User
    {
        $user = User::factory()->professional()->create(['name' => 'Ana Souza']);
        Professional::factory()->create([
            'user_id' => $user->id, 'professional_type' => $type, 'business_name' => 'Pet da Ana', ...$attributes,
        ]);

        return $user;
    }

    private function review(User $professional, array $attributes = []): Review
    {
        $client = User::factory()->tutor()->create([
            'name' => 'Carlos Eduardo Lima', 'email' => uniqid('carlos').'@exemplo.com',
        ]);

        return Review::create([
            'professional_id' => $professional->id, 'client_id' => $client->id, 'rating' => 4,
            'comment' => 'Muito atenciosa', 'is_visible' => true,
            'moderation_status' => Review::MODERATION_APPROVED, ...$attributes,
        ]);
    }

    public function test_details_come_labelled_and_limited_to_what_the_type_allows(): void
    {
        $user = $this->professional([
            'is_crmv_verified' => true,
            'species_served' => ['dog', 'cat'],
            'services_offered' => ['bath', 'venda_produtos'],
            'delivery_available' => true,
            'parking_available' => true,
            'webcam_access' => true, // só hotel oferece
            'accepts_credit_card' => false,
        ]);

        $response = $this->getJson("/api/public/professionals/{$user->id}", ['Accept-Language' => 'pt-BR'])->assertOk()
            ->assertJsonPath('data.professional.verified', true)
            ->assertJsonPath('data.professional.species_served.0', ['value' => 'dog', 'label' => 'Cão'])
            ->assertJsonPath('data.professional.services_offered.0.label', 'Banho')
            ->assertJsonPath('data.professional.services_offered.1.label', 'Venda produtos')
            ->assertJsonPath('data.share_url', route('professional.share', ['id' => $user->id]));

        $highlights = array_column($response->json('data.professional.highlights'), 'value');
        $this->assertContains('delivery_available', $highlights);
        $this->assertContains('parking_available', $highlights);
        $this->assertNotContains('webcam_access', $highlights);
        $this->assertNotContains('accepts_credit_card', $highlights);
    }

    public function test_pet_transport_is_a_highlight_and_not_a_bookable_service(): void
    {
        $user = $this->professional();
        $attributes = ['professional_id' => $user->id, 'category' => 'other', 'duration' => 30, 'active' => true];
        Service::create([...$attributes, 'name' => 'Banho', 'price' => 80]);
        Service::create([...$attributes, 'name' => 'Leva e traz', 'price' => 0])
            ->forceFill(['system_key' => PetTransportService::SERVICE_KEY])->save();

        $response = $this->getJson("/api/public/professionals/{$user->id}", ['Accept-Language' => 'pt-BR'])->assertOk();

        $this->assertSame(['Banho'], array_column($response->json('data.services'), 'name'));
        $this->assertContains(
            ['value' => 'pet_transport', 'label' => 'Leva e traz'],
            $response->json('data.professional.highlights'),
        );
    }

    public function test_share_link_ignores_the_host_of_the_request(): void
    {
        config(['app.share_url' => 'https://2pets.example/']);
        $user = $this->professional();

        $this->getJson("http://interno:8001/api/public/professionals/{$user->id}")
            ->assertJsonPath('data.share_url', "https://2pets.example/p/{$user->id}");
    }

    public function test_training_methodology_is_readable_and_only_for_trainers(): void
    {
        $attributes = ['training_methodology' => 'positive_reinforcement', 'languages_spoken' => ['Libras']];
        $url = fn (User $user): string => "/api/public/professionals/{$user->id}";

        $this->getJson($url($this->professional($attributes, 'training')), ['Accept-Language' => 'pt-BR'])
            ->assertJsonPath('data.professional.training_methodology', 'Reforço positivo');
        $this->getJson($url($this->professional($attributes, 'petshop')))
            ->assertJsonPath('data.professional.training_methodology', null)
            ->assertJsonPath('data.professional.languages_spoken', ['Libras']);
    }

    public function test_open_now_uses_brazilian_time_and_includes_the_opening_minute(): void
    {
        $user = $this->professional([
            'working_days' => ['monday'], 'opening_hours' => '09:00:00', 'closing_hours' => '22:00:00',
        ]);
        $url = "/api/public/professionals/{$user->id}";

        // Segunda, 09:00 em São Paulo.
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00:00', 'UTC'));
        $this->getJson($url)->assertJsonPath('data.availability.is_open_now', true);

        // Segunda, 21:30 em São Paulo — em UTC já é terça.
        Carbon::setTestNow(Carbon::parse('2026-12-22 00:30:00', 'UTC'));
        $this->getJson($url)->assertJsonPath('data.availability.is_open_now', true);

        // Segunda, 08:59.
        Carbon::setTestNow(Carbon::parse('2026-12-21 11:59:00', 'UTC'));
        $this->getJson($url)->assertJsonPath('data.availability.is_open_now', false);
    }

    public function test_photo_reaches_the_profile_and_the_search_card(): void
    {
        $user = $this->professional();
        $user->addMedia(UploadedFile::fake()->image('eu.jpg', 300, 300))->toMediaCollection('avatar');

        $this->assertNotNull($this->getJson("/api/public/professionals/{$user->id}")->json('data.avatar_url'));

        $card = collect($this->getJson('/api/public/search')->assertOk()->json('data'))->firstWhere('id', $user->id);
        $this->assertNotNull($card['avatar_url']);
    }

    public function test_visitor_reads_published_reviews_without_personal_data(): void
    {
        $user = $this->professional();
        $review = $this->review($user);
        $review->response()->create(['professional_id' => $user->id, 'response' => 'Obrigada!']);
        $this->review($user, ['is_visible' => false, 'comment' => 'pendente']);

        $response = $this->getJson("/api/public/professionals/{$user->id}/reviews")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_name', 'Carlos L.')
            ->assertJsonPath('data.0.response.text', 'Obrigada!')
            ->assertJsonPath('data.0.user_found_helpful', false)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.unanswered', 0)
            ->assertJsonPath('meta.distribution.4', 1);

        $this->assertEquals(4, $response->json('meta.average_rating'));
        $this->assertStringNotContainsString('@exemplo.com', $response->getContent());
        $this->assertStringNotContainsString('Eduardo', $response->getContent());
    }

    public function test_logged_visitor_sees_only_his_own_helpful_vote(): void
    {
        $user = $this->professional();
        $review = $this->review($user);
        [$voter, $other] = User::factory()->tutor()->count(2)->create();
        $review->helpfulVotes()->create(['user_id' => $voter->id]);
        $url = "/api/public/professionals/{$user->id}/reviews";

        Sanctum::actingAs($voter);
        $this->getJson($url)->assertJsonPath('data.0.user_found_helpful', true);

        Sanctum::actingAs($other);
        $this->getJson($url)->assertJsonPath('data.0.user_found_helpful', false);
    }

    public function test_reviews_of_an_unpublished_professional_are_not_served(): void
    {
        $user = $this->professional();
        $user->forceFill(['is_suspended' => true])->save();

        $this->getJson("/api/public/professionals/{$user->id}/reviews")->assertNotFound();
    }

    public function test_logged_review_list_no_longer_leaks_the_author_contact(): void
    {
        $user = $this->professional();
        $this->review($user);
        Sanctum::actingAs(User::factory()->tutor()->create());

        $response = $this->getJson("/api/reviews/professional/{$user->id}")->assertOk();

        $this->assertStringNotContainsString('@exemplo.com', $response->getContent());
    }

    public function test_professional_lists_and_answers_only_published_reviews_received(): void
    {
        $user = $this->professional();
        $published = $this->review($user);
        $pending = $this->review($user, ['is_visible' => false]);
        $this->review($this->professional());
        Sanctum::actingAs($user);

        $this->getJson('/api/reviews/received?unanswered=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $published->id)
            ->assertJsonPath('meta.unanswered', 1);

        $this->postJson("/api/reviews/{$published->id}/response", ['response' => 'Volte sempre'])->assertOk();
        $this->postJson("/api/reviews/{$pending->id}/response", ['response' => 'Oi'])->assertStatus(422);

        $this->getJson('/api/reviews/received?unanswered=1')->assertJsonCount(0, 'data');
        $this->getJson('/api/reviews/received')->assertJsonPath('data.0.response.text', 'Volte sempre');
    }

    public function test_share_link_carries_name_photo_and_escapes_what_was_typed(): void
    {
        $user = $this->professional([
            'business_name' => 'Pet <script>alert(1)</script>', 'description' => "Banho e tosa\ncom carinho",
        ]);
        $user->addMedia(UploadedFile::fake()->image('eu.jpg', 300, 300))->toMediaCollection('avatar');

        $html = $this->get("/p/{$user->id}")->assertOk()
            ->assertSee('property="og:title"', false)
            ->assertSee('content="Banho e tosa com carinho"', false)
            ->assertSee('property="og:image"', false)
            ->assertSee("/profissional/{$user->id}", false)
            ->getContent();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString($user->email, $html);
    }

    public function test_share_link_of_an_unpublished_professional_is_not_found(): void
    {
        $user = $this->professional();
        $user->forceFill(['registration_status' => 'pending'])->save();

        $this->get("/p/{$user->id}")->assertNotFound();
    }

    public function test_a_busy_network_does_not_hide_the_profile(): void
    {
        $url = "/api/public/professionals/{$this->professional()->id}";

        foreach (range(1, 40) as $visit) {
            $this->getJson($url)->assertOk();
        }
    }

    public function test_professional_cannot_review_themselves(): void
    {
        $user = $this->professional();
        Sanctum::actingAs($user);

        $this->postJson('/api/reviews', ['professional_id' => $user->id, 'rating' => 5])->assertStatus(422);
        $this->assertDatabaseCount('reviews', 0);
    }

    public function test_logging_in_does_not_reveal_the_home_address_of_a_mobile_vet(): void
    {
        $home = ['address' => 'Rua das Flores', 'number' => '10', 'neighborhood' => 'Centro', 'latitude' => -23.561234, 'longitude' => -46.681234];
        $mobile = $this->professional(['service_radius_km' => 15], 'vet');
        $clinic = $this->professional([], 'clinic');
        $mobile->update($home);
        $clinic->update($home);
        Sanctum::actingAs(User::factory()->tutor()->create());

        $this->getJson("/api/public/professionals/{$mobile->id}")->assertOk()
            ->assertJsonPath('data.is_mobile', true)
            ->assertJsonPath('data.address', null)
            ->assertJsonPath('data.neighborhood', 'Centro')
            ->assertJsonPath('data.latitude', -23.56);
        $this->assertStringContainsString('Rua das Flores', $this->getJson("/api/public/professionals/{$clinic->id}")->json('data.address'));
    }
}
