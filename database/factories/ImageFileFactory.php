<?php

namespace Database\Factories;

use App\Models\ImageFile;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImageFileFactory extends Factory
{
    protected $model = ImageFile::class;

    public function definition(): array
    {
        $hash = fake()->unique()->sha256();

        return [
            'hash' => $hash,
            'disk' => 'private',
            'path' => sprintf('images/%s/%s/%s.webp', substr($hash, 0, 2), substr($hash, 2, 2), $hash),
            'mime' => 'image/webp',
            'size' => fake()->numberBetween(10_000, 500_000),
            'original_size' => fake()->numberBetween(500_000, 5_000_000),
            'width' => 1920,
            'height' => 1080,
            'status' => 'processed',
        ];
    }

    public function pending(): static
    {
        return $this->state(fn () => ['status' => 'pending']);
    }
}
