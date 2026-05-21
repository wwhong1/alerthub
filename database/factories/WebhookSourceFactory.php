<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\WebhookSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookSource>
 */
class WebhookSourceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name'       => fake()->words(3, true),
            'source_key' => fake()->unique()->slug(3),
            'is_active'  => true,
        ];
    }

    /**
     * Associate the webhook source with a specific project.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => $project->id,
        ]);
    }
}
