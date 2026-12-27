<?php

namespace Tests\Feature;

use App\Models\Professional;
use App\Models\User;
use App\Services\Profile\ProfileShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Minha página": capa, galeria e indicador de perfil completo. */
class ProfileShowcaseTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/profile/public-page';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->user = $this->professional();
        Sanctum::actingAs($this->user);
    }

    private function professional(): User
    {
        $user = User::factory()->professional()->create();
        Professional::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    private function upload(int $width = 800, int $height = 600, array $extra = [])
    {
        return $this->postJson(self::URL.'/gallery', [
            'photo' => UploadedFile::fake()->image('foto.png', $width, $height), ...$extra,
        ]);
    }

    public function test_photo_is_stored_as_a_reduced_jpeg_and_shown_publicly(): void
    {
        $this->upload(3000, 1500, ['caption' => 'Nossa sala'])->assertOk()
            ->assertJsonCount(1, 'data.gallery_photos')
            ->assertJsonPath('data.gallery_photos.0.caption', 'Nossa sala');

        $photo = $this->user->fresh()->getFirstMedia(User::MEDIA_GALLERY);
        $this->assertSame('image/jpeg', $photo->mime_type);
        $this->assertSame([1600, 800], array_slice(getimagesize($photo->getPath()), 0, 2));

        $this->getJson("/api/public/professionals/{$this->user->id}")
            ->assertJsonPath('data.professional.gallery_photos.0.caption', 'Nossa sala');
    }

    /** Localização do celular não pode ir parar numa página pública. */
    public function test_photo_metadata_is_discarded(): void
    {
        $file = UploadedFile::fake()->image('gps.jpg', 800, 600);
        $jpeg = file_get_contents($file->getRealPath());
        $exif = "Exif\0\0GPS-SECRETO";
        file_put_contents($file->getRealPath(), substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));

        $this->postJson(self::URL.'/gallery', ['photo' => $file])->assertOk();

        $stored = file_get_contents($this->user->fresh()->getFirstMedia(User::MEDIA_GALLERY)->getPath());
        $this->assertStringNotContainsString('GPS-SECRETO', $stored);
    }

    public function test_gallery_stops_at_the_limit(): void
    {
        foreach (range(1, ProfileShowcaseService::MAX_PHOTOS) as $ignored) {
            $this->upload(400, 300)->assertOk();
        }

        $this->upload(400, 300)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->assertCount(ProfileShowcaseService::MAX_PHOTOS, $this->user->fresh()->getMedia(User::MEDIA_GALLERY));
    }

    public function test_reorders_captions_and_removes_photos(): void
    {
        $this->upload();
        [$first, $second] = array_column($this->upload()->json('data.gallery_photos'), 'id');

        $this->putJson(self::URL.'/gallery/order', ['photo_ids' => [$second, $first]])->assertOk()
            ->assertJsonPath('data.gallery_photos.0.id', $second);
        $this->putJson(self::URL.'/gallery/order', ['photo_ids' => [$second]])->assertStatus(422);
        $this->putJson(self::URL."/gallery/{$first}", ['caption' => 'Recepção'])->assertOk()
            ->assertJsonPath('data.gallery_photos.1.caption', 'Recepção');
        $this->deleteJson(self::URL."/gallery/{$second}")->assertOk()->assertJsonCount(1, 'data.gallery_photos');
    }

    public function test_cannot_touch_a_photo_of_someone_else(): void
    {
        $id = $this->upload()->json('data.gallery_photos.0.id');
        Sanctum::actingAs($this->professional());

        $this->deleteJson(self::URL."/gallery/{$id}")->assertNotFound();
        $this->putJson(self::URL."/gallery/{$id}", ['caption' => 'x'])->assertNotFound();
        $this->putJson(self::URL.'/gallery/order', ['photo_ids' => [$id]])->assertStatus(422);
    }

    public function test_cover_is_replaced_and_removed(): void
    {
        $cover = fn () => $this->postJson(self::URL.'/cover', ['photo' => UploadedFile::fake()->image('c.jpg', 1200, 500)]);

        $first = $cover()->assertOk()->json('data.cover_photo_url');
        $this->assertNotSame($first, $cover()->json('data.cover_photo_url'));
        $this->assertCount(1, $this->user->fresh()->getMedia(User::MEDIA_COVER));

        $this->deleteJson(self::URL.'/cover')->assertOk()->assertJsonPath('data.cover_photo_url', null);
    }

    public function test_rejects_what_is_not_a_usable_photo(): void
    {
        $this->postJson(self::URL.'/gallery', ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
            ->assertStatus(422);
        $this->upload(200, 100)->assertStatus(422);
    }

    public function test_completeness_grows_and_the_page_knows_if_it_is_published(): void
    {
        $this->user->professional->update(['description' => str_repeat('a', 80), 'species_served' => ['dog']]);
        $before = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.is_published', true)->json('data.completeness');
        $done = collect($before['items'])->where('done', true)->pluck('key');
        $this->assertTrue($done->contains('description') && $done->contains('species'));
        $this->assertFalse($done->contains('cover'));

        $after = $this->postJson(self::URL.'/cover', ['photo' => UploadedFile::fake()->image('c.jpg', 1200, 500)])
            ->json('data.completeness.percent');
        $this->assertGreaterThan($before['percent'], $after);

        $this->user->forceFill(['registration_status' => 'pending'])->save();
        $this->getJson(self::URL)->assertJsonPath('data.is_published', false);
    }

    public function test_account_without_a_professional_profile_has_no_page(): void
    {
        Sanctum::actingAs(User::factory()->tutor()->create());

        $this->getJson(self::URL)->assertForbidden();
    }
}
