<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Teto de pedidos por pessoa logada: folgado no uso normal, apertado no que custa ou expõe. */
class AuthenticatedRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_normal_use_goes_past_the_old_limit_and_is_counted_per_person(): void
    {
        $user = User::factory()->create();

        $first = $this->actingAs($user, 'sanctum')->getJson('/api/user')->assertOk();
        $this->assertSame('600', $first->headers->get('X-RateLimit-Limit'));
        $this->assertSame('599', $first->headers->get('X-RateLimit-Remaining'));

        for ($i = 0; $i < 64; $i++) {
            $this->getJson('/api/user')->assertOk();
        }

        $other = $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/user')->assertOk();
        $this->assertSame('599', $other->headers->get('X-RateLimit-Remaining'));
    }

    public function test_people_search_keeps_the_strict_limit(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');

        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame(429, $this->getJson('/api/pets/search')->status());
        }

        $this->getJson('/api/pets/search')->assertTooManyRequests();
    }
}
