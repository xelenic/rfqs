<?php

namespace Database\Factories;

use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A PDF on the Documentation page. Its file isn't on the disk: put one there
 * (Storage::fake(Document::DISK)->put($document->path, ...)) to open it.
 *
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->slug(3);

        return [
            'title' => ucfirst(fake()->words(3, true)),
            'description' => fake()->sentence(),
            'path' => Document::DIRECTORY."/{$name}.pdf",
            'original_name' => "{$name}.pdf",
            'mime_type' => 'application/pdf',
            'size' => fake()->numberBetween(20_000, 2_000_000),
        ];
    }
}
