<?php

namespace Database\Factories;

use App\Models\Image;
use App\Models\ImageFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Image>
 */
class ImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'image_file_id' => ImageFile::factory(),
            'original_name' => fake()->word().'.jpg',
        ];
    }
}
