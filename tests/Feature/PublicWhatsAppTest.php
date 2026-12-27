<?php

namespace Tests\Feature;

use App\Models\Professional;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** WhatsApp na página pública: só aparece se o profissional preencher. */
class PublicWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/profile/public-page/whatsapp';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->professional()->create(['phone' => '11988887777']);
        Professional::factory()->create(['user_id' => $this->user->id]);
    }

    private function publicWhatsApp(): ?string
    {
        return $this->getJson("/api/public/professionals/{$this->user->id}")->assertOk()->json('data.professional.whatsapp');
    }

    public function test_account_phone_is_never_published_by_itself(): void
    {
        $this->assertNull($this->publicWhatsApp());
    }

    #[DataProvider('validNumbers')]
    public function test_saved_number_is_published_with_country_code(string $typed, string $published): void
    {
        Sanctum::actingAs($this->user);
        $this->putJson(self::URL, ['whatsapp_number' => $typed])->assertOk()
            ->assertJsonPath('data.whatsapp_number', substr($published, 2));

        $this->assertSame($published, $this->publicWhatsApp());
    }

    /** @return array<string, array{string, string}> */
    public static function validNumbers(): array
    {
        return [
            'com máscara' => ['(11) 91234-5678', '5511912345678'],
            'com código do país' => ['+55 11 91234-5678', '5511912345678'],
            'DDD 55' => ['(55) 91234-5678', '5555912345678'],
            'fixo do WhatsApp Business' => ['(11) 3123-4567', '551131234567'],
        ];
    }

    public function test_empty_removes_the_button_and_invalid_is_refused(): void
    {
        Sanctum::actingAs($this->user);
        $this->putJson(self::URL, ['whatsapp_number' => '11912345678'])->assertOk();
        $this->putJson(self::URL, ['whatsapp_number' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('whatsapp_number');
        $this->assertNotNull($this->publicWhatsApp());

        $this->putJson(self::URL, ['whatsapp_number' => ''])->assertOk()->assertJsonPath('data.whatsapp_number', null);
        $this->assertNull($this->publicWhatsApp());
    }
}
