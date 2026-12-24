<?php

namespace Tests\Feature;

use App\Models\PaymentWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StripeWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_teste';

    private const EVENT = ['type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1']]];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.stripe.webhook_secret' => self::SECRET]);
    }

    public function test_accepts_any_matching_v1_signature(): void
    {
        $time = now()->getTimestamp();

        $this->postJson('/api/webhooks/stripe', self::EVENT, ['Stripe-Signature' => "t={$time},v1=antiga,v1={$this->sign($time)},v0=x"])
            ->assertOk();

        $this->assertSame('pi_1', PaymentWebhook::sole()->gateway_payment_id);
    }

    #[DataProvider('invalidHeaders')]
    public function test_refuses_missing_forged_or_old_signature(string $case): void
    {
        $time = now()->getTimestamp();
        $old = $time - 301;
        $headers = [
            'missing' => [],
            'forged' => ['Stripe-Signature' => "t={$time},v1=".str_repeat('a', 64)],
            'only v0' => ['Stripe-Signature' => "t={$time},v0={$this->sign($time)}"],
            'without time' => ['Stripe-Signature' => "v1={$this->sign($time)}"],
            'old' => ['Stripe-Signature' => "t={$old},v1={$this->sign($old)}"],
        ][$case];

        $this->postJson('/api/webhooks/stripe', self::EVENT, $headers)->assertStatus(400);

        $this->assertRefused();
    }

    /** @return array<string, array{string}> */
    public static function invalidHeaders(): array
    {
        return ['missing' => ['missing'], 'forged' => ['forged'], 'only v0' => ['only v0'], 'without time' => ['without time'], 'old' => ['old']];
    }

    #[DataProvider('unusableSecrets')]
    public function test_refuses_everything_without_a_real_secret(?string $secret): void
    {
        config(['services.stripe.webhook_secret' => $secret]);
        $time = now()->getTimestamp();

        $this->postJson('/api/webhooks/stripe', self::EVENT, ['Stripe-Signature' => "t={$time},v1={$this->sign($time, (string) $secret)}"])
            ->assertStatus(400);

        $this->assertRefused();
    }

    /** @return array<string, array{?string}> */
    public static function unusableSecrets(): array
    {
        return ['null' => [null], 'empty' => [''], 'example value' => ['whsec_your_secret_here']];
    }

    private function assertRefused(): void
    {
        $this->assertSame(0, PaymentWebhook::count());
        Queue::assertNothingPushed();
    }

    private function sign(int $time, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $time.'.'.json_encode(self::EVENT), $secret);
    }
}
