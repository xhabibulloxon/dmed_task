<?php

namespace Tests\Feature;

use App\Models\Image;
use App\Models\ImageFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ImageApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_browser_request_gets_json_401(): void
    {
        $this->get('/api/v1/images/'.Str::uuid())
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_missing_image_returns_friendly_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/api/v1/images/'.Str::uuid())
            ->assertNotFound()
            ->assertExactJson(['message' => 'Image not found.']);
    }

    public function test_non_uuid_image_id_returns_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/api/v1/images/1')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public function test_unknown_api_route_returns_friendly_404(): void
    {
        $this->getJson('/api/v1/nonexistent')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public function test_guest_cannot_upload(): void
    {
        $this->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertUnauthorized();
    }

    public function test_user_can_upload_image(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated()
            ->assertJsonPath('data.name', 'photo.png')
            ->assertJsonPath('data.status', 'processed');

        $this->assertTrue(Str::isUuid($response->json('data.id')));

        $file = ImageFile::sole();
        Storage::disk('private')->assertExists($file->path);
        $this->assertSame(10, $file->width);
        $this->assertSame(8, $file->height);
    }

    public function test_duplicate_upload_by_same_user_returns_existing(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();

        $first = $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $second = $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Image::count());
        $this->assertSame(1, ImageFile::count());
    }

    public function test_same_bytes_from_two_users_share_one_file(): void
    {
        Storage::fake('private');
        [$first, $second] = User::factory()->count(2)->create();

        $this->actingAs($first)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $this->actingAs($second)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload('other.png')])
            ->assertCreated();

        $this->assertSame(2, Image::count());
        $this->assertSame(1, ImageFile::count());
    }

    public function test_compressible_image_is_converted_to_webp(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->noisyPngUpload()])
            ->assertCreated()
            ->assertJsonPath('data.mime', 'image/webp')
            ->assertJsonPath('data.status', 'processed');

        $file = ImageFile::sole();
        $this->assertStringEndsWith('.webp', $file->path);
        $this->assertLessThan($file->original_size, $file->size);
        Storage::disk('private')->assertExists($file->path);
        $this->assertCount(1, Storage::disk('private')->allFiles());

        $this->actingAs($user)
            ->get('/api/v1/images/'.Image::sole()->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp');
    }

    public function test_owner_can_download_their_image(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $this->actingAs($user)
            ->get('/api/v1/images/'.Image::sole()->id)
            ->assertOk()
            ->assertHeader('Content-Type', ImageFile::sole()->mime);
    }

    public function test_user_cannot_view_or_delete_others_image(): void
    {
        Storage::fake('private');
        [$owner, $other] = User::factory()->count(2)->create();

        $this->actingAs($owner)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $image = Image::sole();

        $this->actingAs($other)->getJson("/api/v1/images/{$image->id}")->assertForbidden();
        $this->actingAs($other)->deleteJson("/api/v1/images/{$image->id}")->assertForbidden();
    }

    public function test_destroy_deletes_file_only_when_last_reference_removed(): void
    {
        Storage::fake('private');
        [$first, $second] = User::factory()->count(2)->create();

        $this->actingAs($first)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $this->actingAs($second)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();

        $file = ImageFile::sole();

        $this->actingAs($first)
            ->deleteJson('/api/v1/images/'.Image::where('user_id', $first->id)->sole()->id)
            ->assertNoContent();

        Storage::disk('private')->assertExists($file->path);
        $this->assertSame(1, ImageFile::count());

        $this->actingAs($second)
            ->deleteJson('/api/v1/images/'.Image::where('user_id', $second->id)->sole()->id)
            ->assertNoContent();

        Storage::disk('private')->assertMissing($file->path);
        $this->assertSame(0, ImageFile::count());
    }

    public function test_rejects_non_image_uploads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/images', [
                'image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');
    }

    public function test_upload_rejects_files_over_5mb(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/images', [
                'image' => UploadedFile::fake()->create('big.jpg', 6000, 'image/jpeg'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');
    }

    public function test_daily_upload_limit_returns_429(): void
    {
        config(['images.daily_upload_limit' => 2]);
        Storage::fake('private');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload('a.png', 1)])
            ->assertCreated();

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload('b.png', 2)])
            ->assertCreated();

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload('c.png', 3)])
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Daily upload limit reached. Try again tomorrow.');

        $this->assertSame(2, Image::count());
    }

    public function test_daily_upload_limit_ignores_previous_days(): void
    {
        config(['images.daily_upload_limit' => 1]);
        Storage::fake('private');
        $user = User::factory()->create();

        Image::factory()->create(['created_at' => now()->subDay()]);

        $this->actingAs($user)
            ->postJson('/api/v1/images', ['image' => $this->pngUpload()])
            ->assertCreated();
    }

    public function test_index_returns_only_own_images(): void
    {
        Storage::fake('private');
        [$owner, $other] = User::factory()->count(2)->create();

        $this->actingAs($owner)->postJson('/api/v1/images', ['image' => $this->pngUpload()]);
        $this->actingAs($other)->postJson('/api/v1/images', ['image' => $this->pngUpload('mine.png')]);

        $this->actingAs($owner)
            ->getJson('/api/v1/images')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    private function noisyPngUpload(): UploadedFile
    {
        mt_srand(42);
        $image = imagecreatetruecolor(120, 120);

        for ($x = 0; $x < 120; $x++) {
            for ($y = 0; $y < 120; $y++) {
                imagesetpixel($image, $x, $y, imagecolorallocate(
                    $image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)
                ));
            }
        }

        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent('noisy.png', ob_get_clean());
    }

    private function pngUpload(string $name = 'photo.png', int $seed = 0): UploadedFile
    {
        $image = imagecreatetruecolor(10, 8);
        imagesetpixel($image, 0, 0, imagecolorallocate(
            $image, $seed % 256, ($seed * 7) % 256, ($seed * 13) % 256
        ));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent($name, ob_get_clean());
    }
}
