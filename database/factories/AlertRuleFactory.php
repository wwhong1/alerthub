<?php

namespace Database\Factories;

use App\Models\AlertRule;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertRule>
 */
class AlertRuleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id'  => Project::factory(),
            'name'        => fake()->words(3, true),
            'conditions'  => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
            'is_active'   => true,
        ];
    }

    /**
     * Associate the alert rule with a specific project.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => $project->id,
        ]);
    }
}
